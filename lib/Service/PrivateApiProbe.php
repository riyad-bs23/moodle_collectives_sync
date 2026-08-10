<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\Circles\CirclesManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Reports whether the Nextcloud internals this app depends on are still present
 * and still behave as expected — from inside a real request.
 *
 * Three dependencies, all documented in
 * docs/specs/01-architecture/private-api-dependencies.md:
 *
 * 1. `OC\User\Session::completeLogin()` + `createSessionToken()`. NOT public API.
 *    Phase 2's launch flow needs them because the public IUserSession offers only
 *    password login, and this app has no user password by design.
 * 2. Circles' session/initiator behaviour. This one is public API, but it is
 *    CONTEXT-dependent: `startSuperSession()` leaves no initiator inside an
 *    unauthenticated OCS request, which broke provisioning while every unit test
 *    and every CLI probe passed. That is why `circles_initiator_ok` is probed
 *    here rather than asserted in a test — the request context is the thing that
 *    varies, and only a real request can report on it.
 * 3. `OC\Session\CryptoWrapper`'s passphrase property, read by reflection because
 *    mode B must re-issue `oc_sessionPassphrase` cross-site and its value is
 *    unavailable from `$_COOKIE` on any request. Reported here as an early
 *    warning: `LaunchController` itself now refuses the launch outright (logged
 *    at ERROR) rather than proceeding when this is unreadable, so this signal
 *    lets an admin catch the breakage before a teacher's launch fails.
 *
 * Every method returns a plain value and never throws: this feeds a health
 * endpoint an admin reads, and a probe that breaks the page it reports on is
 * worse than no probe.
 */
class PrivateApiProbe {
    private const SESSION_CLASS = 'OC\\User\\Session';
    private const CRYPTO_WRAPPER_CLASS = 'OC\\Session\\CryptoWrapper';

    public function __construct(
        private LoggerInterface $logger,
        private string $botUid = 'moodle-collectives-bot',
    ) {
    }

    /** @return array<string, bool|string|null> */
    public function report(): array {
        return [
            'session_class' => class_exists(self::SESSION_CLASS),
            'complete_login' => $this->methodUsable('completeLogin', ['user', 'loginDetails']),
            'create_session_token' => $this->methodUsable('createSessionToken', ['request', 'uid', 'loginName']),
            'circles_initiator_ok' => $this->circlesInitiatorOk(),
            // The third private-API dependency, added by mode B (Task 5).
            // Reported as an EARLY warning: SessionEstablisher::currentSessionPassphrase()
            // returning null now makes LaunchController refuse the launch outright
            // (logged at ERROR, neutral 'misconfigured' page) rather than silently
            // proceeding into a session that comes back logged out. This health
            // signal is what lets an admin catch the breakage on Moodle's settings
            // page before a teacher's first cross-site launch starts failing.
            'session_passphrase_readable' => $this->sessionPassphraseReadable(),
        ];
    }

    /**
     * True only if the method exists, is public, and its leading parameters are
     * still named as we call them.
     *
     * Checking names as well as existence is deliberate: a signature that keeps a
     * method's name while reordering or renaming parameters is exactly the change
     * that would break us silently, and it is the kind of change a minor release
     * is allowed to make in code that was never public API.
     *
     * @param string[] $expectedleading
     */
    private function methodUsable(string $method, array $expectedleading): bool {
        if (!class_exists(self::SESSION_CLASS) || !method_exists(self::SESSION_CLASS, $method)) {
            return false;
        }
        try {
            $reflected = new \ReflectionMethod(self::SESSION_CLASS, $method);
            if (!$reflected->isPublic()) {
                return false;
            }
            $actual = array_map(
                static fn(\ReflectionParameter $p): string => $p->getName(),
                $reflected->getParameters()
            );
            return array_slice($actual, 0, count($expectedleading)) === $expectedleading;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Is `OC\Session\CryptoWrapper`'s `passphrase` property still where
     * `SessionEstablisher::currentSessionPassphrase()` expects it?
     *
     * DELIBERATELY a pure check on the CLASS, not on a fetched instance. An
     * earlier version did `\OCP\Server::get(self::CRYPTO_WRAPPER_CLASS)` first and
     * then reflected on the returned object — which reads as stronger than it is:
     * `hasProperty('passphrase')` is exactly as true for the class as for any
     * instance of it, so the fetch added no signal, only risk:
     *
     * 1. If some future container change ever resolved this FQCN to something
     *    other than the exact instance backing the live session (Nextcloud
     *    already registers a second, unused entry for this class under the bare
     *    string key `'CryptoWrapper'` — see private-api-dependencies.md §3), the
     *    fetch would autowire a FRESH `CryptoWrapper`, whose constructor
     *    generates a new random passphrase and calls `setcookie()`. A probe
     *    documented as read-only would then have a side effect, AND would still
     *    report `true` — the property exists on the fresh instance too — in
     *    exactly the scenario this probe most needs to catch.
     * 2. On a request where no session was ever initialised, the same fetch
     *    would construct a wrapper and emit a stray `Set-Cookie` purely as a
     *    side effect of asking a health question.
     *
     * What this DOES prove: the property this app's reflection code names still
     * exists on the class, with no upgrade having renamed or removed it — the
     * same shape-compatibility guarantee `PrivateApiProbeTest`'s reflection pin
     * gives at the unit-test level, just reachable from a live request too.
     *
     * What this CANNOT prove, from a probe, without either duplicating
     * `SessionEstablisher`'s own container fetch (reintroducing the same risk) or
     * asserting a live session actually exists at probe time (it may not — this
     * runs on `/health`, not on `/launch`): that `Server::get(FQCN)` resolves,
     * right now, to the SAME instance a concurrent `/launch` request would get.
     * That instance-identity assumption is inherent to the private-API dependency
     * itself, not something this probe can add insurance around, and is recorded
     * as unprobed in private-api-dependencies.md §3.
     */
    private function sessionPassphraseReadable(): ?bool {
        if (!class_exists(self::CRYPTO_WRAPPER_CLASS)) {
            return false;
        }
        try {
            return (new \ReflectionClass(self::CRYPTO_WRAPPER_CLASS))->hasProperty('passphrase');
        } catch (\Throwable $e) {
            $this->logger->warning('[moodle_collectives_sync] session passphrase probe failed', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Can a Circles WRITE session actually be established in this request context?
     *
     * Read-only: it starts a session as the bot and asks Circles who is acting. It
     * deliberately does not create anything — a health check must not mutate. If
     * this reports false, provisioning will fail with a TypeError deep inside
     * Circles rather than anything self-explanatory, so surfacing it here is the
     * difference between an admin seeing a red flag and a teacher filing a bug.
     */
    private function circlesInitiatorOk(): ?bool {
        if (!class_exists(CirclesManager::class)) {
            return null;   // circles absent: reported separately as circles.enabled
        }
        $m = null;
        try {
            $m = Server::get(CirclesManager::class);
            $m->startSession($m->getLocalFederatedUser($this->botUid));
            return $m->getCurrentFederatedUser()->getUserId() === $this->botUid;
        } catch (\Throwable $e) {
            $this->logger->warning('[moodle_collectives_sync] circles initiator probe failed', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);
            return false;
        } finally {
            if ($m !== null) {
                try {
                    $m->stopSession();
                } catch (\Throwable $e) {
                    // Nothing useful to do; never let cleanup break the report.
                }
            }
        }
    }
}
