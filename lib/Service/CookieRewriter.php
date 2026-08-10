<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * Launch mode B. Nextcloud's session cookies are SameSite=Lax (hardcoded at
 * Session/Internal.php:214 and CryptoWrapper.php:65), so a cross-site frame never
 * receives them and Collectives renders logged out. We re-issue the four cookies a
 * framed session needs with SameSite=None; Secure; Partitioned.
 *
 * Raw header strings rather than setcookie(): PHP has no Partitioned flag.
 * Cookie names mirror Request::getProtectedCookieName() exactly.
 *
 * See docs/specs/01-architecture/authentication-and-security.md §4.3.
 */
class CookieRewriter {

    public const PASSPHRASE_COOKIE = 'oc_sessionPassphrase';

    /** @return list<string> */
    public function headersFor(
        array $cookieParams,
        string $sessionName,
        string $sessionId,
        ?string $passphrase,
    ): array {
        $secure = ($cookieParams['secure'] ?? false) === true;
        if (!$secure) {
            throw new \RuntimeException(
                'refusing to emit SameSite=None without Secure: browsers would drop these cookies'
            );
        }
        $path = (string)($cookieParams['path'] ?? '/');
        $prefix = ($secure && $path === '/') ? '__Host-' : '';

        $cookies = [
            $sessionName => $sessionId,
        ];
        if ($passphrase !== null && $passphrase !== '') {
            $cookies[self::PASSPHRASE_COOKIE] = $passphrase;
        }
        // Lax satisfies SameSiteCookieMiddleware on index.php routes; strict is
        // required by /remote.php, i.e. by in-frame attachments and WebDAV.
        $cookies[$prefix . 'nc_sameSiteCookielax'] = 'true';
        $cookies[$prefix . 'nc_sameSiteCookiestrict'] = 'true';

        $headers = [];
        foreach ($cookies as $name => $value) {
            $headers[] = sprintf(
                '%s=%s; path=/; HttpOnly; Secure; SameSite=None; Partitioned',
                $name,
                rawurlencode((string)$value)
            );
        }
        return $headers;
    }

    /**
     * $passphrase must be the value SessionEstablisher::currentSessionPassphrase()
     * captured for THIS request -- never $_COOKIE, which is proven (see that
     * method's docblock) to be stale/empty for this specific cookie on every
     * single hit inside a cross-site frame, not just the first. There used to be
     * a `$_COOKIE[self::PASSPHRASE_COOKIE]` fallback here for a bare zero-arg
     * call; it was dead code by the same proof that motivated this parameter in
     * the first place, and its only caller (LaunchController) already refuses to
     * proceed at all when it has no live passphrase to pass -- see
     * LaunchController::launch()'s CROSS_SITE branch. A required parameter makes
     * that the only way to call this correctly.
     */
    public function reissueForCrossSite(string $passphrase): void {
        $headers = $this->headersFor(
            session_get_cookie_params(),
            session_name(),
            session_id(),
            $passphrase
        );
        foreach ($headers as $header) {
            header('Set-Cookie: ' . $header, false);
        }
    }
}
