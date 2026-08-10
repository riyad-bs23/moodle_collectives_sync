<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests;

/**
 * Locates the shared wire fixtures (docs/specs/02-integration/fixtures/) from
 * either environment the suite runs in:
 *
 *   - Inside the dev container, the app is bind-mounted on its own at
 *     apps-extra/moodle_collectives_sync — the repo root (and therefore
 *     docs/) is not present on that filesystem at all. There,
 *     docker-compose.override.yml mounts the fixtures directory separately at
 *     /mnc-fixtures and exports MNC_FIXTURES_DIR=/mnc-fixtures so tests can
 *     find it.
 *   - On a bare host checkout, the full repo is present, so the fixtures are
 *     reachable via a repo-relative path from this file.
 */
final class FixturePath {
    public static function fixturesDir(): string {
        $fromEnv = getenv('MNC_FIXTURES_DIR');
        if (is_string($fromEnv) && $fromEnv !== '' && is_dir($fromEnv)) {
            return rtrim($fromEnv, '/');
        }
        // Fallback: repo-relative, for running on the host.
        // __DIR__ = nextcloud-app/moodle_collectives_sync/tests
        // ../../../ = repo root
        return __DIR__ . '/../../../docs/specs/02-integration/fixtures';
    }
}
