<?php
/**
 * @var array $_
 * @var \OCP\IL10N $l
 *
 * Sensitive values (shared_secret, bot_app_password, moodle_ws_token) are
 * NEVER available here as values — only as *_configured booleans. Do not add
 * them: an admin page that redisplays a secret puts it in every browser cache
 * and screenshot.
 */
?>
<div id="moodle_collectives_sync" class="section">
    <h2><?php p($l->t('Moodle Collectives')); ?></h2>
    <p class="settings-hint">
        <?php p($l->t('Configuration for the companion app that provisions Teams and Collectives from Moodle courses. See the health check on Moodle\'s settings page for live status.')); ?>
    </p>

    <form id="moodle_collectives_sync-form" method="post" action="<?php p($_['save_url']); ?>">
        <input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">

        <fieldset>
            <legend><?php p($l->t('Connection')); ?></legend>

            <p>
                <label for="mcs_nextcloud_base_url"><?php p($l->t('This Nextcloud\'s base URL')); ?></label><br>
                <input type="url" id="mcs_nextcloud_base_url" name="nextcloud_base_url"
                       value="<?php p($_['nextcloud_base_url']); ?>" style="width: 25em;"
                       placeholder="http://nextcloud.example.local">
            </p>

            <p>
                <label for="mcs_allowed_instances"><?php p($l->t('Allow-listed Moodle instances (one per line)')); ?></label><br>
                <textarea id="mcs_allowed_instances" name="allowed_instances" rows="3" style="width: 25em;"
                          ><?php p(implode("\n", json_decode($_['allowed_instances'], true) ?: [])); ?></textarea>
            </p>

            <p>
                <label for="mcs_shared_secret"><?php p($l->t('Shared HMAC secret')); ?></label><br>
                <input type="password" id="mcs_shared_secret" name="shared_secret" style="width: 25em;"
                       placeholder="<?php p($_['shared_secret_configured']
                           ? $l->t('Configured — leave blank to keep it unchanged')
                           : $l->t('Not configured')); ?>">
                <br>
                <em>
                    <?php p($_['shared_secret_configured'] ? $l->t('A secret is set.') : $l->t('No secret is set yet.')); ?>
                </em>
            </p>
        </fieldset>

        <fieldset>
            <legend><?php p($l->t('Bot account')); ?></legend>

            <p>
                <label for="mcs_bot_uid"><?php p($l->t('Bot user id')); ?></label><br>
                <input type="text" id="mcs_bot_uid" name="bot_uid" value="<?php p($_['bot_uid']); ?>" style="width: 25em;">
            </p>

            <p>
                <label for="mcs_bot_app_password"><?php p($l->t('Bot app password')); ?></label><br>
                <input type="password" id="mcs_bot_app_password" name="bot_app_password" style="width: 25em;"
                       placeholder="<?php p($_['bot_app_password_configured']
                           ? $l->t('Configured — leave blank to keep it unchanged')
                           : $l->t('Not configured')); ?>">
                <br>
                <em>
                    <?php p($_['bot_app_password_configured'] ? $l->t('An app password is set.') : $l->t('No app password is set yet.')); ?>
                </em>
            </p>
        </fieldset>

        <fieldset>
            <legend><?php p($l->t('Embedding and contribution reporting')); ?></legend>

            <p>
                <label for="mcs_frame_ancestor_origin"><?php p($l->t('Frame-ancestor origin')); ?></label><br>
                <input type="text" id="mcs_frame_ancestor_origin" name="frame_ancestor_origin"
                       value="<?php p($_['frame_ancestor_origin']); ?>" style="width: 25em;"
                       placeholder="https://moodle.example.local">
                <br>
                <em class="settings-hint">
                    <?php p($l->t('Security-relevant: this is the ONE exact origin (scheme + host + optional port, no wildcard) that is allowed to frame this Nextcloud instance. Leave empty to disable framing entirely.')); ?>
                </em>
            </p>

            <p>
                <input type="checkbox" class="checkbox" id="mcs_allow_cross_site_launch" name="allow_cross_site_launch" value="1"
                       <?php if ($_['allow_cross_site_launch']): ?>checked="checked"<?php endif; ?>>
                <label for="mcs_allow_cross_site_launch"><?php p($l->t('Allow cross-site (third-party cookie) launch mode')); ?></label>
            </p>

            <p>
                <label for="mcs_moodle_base_url"><?php p($l->t('Moodle base URL (for contribution push)')); ?></label><br>
                <input type="url" id="mcs_moodle_base_url" name="moodle_base_url"
                       value="<?php p($_['moodle_base_url']); ?>" style="width: 25em;"
                       placeholder="http://moodle.example.local">
            </p>

            <p>
                <label for="mcs_moodle_ws_token"><?php p($l->t('Moodle web-service token')); ?></label><br>
                <input type="password" id="mcs_moodle_ws_token" name="moodle_ws_token" style="width: 25em;"
                       placeholder="<?php p($_['moodle_ws_token_configured']
                           ? $l->t('Configured — leave blank to keep it unchanged')
                           : $l->t('Not configured')); ?>">
                <br>
                <em>
                    <?php p($_['moodle_ws_token_configured'] ? $l->t('A token is set.') : $l->t('No token is set yet.')); ?>
                </em>
            </p>
        </fieldset>

        <fieldset>
            <legend><?php p($l->t('Advanced')); ?></legend>

            <p>
                <input type="checkbox" class="checkbox" id="mcs_adopt_by_email" name="adopt_by_email" value="1"
                       <?php if ($_['adopt_by_email']): ?>checked="checked"<?php endif; ?>>
                <label for="mcs_adopt_by_email"><?php p($l->t('Adopt an existing account by email when no user map row exists')); ?></label>
            </p>

            <p>
                <label for="mcs_timestamp_window"><?php p($l->t('Signature timestamp window (seconds)')); ?></label><br>
                <input type="number" id="mcs_timestamp_window" name="timestamp_window" min="1"
                       value="<?php p((string)$_['timestamp_window']); ?>">
            </p>

            <p>
                <label for="mcs_debounce_window"><?php p($l->t('Contribution debounce window (seconds)')); ?></label><br>
                <input type="number" id="mcs_debounce_window" name="debounce_window" min="1"
                       value="<?php p((string)$_['debounce_window']); ?>">
            </p>
        </fieldset>

        <p>
            <input type="submit" class="button primary" value="<?php p($l->t('Save')); ?>">
            <span id="mcs-save-status"></span>
        </p>
    </form>
</div>

<script>
(function () {
    var form = document.getElementById('moodle_collectives_sync-form');
    var status = document.getElementById('mcs-save-status');
    if (!form) { return; }
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var data = new FormData(form);
        var params = new URLSearchParams();
        data.forEach(function (value, key) { params.append(key, value); });
        // Unchecked checkboxes are absent from FormData; the controller
        // treats their absence as false via the bool default.
        fetch(form.getAttribute('action'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'requesttoken': OC.requestToken
            },
            body: params.toString()
        }).then(function (response) {
            return response.json().then(function (body) {
                return { ok: response.ok, body: body };
            });
        }).then(function (result) {
            status.textContent = result.ok ? OC.L10N.translate('moodle_collectives_sync', 'Saved.') : (result.body.message || 'Error');
            // Secrets are cleared client-side too: the fields only ever hold
            // what the admin just typed, never a value read back from the
            // server.
            form.querySelectorAll('input[type=password]').forEach(function (input) { input.value = ''; });
        }).catch(function () {
            status.textContent = OC.L10N.translate('moodle_collectives_sync', 'Save failed.');
        });
    });
})();
</script>
