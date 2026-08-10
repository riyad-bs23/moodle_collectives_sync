<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\DedupeMapper;
use OCA\MoodleCollectivesSync\Exception\TicketException;
use OCA\MoodleCollectivesSync\Service\Signature;
use OCA\MoodleCollectivesSync\Service\TicketVerifier;
use OCA\MoodleCollectivesSync\Tests\FixturePath;
use PHPUnit\Framework\TestCase;

class TicketVerifierTest extends TestCase {
    private function fixture(): array {
        $path = FixturePath::fixturesDir() . '/launch-ticket.json';
        return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function verifier(bool $jtiFresh = true, ?int $now = null): TicketVerifier {
        $f = $this->fixture();
        $dedupe = $this->createMock(DedupeMapper::class);
        $dedupe->method('claim')->willReturn($jtiFresh);
        return new TicketVerifier(
            new Signature(),
            $dedupe,
            $f['secret'],
            ['http://moodle.mnc.local'],
            fn() => $now ?? ($f['claims']['iat'] + 5)
        );
    }

    public function testValidTicketYieldsClaims(): void {
        $f = $this->fixture();
        $claims = $this->verifier()->verify($f['ticket']);
        $this->assertSame(88, $claims['sub']);
        $this->assertSame('cs101-course-wiki', $claims['slug']);
        $this->assertSame(1, $claims['level']);
    }

    public function testExpiredTicketIsRejected(): void {
        $f = $this->fixture();
        $this->expectException(TicketException::class);
        $this->verifier(true, $f['claims']['exp'] + 1)->verify($f['ticket']);
    }

    public function testReplayedJtiIsRejected(): void {
        $f = $this->fixture();
        $this->expectException(TicketException::class);
        $this->verifier(false)->verify($f['ticket']);
    }

    /**
     * Discrimination proof for verify-then-parse ordering: the reason must be
     * exactly 'bad_signature', not merely "some TicketException". If the
     * implementation parsed before verifying, this payload (invalid JSON) would
     * be rejected at the is_array()/malformed_claims step instead — a different
     * reason — so asserting the exact reason fails the moment the order is
     * wrong, rather than passing vacuously on "an exception was thrown".
     */
    public function testTamperedClaimsAreRejectedBeforeParsing(): void {
        $f = $this->fixture();
        [$payload, $mac] = explode('.', $f['ticket']);
        // Valid base64url, invalid JSON: a verifier that parsed first would crash
        // here instead of returning a clean 401.
        $forged = rtrim(strtr(base64_encode('not json at all'), '+/', '-_'), '=');
        $threw = false;
        try {
            $this->verifier()->verify($forged . '.' . $mac);
        } catch (TicketException $e) {
            $threw = true;
            $this->assertSame('bad_signature', $e->getReason());
        }
        $this->assertTrue($threw, 'expected a TicketException');
    }

    public function testUnknownIssuerIsRejected(): void {
        $f = $this->fixture();
        $dedupe = $this->createMock(DedupeMapper::class);
        $dedupe->method('claim')->willReturn(true);
        $verifier = new TicketVerifier(
            new Signature(), $dedupe, $f['secret'], ['http://elsewhere.example'],
            fn() => $f['claims']['iat'] + 5
        );
        $this->expectException(TicketException::class);
        $verifier->verify($f['ticket']);
    }

    public function testMalformedTicketWithoutASeparatorIsRejected(): void {
        $this->expectException(TicketException::class);
        $this->verifier()->verify('no-separator-here');
    }

    /**
     * Activity-binding half of "audience and instance binding": the payload IS
     * the signed bytes (no separate unsigned header the way a JWT has one), so
     * rebinding a ticket to a different activity's cmid without re-signing must
     * fail the MAC check, not silently swap the claim.
     */
    public function testTicketReboundToADifferentActivityIsRejected(): void {
        $f = $this->fixture();
        [, $mac] = explode('.', $f['ticket']);
        $claims = $f['claims'];
        $claims['cmid'] = 999; // a different activity's course-module id
        $reboundPayload = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        $this->expectException(TicketException::class);
        $this->verifier()->verify($reboundPayload . '.' . $mac);
    }
    /**
     * The TTL ceiling is enforced on the VERIFY side, not just trusted from the
     * minter. A valid signature proves the ticket came from a holder of the shared
     * secret; it says nothing about that holder being correctly configured. A Moodle
     * patched to a one-hour TTL would otherwise widen every launch's replay window
     * 60x with nothing objecting.
     */
    public function testATicketWithAnOverlongTtlIsRejected(): void {
        $f = $this->fixture();
        $claims = $f['claims'];
        $claims['exp'] = $claims['iat'] + 3600;      // an hour, not a minute
        $payload = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        $mac = rtrim(strtr(base64_encode(
            hash_hmac('sha256', $payload, $f['secret'], true)), '+/', '-_'), '=');

        $this->expectException(TicketException::class);
        $this->expectExceptionMessage('ttl_too_long');
        $this->verifier(true, $claims['iat'] + 5)->verify($payload . '.' . $mac);
    }
}
