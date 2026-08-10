<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Db\DedupeMapper;
use OCA\MoodleCollectivesSync\Exception\TicketException;

/**
 * Verify, THEN parse. Never the other way round: a parser fed unverified bytes is
 * an attack surface, and a crash there would leak a stack trace instead of a 401.
 */
class TicketVerifier {
    /** Ceiling on ticket lifetime, seconds. Mirrors the minter's own TTL. */
    private const MAX_TTL = 60;


    /** @param callable():int $clock */
    public function __construct(
        private Signature $signature,
        private DedupeMapper $dedupe,
        private string $secret,
        private array $allowedIssuers,
        private $clock,
    ) {
    }

    public function verify(string $ticket): array {
        if ($this->secret === '') {
            throw new TicketException('not_configured');
        }

        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new TicketException('malformed');
        }
        [$payload, $mac] = $parts;

        // 1. signature over the payload string exactly as received
        $expected = hash_hmac('sha256', $payload, $this->secret, true);
        $provided = $this->b64Decode($mac);
        if ($provided === '' || !hash_equals($expected, $provided)) {
            throw new TicketException('bad_signature');
        }

        // 2. only now is it safe to decode
        $json = $this->b64Decode($payload);
        $claims = json_decode($json, true);
        if (!is_array($claims)) {
            throw new TicketException('malformed_claims');
        }
        foreach (['iss', 'sub', 'cmid', 'collective_id', 'slug', 'level', 'jti', 'iat', 'exp'] as $required) {
            if (!array_key_exists($required, $claims)) {
                throw new TicketException('missing_claim_' . $required);
            }
        }

        // 3. expiry, with a small allowance for clock skew on `iat`
        $now = ($this->clock)();
        if ((int)$claims['exp'] < $now) {
            throw new TicketException('expired');
        }
        if ((int)$claims['iat'] > $now + 60) {
            throw new TicketException('issued_in_future');
        }
        // Enforce the TTL ceiling on THIS side too, rather than trusting the minter's
        // own constant. The signature only proves the ticket came from a holder of the
        // shared secret — it says nothing about that holder being correctly
        // configured. A Moodle that shipped, or was patched to, a one-hour TTL would
        // otherwise widen the replay window of every launch by 60x and nothing here
        // would object. The plan's constraint is "TTL <= 60 s"; a constraint only one
        // side checks is a convention, not a control.
        if ((int)$claims['exp'] - (int)$claims['iat'] > self::MAX_TTL) {
            throw new TicketException('ttl_too_long');
        }

        // 4. issuer allow-list
        if (!in_array((string)$claims['iss'], $this->allowedIssuers, true)) {
            throw new TicketException('unknown_issuer');
        }

        // 5. burn the jti — single use. Claimed AFTER signature checks so a forged
        //    ticket cannot consume a legitimate jti.
        $ttl = max(60, (int)$claims['exp'] - $now) + 600;
        if (!$this->dedupe->claim(DedupeMapper::KIND_JTI, (string)$claims['jti'], $now + $ttl)) {
            throw new TicketException('replayed');
        }

        return $claims;
    }

    private function b64Decode(string $encoded): string {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
