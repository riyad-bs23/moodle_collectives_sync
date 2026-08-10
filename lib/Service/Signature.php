<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

class Signature {
    public function sign(string $secret, string $timestamp, string $nonce, string $body): string {
        return hash_hmac('sha256', $timestamp . '.' . $nonce . '.' . $body, $secret);
    }

    public function verify(
        string $secret,
        string $timestamp,
        string $nonce,
        string $rawBody,
        string $providedHeader,
    ): bool {
        $provided = str_starts_with($providedHeader, 'sha256=')
            ? substr($providedHeader, 7)
            : $providedHeader;
        $expected = $this->sign($secret, $timestamp, $nonce, $rawBody);
        // Constant time, and no early length exit.
        return hash_equals($expected, $provided);
    }
}
