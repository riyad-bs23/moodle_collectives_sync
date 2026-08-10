<?php
declare(strict_types=1);

/**
 * Task 4 is the first task whose tests mock classes that extend real OCP
 * types (Entity, QBMapper) or type-hint real OCP/PSR interfaces (IUser,
 * IUserManager, LoggerInterface). PHPUnit's mock generator needs those
 * classes to actually resolve via the autoloader, which the app's own
 * composer.json intentionally does not provide (no runtime dependencies).
 *
 * When this app is mounted inside a real Nextcloud install (as it is in
 * the dev container, under apps-extra/), the server already ships those
 * classes via its own generated, side-effect-free composer autoloaders.
 * Pull those in first, purely for tests, before falling back to the app's
 * own autoloader. Off the container (e.g. a bare host checkout) these
 * paths simply don't exist and are skipped — tests that don't touch OCP
 * types still run fine there.
 */
$serverRoot = dirname(__DIR__, 3);
foreach ([
    $serverRoot . '/3rdparty/autoload.php',     // psr/log and friends bundled with Nextcloud
    $serverRoot . '/lib/composer/autoload.php', // OCP/OC classes
] as $file) {
    if (is_file($file)) {
        require_once $file;
    }
}

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/FixturePath.php';
