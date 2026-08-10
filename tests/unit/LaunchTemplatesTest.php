<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Task 5's mode-B template, checked for the properties that are easy to get
 * wrong by "simplifying" the markup later.
 *
 * As of the C1 review fix, `launch-probe.php` is the ONLY mode-B template:
 * what used to be two templates (`launch-probe.php` + a separate
 * `launch-storage-access.php`, selected by a `probe=1`/`sa=1` server round
 * trip) is now one, because that round trip replayed the single-use ticket's
 * burnt `jti` and could never reach the B+ step at all -- see task-5-report.md
 * for the full history. Everything (cookie probe, B+ step, mode-C escape) is
 * resolved client-side from one response.
 *
 * This template calls \OC::$server->get(...) for the CSP nonce, which needs a
 * fully booted Nextcloud -- unavailable to a plain PHPUnit run (see
 * LaunchControllerTest's own launch-error.php test for the same constraint on
 * a simpler template). So this reads the raw template SOURCE rather than
 * executing it: the properties below are structural/textual (call ordering,
 * which literal strings are user-facing, which URL a link points at) and
 * don't need the template actually rendered to be checked honestly.
 *
 *   1. requestStorageAccess() requires a user gesture. A page that calls it
 *      outside a click handler (e.g. on load, hoisted above the handler, or
 *      appended after it) is broken by design -- the browser silently refuses.
 *   2. A successful cookie probe must navigate straight into the collective,
 *      not detour through the interstitial.
 *   3. The mode-C escape must always be present AND must leave the frame via
 *      Moodle (`moodleNewTabUrl`), never straight to the collective
 *      (`target`) -- see N1 in task-5-rereview.md: reaching any escape means
 *      the browser kept none of this response's cookies, so the bare
 *      collective URL is a login form a password-less launch account can
 *      never pass. `target` is correct for IN-FRAME navigation only, and only
 *      once the probe has passed.
 *   4. The escape must survive the script never running (JS off, CSP-blocked
 *      nonce, uncaught exception): it is visible in the markup and JS hides
 *      it, not the reverse.
 *   5. Every state the merged template owns must stay reachable -- collapsing
 *      two templates into one made it cheap to lose one silently.
 *   6. The visible copy must never mention cookies, SameSite, iframes or
 *      Nextcloud, even though the surrounding JS necessarily does
 *      (document.cookie, requestStorageAccess, SameSite=None). Only the
 *      $l->t(...) string literals are user-facing.
 */
class LaunchTemplatesTest extends TestCase {
    private const TEMPLATE = 'launch-probe.php';

    private function source(): string {
        $path = __DIR__ . '/../../templates/' . self::TEMPLATE;
        $this->assertFileExists($path);
        return file_get_contents($path);
    }

    private function scriptBody(): string {
        $src = $this->source();
        $this->assertMatchesRegularExpression('#<script\b[^>]*>(.*)</script>#is', $src);
        preg_match('#<script\b[^>]*>(.*)</script>#is', $src, $m);
        return $m[1];
    }

