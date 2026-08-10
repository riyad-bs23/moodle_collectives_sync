<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Logs a resolved Moodle user into Nextcloud so an embedded launch lands in a
 * working session.
 *
 * Built ahead of Phase 2's launch controller on purpose: the private-API
 * dependency belongs in ONE guarded place, established before the flow that needs
 * it is written, rather than inlined into a controller later.
 *
 * WHY PRIVATE API. The public IUserSession offers only password login
 * (`login($user, $password)`), and this app has no user password and must not
 * have one — accounts it provisions are password-less by design, and the launch is
 * authorised by a signed, single-use ticket from Moodle, not by a credential. So
 * `OC\User\Session::completeLogin()` + `createSessionToken()` are the only route.
 * Documented in docs/specs/01-architecture/private-api-dependencies.md and
 * surfaced live via PrivateApiProbe.
 */
class SessionEstablisher {
    private const SESSION_CLASS = 'OC\\User\\Session';
    private const CRYPTO_WRAPPER_CLASS = 'OC\\Session\\CryptoWrapper';

    public function __construct(
        private IUserSession $userSession,
        private IUserManager $users,
        private IRequest $request,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws UpstreamException 422 if the user is unknown or disabled,
     *                           501 if this Nextcloud no longer exposes the API
     */
    public function establish(string $uid): void {
        $user = $this->users->get($uid);
        if ($user === null) {
            throw new UpstreamException('unknown user ' . $uid, 422);
        }
        if (!$user->isEnabled()) {
            // A disabled account must not be logged in. Refusing here keeps the
            // launch honest rather than establishing a session that then behaves
            // strangely — see UserResolver, which for the same reason will not
            // adopt a disabled account.
            throw new UpstreamException('user ' . $uid . ' is disabled', 422);
        }

        $this->assertApiAvailable();

        // completeLogin() sets the user without checking a password;
        // createSessionToken() then issues the session cookie the browser needs.
        // Third argument false: do NOT regenerate the session id here — the launch
        // is mid-redirect and regenerating would drop the session being created.
        $this->userSession->completeLogin(
            $user,
            ['loginName' => $user->getUID(), 'password' => ''],
            false
        );
        $this->userSession->createSessionToken(
            $this->request,
            $user->getUID(),
            $user->getUID()
        );
    }

    /**
     * The passphrase `OC\Session\CryptoWrapper` is using to encrypt/decrypt THIS
     * request's session -- the value `CookieRewriter` (Task 5) must re-issue as
     * `oc_sessionPassphrase` with `SameSite=None` in mode B.
     *
     * WHY THIS CANNOT COME FROM `$_COOKIE`. CryptoWrapper decides the passphrase
     * from the INCOMING request's own `oc_sessionPassphrase` cookie; if absent, it
     * generates a fresh one and calls `setcookie()` -- which, like any setcookie()
     * call, only affects the OUTGOING response header, never PHP's own `$_COOKIE`
     * superglobal for the request already in flight. In a cross-site iframe launch
     * this is not a one-time bootstrapping quirk: the Lax-SameSite passphrase
     * cookie CryptoWrapper sets can never be delivered back to a cross-site frame
     * on any LATER request either, because frame loads are excluded from
     * SameSite=Lax by definition -- so `$_COOKIE[oc_sessionPassphrase]` is empty on
     * literally every hit to `/launch`, first or hundredth. Left uncorrected,
     * CryptoWrapper regenerates a brand new passphrase every single request and
     * never receives the previous one back, so decrypting session data with the
     * new passphrase silently produces an empty session -- the exact "logged out
     * frame" bug this whole feature exists to prevent, just relocated from the
     * session cookie to this one. Proven live: hitting `/launch` in mode B then
     * following its redirect target with only the cookies it re-issued (i.e.
     * without a `SameSite=None` passphrase) came back 401.
     *
     * `CryptoWrapper` is registered as a shared ("singleton") service and is
     * already constructed once per request during `OC::init()`'s session
     * bootstrap, well before this app's controller runs -- so fetching it again
     * here returns THE SAME instance already holding the correct passphrase for
     * this session, rather than re-running its constructor. It exposes no public
     * getter for that value, hence reflection, and hence why this lives here and
     * not in `CookieRewriter`.
     *
     * Never throws: a missing/changed CryptoWrapper degrades to returning
     * `null` here, not a fatal error in THIS method. What the caller does with
     * a `null` result is its own decision -- `LaunchController` (Task 5 review
     * fix) treats it as fatal to the launch rather than proceeding with a
     * cookie silently omitted, logging at ERROR and refusing before
     * `CookieRewriter` is ever called. See LaunchController::launch()'s
     * CROSS_SITE branch.
     */
    public function currentSessionPassphrase(): ?string {
        try {
            $wrapper = \OCP\Server::get(self::CRYPTO_WRAPPER_CLASS);
            if (!($wrapper instanceof \OC\Session\CryptoWrapper)) {
                return null;
            }
            $property = new \ReflectionProperty($wrapper, 'passphrase');
            $property->setAccessible(true);
            $value = $property->getValue($wrapper);
            return (is_string($value) && $value !== '') ? $value : null;
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[moodle_collectives_sync] could not read the live session passphrase: ' . $e->getMessage()
            );
            return null;
        }
    }

    /**
     * Fails with an actionable message instead of a TypeError or, worse, a session
     * that never materialises and sends the browser into a redirect loop.
     *
     * A reflection test in CI protects the pinned version; it does nothing for a
     * live site that upgraded Nextcloud underneath us. This is that site's guard.
     */
    private function assertApiAvailable(): void {
        $available = $this->userSession instanceof \OC\User\Session
            && method_exists($this->userSession, 'completeLogin')
            && method_exists($this->userSession, 'createSessionToken');

        if ($available) {
            return;
        }

        $this->logger->error('[moodle_collectives_sync] session API unavailable', [
            'session_impl' => get_class($this->userSession),
            'expected' => self::SESSION_CLASS,
        ]);
        throw new UpstreamException(
            'this Nextcloud version does not expose the session API this app requires ('
            . self::SESSION_CLASS . '::completeLogin/createSessionToken); '
            . 'the Moodle Collectives Sync app needs an update',
            501
        );
    }
}
