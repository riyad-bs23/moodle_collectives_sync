<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Controller\LaunchController;
use OCA\MoodleCollectivesSync\Db\CollectiveMap;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Exception\TicketException;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\CookieRewriter;
use OCA\MoodleCollectivesSync\Service\ITeamService;
use OCA\MoodleCollectivesSync\Service\LaunchMode;
use OCA\MoodleCollectivesSync\Service\SessionEstablisher;
use OCA\MoodleCollectivesSync\Service\TicketVerifier;
use OCA\MoodleCollectivesSync\Db\UserMap;
use OCA\MoodleCollectivesSync\Db\UserMapMapper;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Covers the five security properties Task 3 exists to prove:
 *   1. Positive activity binding      -> testRedirectIsBuiltFromTheStoredMappingNeverFromTicketClaims
 *                                         + testTwoActivitiesResolveToTheirOwnMappingOnly
 *   2. Membership verified, not assumed -> testUnverifiedMembershipRefusesTheLaunch
 *   3. Verify, then act                -> testAFailedTicketPerformsNoLookupNoProvisioningNoSession
 *   4. Role-appropriate errors          -> testErrorResponsesNeverLeakTheInternalReason
 *   5. No open redirect                 -> testNothingInTheRequestCanSteerTheRedirectTarget
 */
class LaunchControllerTest extends TestCase {
    private const CLAIMS = [
        'iss' => 'http://moodle.mnc.local',
        'sub' => 88,
        'name' => 'S Tudent',
        'email' => 's.tudent@example.com',
        'cmid' => 42,
        'collective_id' => 7,
        'slug' => 'cs101-course-wiki',
        'level' => 1,
        'jti' => 'abc',
        'iat' => 1000,
        'exp' => 1060,
    ];

    private function map(string $slug, string $circleId, int $collectiveId = 8, int $cmid = 42): CollectiveMap {
        $row = new CollectiveMap();
        $row->setMoodleSite('http://moodle.mnc.local');
        $row->setCollectiveId($collectiveId);
        $row->setCircleId($circleId);
        $row->setSlug($slug);
        $row->setState('active');
        $row->setCmid($cmid);
        return $row;
    }

    /** @return array{0: LaunchController, 1: array<string,\PHPUnit\Framework\MockObject\MockObject>} */
    private function controllerWith(array $overrides = []): array {
        $request = $overrides['request'] ?? $this->createMock(IRequest::class);
        if (!isset($overrides['request'])) {
            $request->method('getServerProtocol')->willReturn('http');
        }

        $tickets = $overrides['tickets'] ?? $this->createMock(TicketVerifier::class);
        if (!isset($overrides['tickets'])) {
            $tickets->method('verify')->willReturn(self::CLAIMS);
        }

        $users = $overrides['users'] ?? $this->createMock(UserMapMapper::class);
        if (!isset($overrides['users'])) {
            // A launch only consumes what the roster sync already provisioned, so the
            // default fixture is a user that HAS a mapping.
            $row = new UserMap();
            $row->setNcUid('mdl-88');
            $users->method('findByMoodleUser')->willReturn($row);
        }

        $teams = $overrides['teams'] ?? $this->createMock(ITeamService::class);
        if (!isset($overrides['teams'])) {
            $teams->method('listMemberUids')->willReturn(['mdl-88' => 1]);
        }

        $maps = $overrides['maps'] ?? $this->createMock(CollectiveMapMapper::class);
        if (!isset($overrides['maps'])) {
            $maps->method('findByCmid')->willReturn($this->map('cs101-course-wiki', 'circle-1'));
        }

        $sessions = $overrides['sessions'] ?? $this->createMock(SessionEstablisher::class);
        if (!isset($overrides['sessions'])) {
            // A real cross-site launch always has a live passphrase to re-issue;
            // tests that specifically want the null/refusal path (I1) supply their
            // own sessions mock rather than relying on this default.
            $sessions->method('currentSessionPassphrase')->willReturn('default-test-passphrase');
        }

        $cookies = $overrides['cookies'] ?? $this->createMock(CookieRewriter::class);

        $modes = $overrides['modes'] ?? new LaunchMode();

        $config = $overrides['config'] ?? $this->createMock(IAppConfig::class);
        if (!isset($overrides['config'])) {
            $config->method('getValueBool')->willReturn(true);
        }

        $urls = $overrides['urls'] ?? $this->createMock(IURLGenerator::class);
        if (!isset($overrides['urls'])) {
            $urls->method('linkToRoute')->with('collectives.start.index')->willReturn('/apps/collectives');
        }

        $session = $overrides['session'] ?? $this->createMock(ISession::class);
        $logger = $overrides['logger'] ?? new NullLogger();

        $controller = new LaunchController(
            'moodle_collectives_sync',
            $request,
            $tickets,
            $users,
            $teams,
            $maps,
            $sessions,
            $cookies,
            $modes,
            $config,
            $urls,
            $session,
            $logger,
        );

        return [$controller, [
            'request' => $request, 'tickets' => $tickets, 'users' => $users, 'teams' => $teams,
            'maps' => $maps, 'sessions' => $sessions, 'cookies' => $cookies, 'modes' => $modes,
            'config' => $config, 'urls' => $urls, 'session' => $session, 'logger' => $logger,
        ]];
    }