    /**
     * The click handler is the only place requestStorageAccess() may be
     * called. Locating it by walking matched braces (rather than just
     * comparing string positions) is what actually proves the gesture
     * requirement: a position-only check (`strpos($listener) < strpos($call)`)
     * would pass for a call hoisted BEFORE the handler is even reached in a
     * false-positive way in some layouts, but more importantly would not catch
     * one APPENDED AFTER the handler's own closing brace -- still textually
     * "after the opening paren of addEventListener", never actually inside the
     * function body the browser gates on a gesture. Bracket-matching the
     * handler's own body and requiring every occurrence of the call in the
     * whole script to fall inside it catches both directions.
     */
    public function testStorageAccessIsOnlyRequestedInsideTheClickHandler(): void {
        $script = $this->scriptBody();

        $listenerAt = strpos($script, "addEventListener('click'");
        $this->assertNotFalse($listenerAt, 'no click listener found at all');

        $braceStart = strpos($script, '{', $listenerAt);
        $this->assertNotFalse($braceStart, "click listener's function body has no opening brace");

        $depth = 0;
        $bodyEnd = null;
        for ($i = $braceStart, $len = strlen($script); $i < $len; $i++) {
            if ($script[$i] === '{') {
                $depth++;
            } elseif ($script[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $bodyEnd = $i;
                    break;
                }
            }
        }
        $this->assertNotNull($bodyEnd, "could not find the click handler's matching closing brace");
        $handlerBody = substr($script, $braceStart, $bodyEnd - $braceStart + 1);

        $totalCalls = substr_count($script, 'requestStorageAccess()');
        $callsInsideHandler = substr_count($handlerBody, 'requestStorageAccess()');

        $this->assertGreaterThan(0, $totalCalls, 'requestStorageAccess() is never called');
        $this->assertSame(
            $totalCalls,
            $callsInsideHandler,
            'requestStorageAccess() must be called ONLY from inside the click handler -- ' .
            'found at least one call outside it (before, hoisted, or appended after)'
        );
    }

    /**
     * A successful cookie write must navigate straight into the collective --
     * the whole point of mode B proper is that most browsers never see any
     * interstitial at all.
     */
    public function testASuccessfulCookieProbeNavigatesStraightToTarget(): void {
        $script = $this->scriptBody();
        $this->assertMatchesRegularExpression(
            '/cookiesWork\(\)\s*\)\s*\{[^}]*location\.replace\(target\)/s',
            $script,
            'a successful cookie probe must navigate straight to target, not detour through the interstitial'
        );
    }

    /**
     * Granting storage access must NOT reload this same URL (it would replay
     * the single-use ticket's already-burnt jti -- see C1 in
     * task-5-report.md). It must navigate the TOP frame to the Moodle return
     * URL, which mints a fresh ticket -- and carry the `bplus=1` marker, so
     * a launch that comes back here after a grant that did not take can stop
     * offering the button instead of looping (N2).
     */
    public function testGrantingStorageAccessNavigatesTopToTheMoodleReturnUrlNotTarget(): void {
        $handlerBody = $this->clickHandlerBody();
        $this->assertMatchesRegularExpression(
            '/requestStorageAccess\(\)\s*\.then\([^)]*function\s*\([^)]*\)\s*\{.*?window\.top\.location\.href\s*=\s*grantedReturnUrl/s',
            $handlerBody,
            'granting storage access must navigate _top to the Moodle return URL, not reload this ticket URL'
        );

        $script = $this->scriptBody();
        $this->assertMatchesRegularExpression(
            '/var\s+grantedReturnUrl\s*=\s*moodleReturnUrl\b.*?bplus=1/s',
            $script,
            "the grant's return navigation must derive from moodleReturnUrl and carry bplus=1 (N2's loop-breaker marker)"
        );
    }

