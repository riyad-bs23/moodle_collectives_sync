/**
 * Enforces embedded UI isolation inside the Moodle iframe.
 *
 * When Nextcloud is visited directly at top-level (window.self === window.top),
 * this script immediately exits so the user retains their full Nextcloud
 * dashboard, header, navigation menus, and logout options.
 *
 * When Nextcloud is embedded inside an iframe (window.self !== window.top),
 * this script adds the `is-embedded` class to <html> so embedded.css rules
 * take effect.
 */
(function () {
    var isFramed = false;
    try {
        isFramed = (window.self !== window.top);
    } catch (e) {
        // Cross-origin access threw SecurityError -> definitely inside an iframe
        isFramed = true;
    }

    if (!isFramed) {
        return;
    }

    function markEmbedded() {
        if (document.documentElement && !document.documentElement.classList.contains('is-embedded')) {
            document.documentElement.classList.add('is-embedded');
        }
    }

    markEmbedded();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', markEmbedded);
    }
    setInterval(markEmbedded, 500);
}());
