<?php
/**
 * @var array $_
 * @var \OCP\IL10N $l
 *
 * Rendered INSIDE the Moodle iframe, to a browser that has no Nextcloud
 * session at all. Deliberately says nothing about cookies, SameSite, framing,
 * or Nextcloud itself: a student wants their wiki, and every one of those
 * words is either an enumeration hint for an attacker or a support ticket this
 * page cannot resolve anyway. The real reason lives in the server log, keyed
 * by the same request.
 */
$kind = (string)($_['kind'] ?? 'rejected');
$messages = [
    'expired' => $l->t('This session expired. Reload the page to continue.'),
    'revoked' => $l->t('Your access to this wiki was removed. Contact your teacher.'),
    'notready' => $l->t('This wiki isn\'t set up yet.'),
    'misconfigured' => $l->t('This wiki isn\'t configured correctly. Please tell your site administrator.'),
    'rejected' => $l->t('This wiki couldn\'t be opened. Reload the page to try again.'),
];
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title><?php p($l->t('Wiki')); ?></title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #333; background: #fff; }
        p { max-width: 40rem; line-height: 1.5; }
        a { color: #06c; }
        @media (prefers-color-scheme: dark) { body { background: #181818; color: #eee; } a { color: #6ab7ff; } }
    </style>
</head>
<body>
    <p><?php p($messages[$kind] ?? $messages['rejected']); ?></p>
    <p>
        <!-- _top, never _self: reloading just the frame would re-present the
             same dead ticket in the URL instead of asking Moodle for a fresh one. -->
        <a href="javascript:window.top.location.reload()" target="_top"><?php p($l->t('Reload')); ?></a>
    </p>
</body>
</html>