    /**
     * N1, the Critical finding this round closes. Every top-level escape must
     * go back through Moodle (`moodleNewTabUrl`, which view.php honours as
     * `ncnewtab=1` and turns into a real ticketed new-tab launch), never
     * straight to `target`.
     *
     * Reaching an escape at all means cookiesWork() returned false: the
     * browser stored none of the cookies this response just set. So the
     * first-party jar has no session either, and launch-provisioned accounts
     * are password-less (SessionEstablisher.php) -- a top-level hop to the
     * bare collective URL is a login form the student cannot pass, with
     * Moodle gone from the frame stack.
     */
    public function testEveryTopLevelEscapeGoesThroughMoodleNeverStraightToTheCollective(): void {
        $src = $this->source();

        preg_match_all('/<a\s+href="([^"]*)"\s+target="_top"/', $src, $anchors);
        $this->assertGreaterThanOrEqual(
            2,
            count($anchors[1]),
            'expected a target="_top" escape in BOTH the B+ step and the mode-C floor'
        );
        foreach ($anchors[1] as $href) {
            $this->assertStringContainsString(
                'moodleNewTabUrl',
                $href,
                "a target=\"_top\" escape points at \"{$href}\" -- every escape must route back through Moodle"
            );
            $this->assertStringNotContainsString(
                "\$_['target']",
                $href,
                'a target="_top" escape points straight at the collective URL: that is a login page a '
                . 'password-less launch account can never pass (N1)'
            );
        }

        // ...and the same rule for the scripted escapes: window.top may only
        // ever be sent to a Moodle URL.
        $script = $this->scriptBody();
        preg_match_all('/window\.top\.location\.href\s*=\s*([A-Za-z_$][\w$]*)/', $script, $tops);
        $this->assertNotEmpty($tops[1], 'the B+ grant no longer navigates the top frame at all');
        foreach ($tops[1] as $dest) {
            // grantedReturnUrl is moodleReturnUrl + the bplus marker; that
            // derivation is pinned by
            // testGrantingStorageAccessNavigatesTopToTheMoodleReturnUrlNotTarget.
            $this->assertContains(
                $dest,
                ['moodleReturnUrl', 'moodleNewTabUrl', 'grantedReturnUrl'],
                "the top frame is navigated to `{$dest}` -- only a Moodle-mediated URL may leave the frame (N1)"
            );
        }

        // `target` stays legal for IN-FRAME navigation, and only there.
        preg_match_all('/([\w.]*location)\.replace\(target\)/', $script, $replaces);
        $this->assertNotEmpty($replaces[1], 'the happy path must still navigate to target');
        foreach ($replaces[1] as $obj) {
            $this->assertSame(
                'window.location',
                $obj,
                'target may only be navigated to in-frame (the probe passed); '
                . "found `{$obj}.replace(target)`"
            );
        }
    }

    /**
     * N3: the escape must survive the script never running -- JS disabled, the
     * CSP nonce failing to authorise the inline script, or any uncaught
     * exception in the IIFE. So #mcs-fallback is rendered VISIBLE and the
     * script hides it as its first act; the previous revision had it `hidden`
     * with only JS to clear that, which left a dead "Opening…" page.
     */
    public function testTheModeCEscapeIsVisibleWithoutJavaScript(): void {
        $src = $this->source();

        $this->assertMatchesRegularExpression(
            '/<div\s+id="mcs-fallback"\s*>/',
            $src,
            '#mcs-fallback must NOT be hidden in the markup: it is the only thing a student '
            . 'with no working script can act on (N3)'
        );

        $script = $this->scriptBody();
        $showAt = strpos($script, "show('mcs-opening')");
        $probeAt = strpos($script, 'if (cookiesWork())');
        $this->assertNotFalse($showAt, 'nothing hides the fail-open escape once the script runs');
        $this->assertNotFalse($probeAt, 'the cookie probe is gone');
        $this->assertLessThan(
            $probeAt,
            $showAt,
            'the script must prove it is running (hiding the fallback) before it starts resolving states'
        );
    }

    /**
     * N4: merging two templates into one made it cheap to lose a state
     * silently -- delete a `show(...)` call and the page becomes a permanent
     * "Opening…" for exactly the browsers the state exists for, with the
     * suite still green. Pin each entry point.
     */
    public function testEveryDegradedStateIsActuallyReachable(): void {
        $script = $this->scriptBody();

        $this->assertMatchesRegularExpression(
            '/hasStorageAccess\(\)\.then\(function\s*\([^)]*\)\s*\{.*?show\(\'mcs-grant\'\)/s',
            $script,
            'the B+ step is never shown: nothing calls show(\'mcs-grant\')'
        );
        $this->assertMatchesRegularExpression(
            '/if\s*\(!\(document\.requestStorageAccess\s*&&\s*document\.hasStorageAccess\)\)\s*\{\s*show\(\'mcs-fallback\'\)/s',
            $script,
            'a browser without the storage-access API never reaches mode C'
        );
        $this->assertMatchesRegularExpression(
            '/\}\)\.catch\(function\s*\([^)]*\)\s*\{\s*show\(\'mcs-fallback\'\)\s*;?\s*\}\)\s*;?\s*\}\)\(\)/s',
            $script,
            'a rejected hasStorageAccess() never reaches mode C'
        );
    }

