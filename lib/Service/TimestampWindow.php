<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * Pure-logic replay-window guard, factored out of HmacAuthMiddleware so it can
 * be unit-tested without the Nextcloud OCP runtime (HmacAuthMiddleware itself
 * extends OCP\AppFramework\Middleware and cannot be instantiated in this app's
 * standalone PHPUnit harness).
 *
 * ctype_digit() rejects a non-numeric timestamp outright, rather than relying
 * on `(int)` casting it to 0 and 0 happening to be far enough from "now" to be
 * rejected by luck. That stops being reliable the moment `timestamp_window` is
 * ever misconfigured very large.
 */
class TimestampWindow {
    public function isValid(string $timestamp, int $now, int $window): bool {
        return $timestamp !== ''
            && ctype_digit($timestamp)
            && abs($now - (int)$timestamp) <= $window;
    }
}
