<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\CookieRewriter;
use PHPUnit\Framework\TestCase;

/**
 * A cookie writer can only be tested honestly by asserting the exact header
 * strings it emits.
 */
class CookieRewriterTest extends TestCase {

    private const SECURE_ROOT = ['secure' => true, 'path' => '/'];

    private function headers(array $params, ?string $passphrase = 'pp'): array {
        return (new CookieRewriter())->headersFor($params, 'ocabc123', 'sess-id-1', $passphrase);
    }

    public function testEmitsAllFourCookies(): void {
        $headers = $this->headers(self::SECURE_ROOT);
        $this->assertCount(4, $headers);
        $joined = implode("\n", $headers);
        $this->assertStringContainsString('ocabc123=sess-id-1;', $joined);
        $this->assertStringContainsString('oc_sessionPassphrase=pp;', $joined);
        $this->assertStringContainsString('nc_sameSiteCookielax=true;', $joined);
        // Without the strict cookie, /remote.php rejects in-frame image uploads.
        $this->assertStringContainsString('nc_sameSiteCookiestrict=true;', $joined);
    }

    public function testEveryCookieCarriesNoneSecureAndPartitioned(): void {
        foreach ($this->headers(self::SECURE_ROOT) as $header) {
            $this->assertStringContainsString('SameSite=None', $header);
            $this->assertStringContainsString('Secure', $header);
            $this->assertStringContainsString('Partitioned', $header);
            $this->assertStringContainsString('path=/', $header);
            // __Host- forbids a Domain attribute.
            $this->assertStringNotContainsString('domain=', strtolower($header));
        }
    }

    public function testHostPrefixAppliedExactlyWhenSecureAndRootPath(): void {
        $secureRoot = implode("\n", $this->headers(['secure' => true, 'path' => '/']));
        $this->assertStringContainsString('__Host-nc_sameSiteCookielax=true', $secureRoot);

        // Mirrors Request::getProtectedCookieName(): no prefix when path is not '/'.
        $subPath = implode("\n", $this->headers(['secure' => true, 'path' => '/nc/']));
        $this->assertStringContainsString('nc_sameSiteCookielax=true', $subPath);
        $this->assertStringNotContainsString('__Host-', $subPath);
    }

    public function testRefusesToEmitWithoutSecure(): void {
        // SameSite=None without Secure is dropped by browsers. Failing loudly beats
        // a mysteriously logged-out frame.
        $this->expectException(\RuntimeException::class);
        $this->headers(['secure' => false, 'path' => '/']);
    }

    public function testMissingPassphraseIsOmittedRatherThanEmittedEmpty(): void {
        $headers = $this->headers(self::SECURE_ROOT, null);
        $this->assertCount(3, $headers);
        $this->assertStringNotContainsString('oc_sessionPassphrase', implode("\n", $headers));
    }
}