    /**
     * N5: the student declined a browser permission prompt. Ejecting them
     * from Moodle on the strength of that -- which the previous revision did,
     * automatically, straight to the collective URL -- is both a spec
     * divergence and (per N1) a dead end. Show the escape and let them
     * choose it.
     */
    public function testARefusedGrantShowsTheEscapeInsteadOfEjectingTheStudent(): void {
        $handlerBody = $this->clickHandlerBody();
        $this->assertMatchesRegularExpression(
            '/\.catch\(function\s*\([^)]*\)\s*\{.*?show\(\'mcs-fallback\'\)/s',
            $handlerBody,
            'a refused grant must fall back to the mode-C escape, in place'
        );
        $this->assertStringNotContainsString(
            'window.top.location.href = target',
            $handlerBody,
            'a refused grant must not navigate the top frame anywhere by itself'
        );
    }

    /**
     * N2's loop-breaker. `bplus=1` (surfaced by LaunchController as
     * `alreadyAttemptedGrant`) means a grant was already made once, via a
     * fresh ticket, and the cookies STILL do not work. Asking again cannot
     * help; without this the student can bounce between Moodle and this page
     * indefinitely. It must short-circuit BEFORE the grant is offered.
     */
    public function testALoopBreakerSuppressesTheGrantOfferOnASecondAttempt(): void {
        $src = $this->source();
        $this->assertStringContainsString(
            "json_encode((bool)\$_['alreadyAttemptedGrant'])",
            $src,
            'the template must read the loop-breaker marker the controller supplies'
        );

        $script = $this->scriptBody();
        $this->assertMatchesRegularExpression(
            '/if\s*\(alreadyAttemptedGrant\)\s*\{\s*show\(\'mcs-fallback\'\)\s*;\s*return\s*;\s*\}/s',
            $script,
            'a second attempt must drop straight to the mode-C floor'
        );

        $breakerAt = strpos($script, 'if (alreadyAttemptedGrant)');
        $offerAt = strpos($script, "show('mcs-grant')");
        $this->assertNotFalse($breakerAt);
        $this->assertNotFalse($offerAt);
        $this->assertLessThan(
            $offerAt,
            $breakerAt,
            'the loop-breaker must run before the grant is offered, or it breaks no loop'
        );
    }

    public function testVisibleCopyNeverMentionsCookiesSameSiteIframesOrNextcloud(): void {
        $src = $this->source();

        // The visible copy is exactly the string literals passed to $l->t():
        // everything else (script bodies, attribute plumbing, HTML skeleton)
        // is implementation, not something a student reads.
        preg_match_all('/\$l->t\(\s*([\'"])(.*?)\1\s*\)/s', $src, $matches);
        $this->assertNotEmpty($matches[2], 'no $l->t() strings to check -- template broken');

        foreach ($matches[2] as $copy) {
            $lower = strtolower($copy);
            foreach (['cookie', 'samesite', 'iframe', 'nextcloud'] as $word) {
                $this->assertStringNotContainsString(
                    $word,
                    $lower,
                    "leaked the word '{$word}' in visible copy: \"{$copy}\""
                );
            }
        }
    }

    /** @return string the body of the click handler, bracket-matched like the test above. */
    private function clickHandlerBody(): string {
        $script = $this->scriptBody();
        $listenerAt = strpos($script, "addEventListener('click'");
        $braceStart = strpos($script, '{', $listenerAt);
        $depth = 0;
        $bodyEnd = null;
        for ($i = $braceStart, $len = strlen($script); $i < $len; $i++) {
            if ($script[$i] === '{') {
                $depth++;
            } elseif ($script[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $bodyEnd = $i;
                    break;
                }
            }
        }
        return substr($script, $braceStart, $bodyEnd - $braceStart + 1);
    }
}
