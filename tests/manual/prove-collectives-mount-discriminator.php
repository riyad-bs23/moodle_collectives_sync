<?php
declare(strict_types=1);

/**
 * Proves the two facts PageWrittenListener's security gate rests on, against a
 * real Nextcloud + Collectives install:
 *
 *   1. A page inside a real Collective is on a mount whose
 *      IMountPoint::getMountType() is 'collective'.
 *   2. A folder a user creates BY HAND at the same path shape — e.g.
 *      `mkdir ~/.Collectives/"CS101 — Course Wiki"` — is NOT. It lands on the
 *      user's home mount, whose getMountType() is ''.
 *
 * Fact 2 is the one that matters. Task 7's review found (I3) that nothing checked
 * the written node was on a Collectives mount, so a path-only check let any
 * enrolled student forge a contribution carrying a real activity's cmid and tick
 * their own completion without ever opening the wiki. A path string is
 * user-controlled; a mount type is not.
 *
 * getMountType() is PUBLIC API (OCP\Files\Mount\IMountPoint::getMountType(),
 * declared at lib/public/Files/Mount/IMountPoint.php:113), so the gate itself
 * adds no private-API dependency. Collectives' CollectiveMountPoint overrides it
 * to return 'collective'; core's MountPoint — every home mount — returns ''.
 *
 * It also reports whether the mount point exposes getFolderId(), which returns
 * the collective's numeric id directly. That IS private
 * (OCA\Collectives\Mount\CollectiveMountPoint), so the listener treats it as an
 * optional shortcut guarded by method_exists() and falls back to the name lookup
 * — see private-api-dependencies.md.
 *
 * Not wired into tests/phpunit.xml: that suite deliberately never boots the
 * server (tests/bootstrap.php pulls in autoloaders only), because a real DB
 * connection and session per unit test is exactly what Tasks 1-7's isolation
 * avoids. Run it inside the container instead:
 *
 *   docker exec -w /var/www/html mnc-stable33-1 php \
 *     apps-extra/moodle_collectives_sync/tests/manual/prove-collectives-mount-discriminator.php <uid>
 *
 * Expected: `real_collective_mount_type=collective`,
 * `handmade_mount_type=` (empty), `discriminates=YES`.
 */

require_once '/var/www/html/lib/base.php';

\OC_App::loadApp('collectives');
\OC_App::loadApp('moodle_collectives_sync');

$uid = $argv[1] ?? 'mdl-7';

$rootFolder = \OC::$server->get(\OCP\Files\IRootFolder::class);
$userManager = \OC::$server->get(\OCP\IUserManager::class);

$user = $userManager->get($uid);
if ($user === null) {
    fwrite(STDERR, "no such user: {$uid}\n");
    exit(1);
}

// Mounts are per-user and are built lazily from the session user, so the probe
// has to set one up rather than just asking the root folder.
\OC_Util::setupFS($uid);
$userFolder = $rootFolder->getUserFolder($uid);

// ---------------------------------------------------------------------------
// 1. A real Collectives page
// ---------------------------------------------------------------------------

$realMountType = null;
$realPath = null;
$folderIdMethod = 'absent';
$folderIdValue = null;
$mountClass = null;

foreach ($userFolder->getDirectoryListing() as $node) {
    // The Collectives mount root is hidden and named by the user's folder
    // setting (default ".Collectives").
    if (!str_starts_with($node->getName(), '.Collectives')) {
        continue;
    }
    /** @var \OCP\Files\Folder $node */
    foreach ($node->getDirectoryListing() as $collectiveFolder) {
        foreach ($collectiveFolder->getDirectoryListing() as $page) {
            if (!str_ends_with(strtolower($page->getName()), '.md')) {
                continue;
            }
            $mount = $page->getMountPoint();
            $realMountType = $mount->getMountType();
            $realPath = $page->getPath();
            $mountClass = get_class($mount);
            if (method_exists($mount, 'getFolderId')) {
                $folderIdMethod = 'present';
                try {
                    $folderIdValue = $mount->getFolderId();
                } catch (\Throwable $e) {
                    $folderIdValue = 'threw: ' . $e->getMessage();
                }
            }
            break 3;
        }
    }
}

// ---------------------------------------------------------------------------
// 2. The forgery: the same path shape, made by hand on the home mount
// ---------------------------------------------------------------------------

$forgedName = '.Collectives-probe-forgery';
$handmadeMountType = null;
$handmadePath = null;

try {
    $probeDir = $userFolder->nodeExists($forgedName)
        ? $userFolder->get($forgedName)
        : $userFolder->newFolder($forgedName);
    /** @var \OCP\Files\Folder $probeDir */
    $probeFile = $probeDir->nodeExists('Readme.md')
        ? $probeDir->get('Readme.md')
        : $probeDir->newFile('Readme.md', "forged\n");

    $handmadeMountType = $probeFile->getMountPoint()->getMountType();
    $handmadePath = $probeFile->getPath();

    // Leave nothing behind: a stray folder in a fixture account is exactly the
    // kind of litter an earlier task had to clean up by hand.
    $probeDir->delete();
} catch (\Throwable $e) {
    fwrite(STDERR, 'forgery probe failed: ' . $e->getMessage() . "\n");
}

// ---------------------------------------------------------------------------

printf("uid=%s\n", $uid);
printf("real_collective_page=%s\n", $realPath ?? '<none found — provision a collective and edit a page first>');
printf("real_collective_mount_class=%s\n", $mountClass ?? '-');
printf("real_collective_mount_type=%s\n", $realMountType ?? '-');
printf("mount_getFolderId=%s\n", $folderIdMethod);
printf("mount_getFolderId_value=%s\n", var_export($folderIdValue, true));
printf("handmade_path=%s\n", $handmadePath ?? '-');
printf("handmade_mount_type=%s\n", $handmadeMountType ?? '-');

$discriminates = $realMountType === 'collective' && $handmadeMountType !== 'collective';
printf("discriminates=%s\n", $discriminates ? 'YES' : 'NO');

exit($discriminates ? 0 : 1);
