<?php
declare(strict_types=1);

/**
 * Proves that Nextcloud's per-request app container hands out the SAME
 * RawBody instance to every consumer — HmacAuthMiddleware and
 * WebhookController both resolve it from this one container per request, and
 * RawBody's entire caching contract (Service/RawBody.php) depends on that
 * being true. If two instances existed, the middleware's read of
 * php://input would never reach the controller, which would then see an
 * empty body and answer "malformed envelope" to every authentic request.
 *
 * This is NOT wired into tests/phpunit.xml (which only picks up tests/unit).
 * tests/bootstrap.php deliberately never requires lib/base.php — it only
 * pulls in the server's autoloaders so mocks of OCP types resolve — so
 * \OC::$server does not exist there:
 *
 *   $ php tests/manual/prove-rawbody-container-identity.php   (run OUTSIDE a booted server)
 *   FAILED: Error: Class "OC" not found
 *
 * Booting the full server inside bootstrap.php just for this one assertion
 * would start pulling in a real DB connection / session for every unit test,
 * which is exactly what Task 1-7's isolation was built to avoid. So this is
 * run manually inside the Nextcloud container instead, where the app is
 * actually installed and the container is real:
 *
 *   docker exec -w /var/www/html mnc-stable33-1 php \
 *     apps-extra/moodle_collectives_sync/tests/manual/prove-rawbody-container-identity.php
 *
 * Expected output: `same_instance=YES`. Recorded verbatim in
 * .superpowers/sdd/phase-1-provisioning/task-8-report.md.
 */
require_once '/var/www/html/lib/base.php';

\OC_App::loadApp('moodle_collectives_sync');

$container = \OC::$server->getRegisteredAppContainer('moodle_collectives_sync');

$a = $container->get(\OCA\MoodleCollectivesSync\Service\RawBody::class);
$b = $container->get(\OCA\MoodleCollectivesSync\Service\RawBody::class);

echo 'class(a)=' . get_class($a) . "\n";
echo 'class(b)=' . get_class($b) . "\n";
echo 'spl_object_id(a)=' . spl_object_id($a) . "\n";
echo 'spl_object_id(b)=' . spl_object_id($b) . "\n";
echo 'same_instance=' . ($a === $b ? 'YES' : 'NO') . "\n";
