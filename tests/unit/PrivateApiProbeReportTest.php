<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\PrivateApiProbe;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * I2 (Task 5 review): `sessionPassphraseReadable()` used to fetch the shared
 * `OC\Session\CryptoWrapper` instance via `\OCP\Server::get()` and then check
 * only whether the PROPERTY NAME exists on it -- which adds no signal beyond a
 * static class check (a rename is caught either way), while the container fetch
 * itself both risks a stray `Set-Cookie` from something documented as read-only
 * and, worse, would keep reporting `true` in the one future breakage it exists to
 * catch: a container change where `Server::get(FQCN)` autowires a FRESH
 * CryptoWrapper unrelated to the live session's instance. This test proves the
 * fixed version is a pure `ReflectionClass` check on the class NAME, needing no
 * booted container at all.
 *
 * This bare PHPUnit process (see bootstrap.php) never calls `\OC::init()`, so
 * `\OC::$server` / `\OCP\Server::get()` is unavailable here exactly as it would
 * be in any environment without a fully booted Nextcloud. The OLD
 * `Server::get()`-based implementation could therefore only ever throw and be
 * caught here, silently returning `false` -- meaning it could never honestly
 * report `true` in a test, in or out of the container. Asserting `true` below
 * is only possible once the check stops depending on the container at all.
 */
final class PrivateApiProbeReportTest extends TestCase {
    public function testSessionPassphraseReadableIsAPureClassCheckNotALiveContainerFetch(): void {
        $probe = new PrivateApiProbe(new NullLogger());
        $report = $probe->report();

        $this->assertTrue(
            $report['session_passphrase_readable'],
            'the real OC\\Session\\CryptoWrapper::$passphrase property exists in this ' .
            'dev container, so a check that does not depend on a booted \\OC::$server ' .
            'must be able to say so without one'
        );
    }
}
