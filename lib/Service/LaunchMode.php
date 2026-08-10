<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * Resolves the mode the /launch controller actually uses, from the mode Moodle
 * requested (D2: A same-site / B cross-site — Moodle never asks for B+ or C,
 * those are browser-side degradations decided by the client at Task 5).
 *
 * This class does not compute a same-site/cross-site decision of its own; that
 * decision already happened on the Moodle side (see
 * mod_nextcloudcollective\local\launch_mode::resolve()) and arrives as the
 * $requested parameter. This class only validates the precondition mode B
 * actually needs before honouring it.
 */
class LaunchMode {
    public const SAME_SITE = 'same-site';
    public const CROSS_SITE = 'cross-site';

    /**
     * @throws \InvalidArgumentException when cross-site is requested but this
     *         instance has it disabled, or the request did not arrive over
     *         HTTPS — SameSite=None is only honoured by browsers with Secure,
     *         so emitting those cookies over plain HTTP would produce a
     *         silently logged-out frame rather than a working one.
     */
    public function effective(string $requested, bool $isSecure, bool $allowCrossSite): string {
        if ($requested !== self::CROSS_SITE) {
            return self::SAME_SITE;
        }
        if (!$allowCrossSite) {
            throw new \InvalidArgumentException('cross-site launches are disabled on this instance');
        }
        if (!$isSecure) {
            throw new \InvalidArgumentException('cross-site launch requires HTTPS (SameSite=None needs Secure)');
        }
        return self::CROSS_SITE;
    }
}