    public function testHappyPathEstablishesASessionAndRedirectsIntoTheCollective(): void {
        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->expects($this->once())->method('establish')->with('mdl-88');

        [$controller] = $this->controllerWith(['sessions' => $sessions]);
        $response = $controller->launch('sometoken', LaunchMode::SAME_SITE);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/cs101-course-wiki', $response->getRedirectURL());
    }

    /**
     * EmbeddedChromeListener (Task 4) hides Nextcloud's chrome only for a
     * session this flag is set on. A successful launch must set it -- this is
     * the ONLY place in the app that ever does, so a user who logs into
     * Nextcloud directly never gets it and keeps the full interface.
     */
    public function testSuccessfulLaunchFlagsTheSessionAsEmbedded(): void {
        $session = $this->createMock(ISession::class);
        $session->expects($this->once())
            ->method('set')
            ->with('moodle_collectives_sync.embedded', true);

        [$controller] = $this->controllerWith(['session' => $session]);
        $response = $controller->launch('sometoken');

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    /**
     * A refused launch must not mark a nonexistent session as embedded --
     * mirrors the "no trace" property already proven for provisioning.
     */
    public function testARefusedLaunchNeverFlagsTheSessionAsEmbedded(): void {
        $session = $this->createMock(ISession::class);
        $session->expects($this->never())->method('set');

        $teams = $this->createMock(ITeamService::class);
        $teams->method('listMemberUids')->willReturn(['someone-else' => 1]); // mdl-88 absent

        [$controller] = $this->controllerWith(['session' => $session, 'teams' => $teams]);
        $response = $controller->launch('t');

        $this->assertInstanceOf(TemplateResponse::class, $response);
    }

    /**
     * Property 1a: the redirect target and the membership check both come from
     * the STORED mapping row, never from the ticket's own (unverifiable-fresh)
     * collective_id/slug claims. A ticket whose claims disagree with the
     * current mapping must still land on the mapping's destination.
     */
    public function testRedirectIsBuiltFromTheStoredMappingNeverFromTicketClaims(): void {
        $claims = self::CLAIMS;
        $claims['slug'] = 'attacker-claimed-slug';
        $claims['collective_id'] = 999;
        $tickets = $this->createMock(TicketVerifier::class);
        $tickets->method('verify')->willReturn($claims);

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn($this->map('the-real-mapped-slug', 'circle-1'));

        [$controller] = $this->controllerWith(['tickets' => $tickets, 'maps' => $maps]);
        $response = $controller->launch('t');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('the-real-mapped-slug', $response->getRedirectURL());
        $this->assertStringNotContainsString('attacker-claimed-slug', $response->getRedirectURL());
    }

    /**
     * Property 1b: findByCmid() is called with THIS ticket's own cmid, so a
     * ticket minted for activity 42 can only ever resolve activity 42's
     * mapping -- never activity 43's, even though both mappings exist.
     */
    public function testTwoActivitiesResolveToTheirOwnMappingOnly(): void {
        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturnMap([
            ['http://moodle.mnc.local', 42, $this->map('activity-42-wiki', 'circle-42')],
            ['http://moodle.mnc.local', 43, $this->map('activity-43-wiki', 'circle-43')],
        ]);
        $teams = $this->createMock(ITeamService::class);
        $teams->method('listMemberUids')->willReturn(['mdl-88' => 1]);

        [$controller] = $this->controllerWith(['maps' => $maps, 'teams' => $teams]);
        $response = $controller->launch('t'); // self::CLAIMS carries cmid => 42

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('activity-42-wiki', $response->getRedirectURL());
        $this->assertStringNotContainsString('activity-43-wiki', $response->getRedirectURL());
    }

    /**
     * Property 2: a verified ticket is Moodle's say-so, not proof the Team
     * roster caught up. If the resolved uid is not (yet, or any longer) on the
     * circle, the launch must be refused -- and no session established.
     */
    public function testUnverifiedMembershipRefusesTheLaunch(): void {
        $teams = $this->createMock(ITeamService::class);
        $teams->method('listMemberUids')->willReturn(['someone-else' => 1]); // mdl-88 absent

        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->expects($this->never())->method('establish');

        [$controller] = $this->controllerWith(['teams' => $teams, 'sessions' => $sessions]);
        $response = $controller->launch('t');

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame('revoked', $response->getParams()['kind']);
    }

    /**
     * Property 3: ticket verification failure must short-circuit everything
     * else -- no mapping lookup, no user resolution/provisioning, no
     * membership check, no session. A failed launch leaves no trace.
     */
    public function testAFailedTicketPerformsNoLookupNoProvisioningNoSession(): void {
        $tickets = $this->createMock(TicketVerifier::class);
        $tickets->method('verify')->willThrowException(new TicketException('bad_signature'));

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->expects($this->never())->method('findByCmid');

        $users = $this->createMock(UserMapMapper::class);
        $users->expects($this->never())->method('findByMoodleUser');

        $teams = $this->createMock(ITeamService::class);
        $teams->expects($this->never())->method('listMemberUids');

        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->expects($this->never())->method('establish');

        [$controller] = $this->controllerWith([
            'tickets' => $tickets, 'maps' => $maps, 'users' => $users, 'teams' => $teams, 'sessions' => $sessions,
        ]);
        $response = $controller->launch('bad-ticket');

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
    }

    /**
     * A map that exists but is not 'active' (e.g. archived) must also refuse
     * before any provisioning happens -- same guard, different input.
     */
    public function testAnInactiveMappingRefusesBeforeProvisioning(): void {
        $inactive = $this->map('cs101-course-wiki', 'circle-1');
        $inactive->setState('archived');
        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn($inactive);

        $users = $this->createMock(UserMapMapper::class);
        $users->expects($this->never())->method('findByMoodleUser');

        [$controller] = $this->controllerWith(['maps' => $maps, 'users' => $users]);
        $response = $controller->launch('t');

        $this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
        $this->assertSame('notready', $response->getParams()['kind']);
    }

    /**
     * Property 4: the TicketException's real reason ('bad_signature',
     * 'replayed', 'unknown_issuer', ...) must never reach the params handed to
     * the template -- only the small, neutral 'kind' vocabulary the template
     * knows how to render. Same for the internal SessionEstablisher failure
     * message.
     */
    public function testErrorResponsesNeverLeakTheInternalReason(): void {
        $tickets = $this->createMock(TicketVerifier::class);
        $tickets->method('verify')->willThrowException(new TicketException('unknown_issuer', 'issuer not allow-listed: evil.example'));

        [$controller] = $this->controllerWith(['tickets' => $tickets]);
        $response = $controller->launch('t');

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $kind = $response->getParams()['kind'];
        $this->assertContains($kind, ['expired', 'revoked', 'notready', 'misconfigured', 'rejected']);
        $this->assertStringNotContainsStringIgnoringCase('evil.example', $kind);
        $this->assertStringNotContainsStringIgnoringCase('issuer', $kind);

        // Session establishment failures (UpstreamException from SessionEstablisher,
        // e.g. "account disabled: mdl-88" or a private-API-unavailable message)
        // must likewise never surface their message text to the browser.
        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->method('establish')->willThrowException(new UpstreamException('user mdl-88 is disabled', 422));
        [$controller2] = $this->controllerWith(['sessions' => $sessions]);
        $response2 = $controller2->launch('t');
        $this->assertInstanceOf(TemplateResponse::class, $response2);
        $kind2 = $response2->getParams()['kind'];
        $this->assertStringNotContainsStringIgnoringCase('disabled', $kind2);
        $this->assertStringNotContainsStringIgnoringCase('mdl-88', $kind2);
    }

    /**
     * The launch-error template itself must never render the forbidden
     * vocabulary (cookies, SameSite, iframe, Nextcloud) for ANY error kind --
     * this is what a student's browser actually receives.
     */
    public function testTheErrorTemplateNeverMentionsCookiesSameSiteIframesOrNextcloud(): void {
        // The template calls the global p() helper (OCP\Util::sanitizeHTML
        // under the hood), which lives in a plain functions file NC loads at
        // boot rather than via any PSR-4 autoloader. Load it explicitly, the
        // same way bootstrap.php pulls in the container's own OCP/OC
        // autoloaders for tests that touch real Nextcloud types -- and, like
        // bootstrap.php notes, this path simply is not there on a bare host
        // checkout, so skip rather than fail there.
        if (!function_exists('p')) {
            // tests/unit -> tests -> moodle_collectives_sync -> apps-extra -> serverRoot
            $serverRoot = dirname(__DIR__, 4);
            $functions = $serverRoot . '/lib/private/Template/functions.php';
            if (!is_file($functions)) {
                $this->markTestSkipped('Nextcloud template functions.php not available outside the dev container');
            }
            require_once $functions;
        }

        $templatePath = __DIR__ . '/../../templates/launch-error.php';
        $forbidden = ['cookie', 'samesite', 'iframe', 'nextcloud'];

        foreach (['expired', 'revoked', 'notready', 'misconfigured', 'rejected', 'unmapped-kind'] as $kind) {
            $l = new class {
                public function t(string $s): string {
                    return $s;
                }
            };
            $_ = ['kind' => $kind];
            ob_start();
            (static function () use ($l, $_, $templatePath) {
                /** @noinspection PhpUnusedLocalVariableInspection */
                extract(['l' => $l, '_' => $_]);
                require $templatePath;
            })();
            $html = strtolower(ob_get_clean());

            foreach ($forbidden as $word) {
                $this->assertStringNotContainsString($word, $html, "kind={$kind} leaked the word '{$word}'");
            }
        }
    }

    /**
     * Property 5: nothing in the request can steer the redirect destination.
     * The route has no redirect-target parameter at all, and the controller
     * never reads one from IRequest -- proven here by forbidding any call to
     * IRequest::getParam() at all. (Task 5's `probe`/`sa` parameters, the only
     * OTHER request-supplied values the route ever had, are gone as of the C1
     * fix -- see task-5-report.md -- so `$t` and `$mode` are now the sole
     * inputs, and $t's inability to steer the target is what
     * testRedirectIsBuiltFromTheStoredMappingNeverFromTicketClaims proves.)
     */
    public function testNothingInTheRequestCanSteerTheRedirectTarget(): void {
        $request = $this->createMock(IRequest::class);
        $request->method('getServerProtocol')->willReturn('http');
        $request->expects($this->never())->method('getParam');

        [$controller] = $this->controllerWith(['request' => $request]);
        $response = $controller->launch('t', LaunchMode::SAME_SITE);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/cs101-course-wiki', $response->getRedirectURL());
    }

    public function testHappyPathNeverCallsGetParam(): void {
        // Belt-and-braces: the assertion above only proves it for the refusal
        // path unless the happy path is also checked, since a redirect-steering
        // parameter would only matter once a launch actually succeeds.
        $request = $this->createMock(IRequest::class);
        $request->method('getServerProtocol')->willReturn('http');
        $request->expects($this->never())->method('getParam');

        [$controller] = $this->controllerWith(['request' => $request]);
        $response = $controller->launch('t');

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }
    /**
     * A refused launch must provision NOTHING.
     *
     * The controller used to call UserResolver::resolve() to obtain the uid before
     * checking circle membership — and resolve() creates a Nextcloud account as a
     * side effect. So every anomalous ticket minted an inert account before being
     * turned away, reachable with no forgery at all: a roster merely out of step (an
     * unenrolment still in flight) is enough. Task 3's own live test littered a stray
     * mdl-2 account this way and had to clean it up.
     *
     * Accounts are created by the roster sync, which knows who is entitled to one. A
     * launch only consumes what that produced: no mapping means never rostered, which
     * means not a member, which means refused.
     */
    public function testALaunchForAnUnmappedUserIsRefusedAndProvisionsNothing(): void {
        $userMaps = $this->createMock(UserMapMapper::class);
        $userMaps->method('findByMoodleUser')->willReturn(null);

        $teams = $this->createMock(ITeamService::class);
        $teams->expects($this->never())->method('listMemberUids');
        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->expects($this->never())->method('establish');

        [$controller] = $this->controllerWith([
            'users' => $userMaps, 'teams' => $teams, 'sessions' => $sessions,
        ]);

        $response = $controller->launch('sometoken', LaunchMode::SAME_SITE);

        $this->assertNotInstanceOf(RedirectResponse::class, $response,
            'a refused launch must not redirect');
        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
    }

    /** @return \PHPUnit\Framework\MockObject\MockObject&IRequest */
    private function httpsRequest(string $bplus = ''): IRequest {
        $request = $this->createMock(IRequest::class);
        $request->method('getServerProtocol')->willReturn('https');
        $request->method('getParam')->with('bplus', '')->willReturn($bplus);
        return $request;
    }

    /**
     * Task 5, mode B, C1 fix: the ticket that reaches this route is single-use
     * (TicketVerifier burns its jti before this branch ever runs -- see
     * TicketVerifier.php), so there is no second hit to this route in mode B
     * any more, and hence nothing left for `probe`/`sa` to select between. Every
     * cross-site launch re-issues the four cookies and renders ONE template
     * that resolves cookiesWork() vs the B+ step vs mode C entirely client-side.
     * `moodleReturnUrl` -- built ONLY from the stored mapping (property 4: no
     * open redirect), never from the ticket's `iss` claim or any request
     * parameter -- is what the B+ button's grant handler navigates `_top` to,
     * so granting mints a FRESH ticket rather than replaying this one.
     */
    public function testCrossSiteReissuesCookiesAndRendersTheProbeWithAMoodleReturnUrl(): void {
        $cookies = $this->createMock(CookieRewriter::class);
        $cookies->expects($this->once())->method('reissueForCrossSite')->with($this->isType('string'));

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn($this->map('cs101-course-wiki', 'circle-1', 8, 42));

        [$controller] = $this->controllerWith([
            'request' => $this->httpsRequest(),
            'cookies' => $cookies,
            'maps' => $maps,
        ]);
        $response = $controller->launch('sometoken', LaunchMode::CROSS_SITE);

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('launch-probe', $response->getTemplateName());
        $this->assertStringEndsWith('/cs101-course-wiki', $response->getParams()['target']);
        // Built from the STORED mapping's own site + cmid -- never from $t, a
        // query parameter, or the ticket's own `iss` claim.
        $this->assertSame(
            'http://moodle.mnc.local/mod/nextcloudcollective/view.php?id=42',
            $response->getParams()['moodleReturnUrl']
        );
        // N1: the mode-C/B+-refusal floor goes back through Moodle carrying
        // ncnewtab=1 -- NEVER straight to the bare collective URL, which
        // would be a login form a password-less account can never pass.
        $this->assertSame(
            'http://moodle.mnc.local/mod/nextcloudcollective/view.php?id=42&ncnewtab=1',
            $response->getParams()['moodleNewTabUrl']
        );
        $this->assertFalse($response->getParams()['alreadyAttemptedGrant']);
    }

    /**
     * N2's loop-breaker: `bplus=1` on the request means a grant was already
     * attempted once (via a fresh ticket) and still didn't take. The
     * controller must surface that to the template as `alreadyAttemptedGrant`
     * so it can stop offering the button a second time, rather than looping.
     */
    public function testBplusMarkerSurfacesAsAlreadyAttemptedGrant(): void {
        [$controller] = $this->controllerWith(['request' => $this->httpsRequest('1')]);
        $response = $controller->launch('sometoken', LaunchMode::CROSS_SITE);

        $this->assertTrue($response->getParams()['alreadyAttemptedGrant']);
    }

    /**
     * A ticket minted for one activity's mapping must produce a return URL for
     * THAT activity's cmid, not some other one -- same positive-binding property
     * Task 3 already proves for the redirect target, extended to the new field.
     */
    public function testMoodleReturnUrlUsesTheMappedActivitysOwnCmid(): void {
        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn($this->map('cs101-course-wiki', 'circle-1', 8, 999));

        [$controller] = $this->controllerWith([
            'request' => $this->httpsRequest(),
            'maps' => $maps,
        ]);
        $response = $controller->launch('sometoken', LaunchMode::CROSS_SITE);

        $this->assertStringContainsString('id=999', $response->getParams()['moodleReturnUrl']);
    }

    /**
     * I1: a null passphrase must not silently proceed into a probe page that
     * will come back logged out -- CookieRewriter must never even be called,
     * and the response must be the same neutral `misconfigured` page (plus an
     * ERROR-level log an admin can act on) any other server-side refusal gets.
     */
    public function testCrossSiteNullPassphraseRefusesRatherThanProceeding(): void {
        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->method('currentSessionPassphrase')->willReturn(null);

        $cookies = $this->createMock(CookieRewriter::class);
        $cookies->expects($this->never())->method('reissueForCrossSite');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        [$controller] = $this->controllerWith([
            'request' => $this->httpsRequest(),
            'sessions' => $sessions,
            'cookies' => $cookies,
            'logger' => $logger,
        ]);
        $response = $controller->launch('sometoken', LaunchMode::CROSS_SITE);

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('misconfigured', $response->getParams()['kind']);
        $this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
    }

    /**
     * I3: CookieRewriter::headersFor() throws a RuntimeException when
     * session_get_cookie_params()['secure'] disagrees with getServerProtocol()
     * (a proxy-trust mismatch). Before the fix that exception was uncaught --
     * an Nextcloud 500 page inside the frame, AFTER the session was already
     * established, instead of the neutral launch-error template every other
     * refusal on this route produces.
     */
    public function testCrossSiteCookieReissueExceptionIsCaughtAsMisconfigured(): void {
        $cookies = $this->createMock(CookieRewriter::class);
        $cookies->method('reissueForCrossSite')
            ->willThrowException(new \RuntimeException('secure/protocol mismatch'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        [$controller] = $this->controllerWith([
            'request' => $this->httpsRequest(),
            'cookies' => $cookies,
            'logger' => $logger,
        ]);
        $response = $controller->launch('sometoken', LaunchMode::CROSS_SITE);

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame('misconfigured', $response->getParams()['kind']);
        $this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
    }

    /**
     * The passphrase re-issued as oc_sessionPassphrase must come from
     * SessionEstablisher::currentSessionPassphrase() -- the live CryptoWrapper
     * value -- and NOT from $_COOKIE (which is proven, live against the
     * cross-site profile, to always be empty for this cookie inside a
     * cross-site frame; see SessionEstablisherTest and task-5-report.md).
     * Wiring this from the wrong source is exactly the kind of regression a
     * mock's argument assertion catches and a "some TemplateResponse came
     * back" assertion would not.
     */
    public function testCrossSitePassesTheLiveSessionPassphraseNotSomeOtherSource(): void {
        $sessions = $this->createMock(SessionEstablisher::class);
        $sessions->method('currentSessionPassphrase')->willReturn('live-passphrase-xyz');

        $cookies = $this->createMock(CookieRewriter::class);
        $cookies->expects($this->once())->method('reissueForCrossSite')->with('live-passphrase-xyz');

        [$controller] = $this->controllerWith([
            'request' => $this->httpsRequest(),
            'sessions' => $sessions,
            'cookies' => $cookies,
        ]);
        $controller->launch('sometoken', LaunchMode::CROSS_SITE);
    }

    /**
     * Mode A must never touch CookieRewriter at all -- re-issuing cookies
     * unconditionally would be harmless in practice (mode A's cookies already
     * work) but would defeat the whole point of testing mode A and mode B as
     * genuinely separate paths.
     */
    public function testSameSiteLaunchNeverReissuesCookies(): void {
        $cookies = $this->createMock(CookieRewriter::class);
        $cookies->expects($this->never())->method('reissueForCrossSite');

        [$controller] = $this->controllerWith(['cookies' => $cookies]);
        $response = $controller->launch('sometoken', LaunchMode::SAME_SITE);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }
}
