<?php
/**
 * Mode B (Task 5), rendered once per launch, after the four cross-site
 * cookies are already Set-Cookie'd on THIS response.
 *
 * This used to be two templates -- this one plus a separate
 * launch-storage-access.php, selected by a `probe=1`/`sa=1` server round trip
 * back to /launch. That design could not work: the ticket that got the
 * browser here is single-use and its jti is already burnt by the time this
 * renders, so ANY second hit to /launch -- with or without `sa=1` -- comes
 * back 401 "replayed", not the B+ step. See task-5-report.md (C1) for the
 * full history and docs/specs/02-integration/api-contract.md §3 for the
 * amended contract.
 *
 * So there is no second hit, and no reason left for a second template: every
 * state is a visibility toggle on markup that is already on the page,
 * resolved entirely client-side against three server-supplied values:
 *
 *   $_['target']           the collective URL. IN-FRAME navigation only, and
 *                          ONLY when the probe passes -- i.e. only once the
 *                          browser has demonstrably kept the cookies this
 *                          response just set.
 *   $_['moodleReturnUrl']  the Moodle activity page. Where a SUCCESSFUL
 *                          storage-access grant sends the TOP frame, so the
 *                          next launch gets a fresh ticket instead of
 *                          replaying this one.
 *   $_['moodleNewTabUrl']  the same page plus `ncnewtab=1`, which view.php
 *                          honours by forcing the real new-tab outcome. This
 *                          is the ONLY URL any escape from this frame may
 *                          use -- see below.
 *
 * Both Moodle URLs are built server-side ONLY from the stored mapping's own
 * site + cmid (LaunchController property 4, no open redirect).
 *
 * WHY NO ESCAPE MAY POINT AT $_['target'] (N1, Critical, in the task-5
 * re-review). Reaching any escape here means cookiesWork() returned false --
 * the browser did not store the cookies this very response set. That is the
 * entire reason the escape exists. So the first-party jar has no Nextcloud
 * session either, and accounts provisioned by a launch are PASSWORD-LESS by
 * design (SessionEstablisher.php). A top-level hop to the bare collective URL
 * is therefore a login form the student cannot possibly pass, with the Moodle
 * page gone from the frame stack. The only URL that can log a password-less
 * account in is a top-level /launch carrying a FRESH ticket, and only Moodle
 * can mint one -- so every escape goes back through Moodle.
 *
 *   - cookiesWork()                     -> straight into the collective
 *                                          (in-frame; the cookies work).
 *   - fails, a grant was already tried once (`bplus=1` -> alreadyAttemptedGrant)
 *                                        -> mode C. Do not offer the button a
 *                                           second time; see N2 below.
 *   - fails, storage access already granted (a returning visitor)
 *                                        -> straight into the collective.
 *   - fails, storage access API present, not yet granted
 *                                        -> the B+ step: one button. Granting
 *                                           navigates _top to
 *                                           $moodleReturnUrl + `bplus=1` -- a
 *                                           FRESH ticket, not a replay of this
 *                                           one.
 *   - fails, storage access API absent, or the grant is refused
 *                                        -> mode C: a target="_top" link to
 *                                           $moodleNewTabUrl, which re-renders
 *                                           the Moodle activity as the real
 *                                           new-tab launch. That is the floor
 *                                           every path lands on, and it is the
 *                                           only floor that can arrive logged
 *                                           in.
 *
 * ASSUMPTION, NOT ESTABLISHED FACT (N2): the B+ step is built on the premise
 * that a grant made here still applies to the NEXT, independent launch of
 * this frame -- i.e. that launch #2's cookiesWork() or hasStorageAccess()
 * passes. Nothing in this repository exercises that; it is a real-browser
 * question (Task 10). Two known ways it could be false: (a) Safari may report
 * hasStorageAccess() === false on every fresh document and require a per-
 * document request, so launch #2 renders the button again; (b) this response
 * sets its cookies `Partitioned`, while a storage-access grant hands the
 * frame the UNPARTITIONED jar, which a `Partitioned` Set-Cookie does not
 * populate. Either would falsify it. `alreadyAttemptedGrant` bounds the
 * damage regardless: one attempt, then mode C.
 *
 * FAIL-OPEN MARKUP (N3). #mcs-fallback is rendered VISIBLE and the script
 * hides it on load. The previous revision had it `hidden` with only JS to
 * clear that, so JS disabled -- or the CSP nonce below failing to authorise
 * this inline script, or any uncaught exception in the IIFE -- left the
 * student on "Opening…" forever with no way out. The inversion covers all
 * three, which a <noscript> block would not (it does not fire for a script
 * that was served, blocked and never ran).
 */
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title><?php p($l->t('Opening wiki…')); ?></title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #333; }
        button { font-size: 1rem; padding: .6rem 1.2rem; border-radius: .4rem;
                 border: 1px solid #06c; background: #06c; color: #fff; cursor: pointer; }
        p { max-width: 34rem; line-height: 1.5; }
        .muted { color: #666; font-size: .9rem; }
        [hidden] { display: none; }
        @media (prefers-color-scheme: dark) {
            body { background: #181818; color: #eee; } .muted { color: #aaa; }
        }
    </style>
</head>
<body>
    <!-- Hidden by default: without a working script there is nothing to open
         yet, so promising "Opening…" would be a lie. The script shows this
         the moment it runs. -->
    <div id="mcs-opening" hidden><p><?php p($l->t('Opening…')); ?></p></div>

    <div id="mcs-grant" hidden>
        <p><?php p($l->t('This wiki needs permission to open here.')); ?></p>
        <p><button id="mcs-grant-btn"><?php p($l->t('Open the wiki')); ?></button></p>
        <p class="muted"><?php p($l->t('Your browser asks once, then remembers.')); ?></p>
        <p><a href="<?php p($_['moodleNewTabUrl']); ?>" target="_top"><?php p($l->t('Or open it in a new tab')); ?></a></p>
    </div>

    <!-- VISIBLE by default (N3): this is the escape, and it must survive the
         script never running at all. -->
    <div id="mcs-fallback">
        <p><a href="<?php p($_['moodleNewTabUrl']); ?>" target="_top"><?php p($l->t('Open the wiki in a new tab to continue.')); ?></a></p>
    </div>

<script nonce="<?php p(\OC::$server->get(\OC\Security\CSP\ContentSecurityPolicyNonceManager::class)->getNonce()); ?>">
(function () {
    var target = <?php print_unescaped(json_encode($_['target'])); ?>;
    var moodleReturnUrl = <?php print_unescaped(json_encode($_['moodleReturnUrl'])); ?>;
    // $_['moodleNewTabUrl'] is deliberately NOT read here: the escapes it
    // serves are plain anchors in the markup above, so they work with the
    // script dead (N3).
    var alreadyAttemptedGrant = <?php print_unescaped(json_encode((bool)$_['alreadyAttemptedGrant'])); ?>;

    // A successful grant sends the TOP frame back to Moodle for a fresh
    // ticket, carrying the marker that tells the NEXT launch a grant has
    // already been tried once (N2's loop-breaker). Whether Moodle relays the
    // marker back onto the iframe's /launch URL is a Moodle-side concern; if
    // it does not, this degrades to today's behaviour (the button may be
    // offered again), never to something worse.
    var grantedReturnUrl = moodleReturnUrl +
        (moodleReturnUrl.indexOf('?') === -1 ? '?' : '&') + 'bplus=1';

    function show(id) {
        ['mcs-opening', 'mcs-grant', 'mcs-fallback'].forEach(function (x) {
            document.getElementById(x).hidden = (x !== id);
        });
    }

    // Proof the script is alive: this is what hides the fail-open escape
    // (N3). Everything below may now assume JS runs.
    show('mcs-opening');

    // Capability probe, not user-agent sniffing: a UA string does not tell us
    // what this particular user's cookie settings are.
    function cookiesWork() {
        try {
            document.cookie = 'mcs_probe=1; path=/; SameSite=None; Secure; Partitioned';
            return document.cookie.indexOf('mcs_probe=') !== -1;
        } catch (e) {
            return false;
        }
    }

    if (cookiesWork()) {
        // The ONLY place `target` may be navigated to: the browser kept this
        // response's cookies, so the frame carries a real session.
        window.location.replace(target);
        return;
    }

    // N2's loop-breaker. Getting here means a grant was already made on an
    // earlier launch and the cookies STILL do not work, so asking for it
    // again cannot help -- it would just bounce the student between Moodle
    // and this page indefinitely. Drop to the floor instead.
    if (alreadyAttemptedGrant) {
        show('mcs-fallback');
        return;
    }

    if (!(document.requestStorageAccess && document.hasStorageAccess)) {
        show('mcs-fallback');
        return;
    }

    document.hasStorageAccess().then(function (granted) {
        if (granted) {
            // Already granted for this origin pair from an earlier visit --
            // no click needed, straight into the collective.
            window.location.replace(target);
            return;
        }
        show('mcs-grant');
        document.getElementById('mcs-grant-btn').addEventListener('click', function () {
            // requestStorageAccess() is gated on a user gesture, so this call
            // belongs HERE and nowhere else. Never call it on load.
            document.requestStorageAccess().then(function () {
                // NOT target: this frame's ticket is already spent (single-use,
                // burnt on the hit that rendered this very page). Sending the
                // TOP frame back to the Moodle activity mints a fresh one.
                // Whether the grant then carries into that next launch is the
                // assumption recorded at the top of this file, not a fact this
                // code can check -- hence the marker.
                window.top.location.href = grantedReturnUrl;
            }).catch(function () {
                // Refused. Do NOT eject the student from Moodle on their
                // behalf -- they just declined a permission prompt. Show the
                // mode-C escape and let them choose it.
                show('mcs-fallback');
            });
        });
    }).catch(function () {
        show('mcs-fallback');
    });
})();
</script>
</body>
</html>
