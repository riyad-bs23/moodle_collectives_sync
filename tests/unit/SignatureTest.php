<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\Signature;
use OCA\MoodleCollectivesSync\Tests\FixturePath;
use PHPUnit\Framework\TestCase;

class SignatureTest extends TestCase {
    private function dir(): string {
        $dir = FixturePath::fixturesDir();
        $this->assertDirectoryExists($dir, 'fixtures must be generated first');
        return $dir . '/';
    }

    private function fixture(string $name): array {
        $path = $this->dir() . $name;
        $this->assertFileExists($path, 'fixtures must be generated first');
        return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testVerifiesEveryFixture(): void {
        // manifest.json has no signature envelope at all; launch-ticket.json is a
        // different wire shape (a signed ticket, verified by TicketVerifierTest,
        // not a webhook request with X-Moodle-* headers).
        $skip = ['manifest.json', 'launch-ticket.json'];
        foreach (glob($this->dir() . '*.json') as $path) {
            if (in_array(basename($path), $skip, true)) {
                continue;
            }
            $f = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue(
                (new Signature())->verify(
                    $f['secret'],
                    $f['headers']['X-Moodle-Timestamp'],
                    $f['headers']['X-Moodle-Nonce'],
                    $f['body_raw'],
                    $f['headers']['X-Moodle-Signature']
                ),
                basename($path) . ' must verify'
            );
        }
    }

    public function testRejectsTamperedBody(): void {
        $f = $this->fixture('collective.ensure.json');
        $this->assertFalse((new Signature())->verify(
            $f['secret'],
            $f['headers']['X-Moodle-Timestamp'],
            $f['headers']['X-Moodle-Nonce'],
            $f['body_raw'] . ' ',            // one trailing space
            $f['headers']['X-Moodle-Signature']
        ));
    }

    public function testRejectsWrongSecretAndWrongNonce(): void {
        $f = $this->fixture('collective.ensure.json');
        $sig = new Signature();
        $this->assertFalse($sig->verify('other-secret', $f['headers']['X-Moodle-Timestamp'],
            $f['headers']['X-Moodle-Nonce'], $f['body_raw'], $f['headers']['X-Moodle-Signature']));
        $this->assertFalse($sig->verify($f['secret'], $f['headers']['X-Moodle-Timestamp'],
            'ffffffffffffffffffffffffffffffff', $f['body_raw'], $f['headers']['X-Moodle-Signature']));
    }

    public function testAcceptsBareHexAsWellAsPrefixed(): void {
        $f = $this->fixture('collective.ensure.json');
        $this->assertTrue((new Signature())->verify(
            $f['secret'], $f['headers']['X-Moodle-Timestamp'], $f['headers']['X-Moodle-Nonce'],
            $f['body_raw'], $f['signature']
        ));
    }

    /**
     * canonical-json.md rule 8: an empty body is signed as the two bytes
     * "{}" — the canonical form of an empty map — never the empty string.
     * The health fixture is the one real request that carries no body, so it
     * pins both directions: the fixture's raw bytes verify, and the same
     * signature over "" (what a naive receiver would read from an empty
     * php://input) must NOT verify. That second assertion is the regression
     * guard for HmacAuthMiddleware's empty-body substitution.
     */
    public function testEmptyBodyIsSignedAsAnEmptyMapNotAnEmptyString(): void {
        $f = $this->fixture('health.json');
        $this->assertSame('{}', $f['body_raw']);

        $sig = new Signature();
        $this->assertTrue($sig->verify(
            $f['secret'], $f['headers']['X-Moodle-Timestamp'], $f['headers']['X-Moodle-Nonce'],
            '{}', $f['headers']['X-Moodle-Signature']
        ));
        $this->assertFalse($sig->verify(
            $f['secret'], $f['headers']['X-Moodle-Timestamp'], $f['headers']['X-Moodle-Nonce'],
            '', $f['headers']['X-Moodle-Signature']
        ));
    }
}
