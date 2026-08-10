<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Controller;

use OCA\MoodleCollectivesSync\AppInfo\Application;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Exception\TicketException;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\CookieRewriter;
use OCA\MoodleCollectivesSync\Service\ITeamService;
use OCA\MoodleCollectivesSync\Service\LaunchMode;
use OCA\MoodleCollectivesSync\Service\SessionEstablisher;
use OCA\MoodleCollectivesSync\Service\TicketVerifier;
use OCA\MoodleCollectivesSync\Db\UserMapMapper;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Ticket-authenticated browser entry point: a student's browser lands here
 * carrying a signed, single-use ticket in the query string and NO Nextcloud
 * session at all.
 *
 * MODE A (same-site) AND MODE B (cross-site, Task 5). In mode B, once the
 * session is established, `CookieRewriter` re-issues the four cookies a framed
 * session needs as `SameSite=None; Secure; Partitioned`, and the response hands
 * the browser a single template (`launch-probe`) that resolves the capability
 * probe, the one-click storage-access step, and the mode-C escape entirely
 * client-side -- there is deliberately no second hit to this route, because the
 * ticket that got the browser here is already single-use-burnt. See
 * docs/specs/01-architecture/authentication-and-security.md §4.3 and
 * docs/specs/02-integration/api-contract.md §3.
 *
 * Ordering is the point of this controller, not an implementation detail:
 * ticket verification happens before ANY lookup, the collective is resolved
 * from OUR OWN mapping (never from a request parameter, never from the
 * ticket's own collective_id/slug claims) keyed by the ticket's (issuer, cmid),
 * and circle membership is re-checked for the resolved uid before a session is
 * established or a redirect issued. A failed launch performs no redirect and
 * establishes no session.
 */
class LaunchController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private TicketVerifier $tickets,
        private UserMapMapper $userMaps,
        private ITeamService $teams,
        private CollectiveMapMapper $maps,
        private SessionEstablisher $sessions,
        private CookieRewriter $cookies,
        private LaunchMode $modes,
        private IAppConfig $config,
        private IURLGenerator $urls,
        private ISession $session,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoSameSiteCookieRequired
     * @NoCSRFRequired
     * @PublicPage
     *
     * The @NoSameSiteCookieRequired ANNOTATION above -- not the like-named PHP
     * attribute -- is load-bearing on Nextcloud 33. `SameSiteCookieMiddleware`
     * reads it via `ControllerMethodReflector::hasAnnotation('NoSameSiteCookieRequired')`
     * (`lib/private/AppFramework/Middleware/Security/SameSiteCookieMiddleware.php`),
     * and the equivalent PHP attribute class does not exist until a later
     * Nextcloud major. Without this docblock line, a browser's very first hit
     * on this route -- before any lax-check cookie has ever been set for it --
     * is bounced through `LaxSameSiteCookieFailedException`'s redirect-and-retry
     * dance instead of reaching this method, and the launch silently fails.
     * DO NOT "clean up" this annotation into a `#[NoSameSiteCookieRequired]`
     * attribute; it will compile without error and stop working.
     */
    #[PublicPage]
    #[NoCSRFRequired]
    public function launch(string $t = '', string $mode = LaunchMode::SAME_SITE): Response {
        // 1. VERIFY THE TICKET FIRST. Nothing below this line may run on a
        // ticket that hasn't verified: no lookup, no provisioning, no
        // membership check, no session, no redirect. A failed launch leaves no
        // trace. TicketVerifier's own reason (replay, bad signature, unknown
        // issuer, ...) is logged for operators but never handed to the browser.
        try {
            $claims = $this->tickets->verify($t);
        } catch (TicketException $e) {
            $this->logger->warning('[moodle_collectives_sync] launch rejected', ['reason' => $e->getReason()]);
            return $this->error($e->getReason() === 'expired' ? 'expired' : 'rejected', Http::STATUS_UNAUTHORIZED);
        }

        try {
            $effective = $this->modes->effective(
                $mode,
                $this->request->getServerProtocol() === 'https',
                $this->config->getValueBool(Application::APP_ID, 'allow_cross_site_launch', true)
            );
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('[moodle_collectives_sync] ' . $e->getMessage());
            return $this->error('misconfigured', Http::STATUS_BAD_REQUEST);
        }

        // 2. POSITIVE ACTIVITY BINDING. The collective is whichever one is
        // mapped, in OUR OWN table, to this ticket's (issuer, cmid) --
        // never the ticket's own collective_id/slug claims (which a stale or
        // reassigned mapping could disagree with) and never a query parameter
        // (there is none; $mode never selects a destination). A ticket minted
        // for one activity cannot open another activity's collective.
        $map = $this->maps->findByCmid((string)$claims['iss'], (int)$claims['cmid']);
        if ($map === null || $map->getState() !== 'active') {
            $this->logger->info('[moodle_collectives_sync] launch refused: no active mapping', [
                'cmid' => $claims['cmid'],
            ]);
            return $this->error('notready', Http::STATUS_NOT_FOUND);
        }

        // Resolve WITHOUT provisioning. A launch must leave no trace when it is
        // refused, and resolve() creates an account as a side effect — so calling it
        // before the membership check turns every anomalous ticket into a new inert
        // Nextcloud account. That is reachable without any forgery: a roster that is
        // merely out of step (an unenrolment still in flight) is enough.
        //
        // No mapping means this user has never been rostered onto anything on this
        // site, so they cannot be a member of this collective's circle — refuse on
        // exactly the same footing as a non-member, and provision nothing. Accounts
        // are created by the roster sync, which is the component that knows who is
        // entitled to one; a launch only consumes what that produced.
        $mapped = $this->userMaps->findByMoodleUser((string)$claims['iss'], (int)$claims['sub']);
        if ($mapped === null) {
            $this->logger->warning('[moodle_collectives_sync] launch refused: no user mapping', [
                'moodle_userid' => (int)$claims['sub'],
                'site' => (string)$claims['iss'],
            ]);
            return $this->error('revoked', Http::STATUS_FORBIDDEN);
        }
        $uid = $mapped->getNcUid();

        // 3. MEMBERSHIP VERIFIED, NOT ASSUMED. The ticket proves Moodle SAID
        // this user may enter; it does not prove the Team roster is in step
        // (an unenrolment event may not have been delivered, or may still be
        // in flight). Confirm the resolved uid is genuinely on the mapped
        // collective's circle -- via a live listMemberUids() call, not by
        // trusting the ticket's own claims -- before a session is established.
        $members = $this->teams->listMemberUids($map->getCircleId());
        if (!array_key_exists($uid, $members)) {
            $this->logger->warning('[moodle_collectives_sync] launch refused: not a circle member', [
                'uid' => $uid,
                'circle_id' => $map->getCircleId(),
            ]);
            return $this->error('revoked', Http::STATUS_FORBIDDEN);
        }

        try {
            $this->sessions->establish($uid);
        } catch (UpstreamException $e) {
            $this->logger->error('[moodle_collectives_sync] session establishment failed: ' . $e->getMessage());
            return $this->error('rejected', $e->getStatus());
        }

        // Drives EmbeddedChromeListener, which hides Nextcloud's own header/
        // navigation only for sessions this flag is set on -- never for a user
        // who logs into Nextcloud directly, since no other code path sets it.
        $this->session->set(Application::APP_ID . '.embedded', true);

        // 4. NO OPEN REDIRECT: the destination is built ONLY from the stored
        // mapping's own slug/site/cmid -- never from $t, $mode, or any other
        // request-supplied value, and never from the ticket's own `iss` claim.
        //
        // The Collectives Vue router requires the URL pattern /:collectiveSlug-:collectiveId
        // (e.g. /al1001-Test-wiki-1). If the stored slug already ends with the
        // collectiveId, use it as-is; otherwise append it. Without the numeric ID
        // suffix the router falls back to the HomeView and the wiki never loads.
        $slug = $map->getSlug();
        if (!preg_match('/-' . $map->getCollectiveId() . '$/', $slug)) {
            $slug .= '-' . $map->getCollectiveId();
        }
        $target = rtrim($this->urls->linkToRoute('collectives.start.index'), '/') . '/' . rawurlencode($slug);


        // MODE B: re-issue the four cross-site cookies, then hand the browser a
        // single template that resolves cookiesWork() vs the B+ step vs mode C
        // entirely client-side. There is deliberately no second hit to THIS
        // route: $t's jti is already burnt (TicketVerifier::verify(), above),
        // so a retry that replayed it would always come back 401 -- see C1 in
        // task-5-report.md for the full history of why the brief's original
        // "reload with probe=1" design could not work. If the B+ step's grant
        // succeeds, the template navigates _top back to $moodleReturnUrl (a
        // fresh ticket), never back to this exact URL.
        //
        // N1 fix (see task-5-report.md): the mode-C floor cannot be a bare
        // link to the collective. Reaching mode C means the browser did not
        // store the launch cookies -- that is what the branch is for -- so
        // the first-party jar has no session, and launch-provisioned accounts
        // are password-less (SessionEstablisher.php). Landing there is a
        // Nextcloud login form nobody can pass. The only URL that can log a
        // password-less account in is a top-level /launch with a FRESH
        // ticket, and only Moodle can mint that -- so BOTH escapes (mode C,
        // and a refused/failed B+ grant) go back to the Moodle activity page,
        // never to $target directly. $moodleNewTabUrl carries `ncnewtab=1`,
        // which view.php honours as a presentation hint forcing the real
        // new-tab outcome regardless of resolved mode (moodle-plugin's
        // activity_view::plan()); it mints nothing here and steers nothing
        // this controller returns.
        if ($effective === LaunchMode::CROSS_SITE) {
            // SessionEstablisher, not $_COOKIE: see its currentSessionPassphrase()
            // docblock for why $_COOKIE is always empty for this one cookie inside
            // a cross-site frame, and what silently breaks (a 401 immediately after
            // this very redirect, proven live) if it is used anyway.
            $passphrase = $this->sessions->currentSessionPassphrase();
            if ($passphrase === null) {
                // I1: proceeding here would omit oc_sessionPassphrase, decrypt
                // the session with the wrong key, and come back logged out with
                // NO signal anywhere -- exactly the failure this feature exists
                // to prevent. Refuse loudly instead: this is a deployment/
                // upgrade problem (see private-api-dependencies.md §3), not the
                // student's, so it gets the same 'misconfigured' vocabulary as
                // any other server-side refusal on this route.
                $this->logger->error(
                    '[moodle_collectives_sync] cross-site launch aborted: no live session '
                    . 'passphrase available (see private-api-dependencies.md §3)'
                );
                return $this->error('misconfigured', Http::STATUS_INTERNAL_SERVER_ERROR);
            }

            try {
                $this->cookies->reissueForCrossSite($passphrase);
            } catch (\RuntimeException $e) {
                // I3: headersFor() throws when session_get_cookie_params()['secure']
                // disagrees with getServerProtocol() (a proxy-trust mismatch).
                // Uncaught, this would 500 inside the frame AFTER the session was
                // already established -- worse than any other refusal on this route.
                $this->logger->error(
                    '[moodle_collectives_sync] cross-site cookie re-issue failed: ' . $e->getMessage()
                );
                return $this->error('misconfigured', Http::STATUS_INTERNAL_SERVER_ERROR);
            }

            // Property 4 applies to both URLs below: built ONLY from the stored
            // mapping's own site + cmid, never from the ticket's `iss` claim or
            // any request parameter.
            $moodleReturnUrl = $map->getMoodleSite() . '/mod/nextcloudcollective/view.php?id=' . $map->getCmid();

            // N2's loop-breaker: `bplus=1` means a grant was already attempted
            // once via a fresh ticket (see the template) and still didn't take.
            // Read here to decide presentation only -- it does not affect
            // ticket verification (already succeeded, above), the collective
            // resolved, or the session established; a wrong/forged value at
            // worst makes the template skip offering the button once.
            $alreadyAttemptedGrant = $this->request->getParam('bplus', '') === '1';

            return new TemplateResponse(Application::APP_ID, 'launch-probe', [
                'target' => $target,
                // This is where the B+ step's grant handler navigates _top on
                // success, so it mints a FRESH ticket rather than replaying
                // this one -- see the note above the CROSS_SITE branch.
                'moodleReturnUrl' => $moodleReturnUrl,
                // The mode-C floor AND a refused/unavailable/loop-broken B+
                // grant both land here: the real new-tab launch, mediated by
                // Moodle, never the bare collective URL. See the note above.
                'moodleNewTabUrl' => $moodleReturnUrl
                    . (str_contains($moodleReturnUrl, '?') ? '&' : '?') . 'ncnewtab=1',
                'alreadyAttemptedGrant' => $alreadyAttemptedGrant,
            ], TemplateResponse::RENDER_AS_BLANK);
        }

        $response = new RedirectResponse($target);
        $response->addHeader('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Rendered for a browser with no session, inside a Moodle iframe.
     * Deliberately generic: see templates/launch-error.php for why.
     */
    private function error(string $kind, int $status): TemplateResponse {
        $response = new TemplateResponse(
            Application::APP_ID,
            'launch-error',
            ['kind' => $kind],
            TemplateResponse::RENDER_AS_BLANK
        );
        $response->setStatus($status);
        $response->addHeader('Cache-Control', 'no-store');
        return $response;
    }
}
