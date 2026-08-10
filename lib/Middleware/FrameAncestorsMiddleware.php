<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Middleware;

use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;

/**
 * Registered GLOBALLY (`registerMiddleware($class, global: true)`), so it also
 * amends responses from OTHER apps -- Collectives, `/remote.php`, the files
 * app -- everything a framed session touches. That is deliberate and is the
 * only supported way to relax another app's CSP; see
 * docs/specs/01-architecture/authentication-and-security.md §4.1 and §4.4.
 *
 * What this DOES affect: every response's `frame-ancestors` CSP directive and
 * its `X-Frame-Options` header, but ONLY when a valid `frame_ancestor_origin`
 * is configured -- and then only by ADDING that one origin alongside the
 * existing 'self', never by removing 'self' or any other CSP directive
 * (script-src, style-src, etc). It does not touch authentication, CSRF
 * tokens, session cookies, or any other security control.
 *
 * What this does NOT affect: an install that never sets
 * `frame_ancestor_origin` gets byte-for-byte the same responses as if this
 * app were not installed at all -- fail closed, not fail open. An invalid
 * value (wildcard, path, whitespace, a second comma-joined origin) is
 * refused the same way: treated as if nothing were configured, never
 * "fixed up" by guessing.
 *
 * The clickjacking trade-off this represents -- the named origin can frame
 * ALL of Nextcloud, not only Collectives -- is deliberate and documented in
 * authentication-and-security.md §4.4. It is not silently broadened here.
 */
class FrameAncestorsMiddleware extends Middleware {

    public function __construct(private string $origin) {
    }

    public function afterController($controller, $methodName, Response $response): Response {
        $origin = $this->validOrigin($this->origin);
        if ($origin === null) {
            // Empty or invalid configuration is a no-op: this app's presence
            // must not change a site's framing posture unless an
            // administrator has explicitly opted in with a valid origin.
            return $response;
        }

        $policy = $response->getContentSecurityPolicy();
        if ($policy !== null) {
            $policy->addAllowedFrameAncestorDomain($origin);
            $response->setContentSecurityPolicy($policy);
        }

        // X-Frame-Options: SAMEORIGIN cannot express "this one other origin
        // too" -- it is all-or-nothing -- so a browser that honours it over
        // CSP would still show a blank frame even with frame-ancestors set
        // correctly above. Two removals, for two different sources:
        //   1. addHeader(..., null) deletes it from THIS Response object's own
        //      header bag, in case a controller (this app's or another's) set
        //      it directly -- this is what the tests below exercise.
        //   2. header_remove() covers PHP-level headers set outside the
        //      Response object. Neither touches the stock Apache .htaccess,
        //      which sets X-Frame-Options via `Header always set` AFTER PHP
        //      runs and suppresses the PHP fallback (SetEnv
        //      modHeadersAvailable true) -- that copy is why the deployment
        //      docs also require a proxy-level strip
        //      (docker/nextcloud/vhost.d/nextcloud.mnc.local:
        //      `proxy_hide_header X-Frame-Options;`). Handled here anyway,
        //      rather than relying solely on a proxy the customer may not run.
        $response->addHeader('X-Frame-Options', null);
        if (!headers_sent()) {
            header_remove('X-Frame-Options');
        }

        return $response;
    }

    /**
     * Exactly one origin: scheme + host + optional port. No wildcards, no
     * paths, no whitespace, no comma-smuggled second origin. Anything else is
     * refused rather than sanitised -- a half-understood origin is not
     * something to guess about, and fail-closed only holds if "anything not
     * recognised" refuses rather than falls through.
     */
    private function validOrigin(string $candidate): ?string {
        $candidate = trim($candidate);
        if ($candidate === ''
            || str_contains($candidate, '*')
            || str_contains($candidate, ',')
            || preg_match('/\s/', $candidate)
        ) {
            return null;
        }
        if (!preg_match('#^https?://[a-z0-9.\-]+(:\d{1,5})?$#i', $candidate)) {
            return null;
        }
        return $candidate;
    }
}
