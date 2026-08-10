<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\SessionEstablisher;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Task 5's addition to Task 4's SessionEstablisher: reading the live
 * CryptoWrapper passphrase for CookieRewriter to re-issue in mode B.
 *
 * currentSessionPassphrase()'s SUCCESS path (a real, booted OC::$server
 * returning the actual CryptoWrapper singleton) cannot be exercised from a
 * plain PHPUnit process -- there is no live session to read a passphrase
 * from outside a real Nextcloud request. That path was instead proven live
 * against the cross-site HTTPS profile: hitting /launch, then following its
 * own re-issued cookies to the redirect target came back 401 BEFORE this
 * method existed (the passphrase read from $_COOKIE was always empty inside
 * a cross-site frame) and 200-logged-in-as-mdl-7 AFTER, with no code change
 * other than this method feeding CookieRewriter the live value instead of
 * $_COOKIE. See task-5-report.md.
 *
 * What IS honestly testable here, and load-bearing on its own: the method
 * must degrade to null rather than throw when CryptoWrapper (or \OC::$server
 * itself) is unavailable -- exactly the situation this bare test process is
 * already in, which doubles as the proof.
 */
class SessionEstablisherTest extends TestCase {
    private function establisher(): SessionEstablisher {
        return new SessionEstablisher(
            $this->createMock(IUserSession::class),
            $this->createMock(IUserManager::class),
            $this->createMock(IRequest::class),
            new NullLogger(),
        );
    }

    public function testReturnsNullRatherThanThrowingWhenCryptoWrapperIsUnavailable(): void {
        // No \OC::$server here (this is a bare PHPUnit process, not a booted
        // Nextcloud request) -- exactly the failure mode the method must survive.
        $this->assertNull($this->establisher()->currentSessionPassphrase());
    }
}
