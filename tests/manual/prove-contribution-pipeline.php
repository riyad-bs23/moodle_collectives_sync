<?php
declare(strict_types=1);

/**
 * Drives the whole Phase 2 contribution pipeline end to end against the live
 * stack, and reports what each stage actually did:
 *
 *   write a page in a real Collective
 *     → PageWrittenListener fires on the core NodeWrittenEvent
 *     → the mount-type gate passes and the collective id is resolved
 *     → ContributionRecorder inserts (or debounces) a row
 *     → OutboxDrain pushes it to Moodle's web service
 *     → Moodle records it and ticks completion
 *
 * It exists because every stage boundary here has already produced a defect that
 * unit tests could not see: an event that never fires, a path regex that never
 * matches, a config key nothing writes, a signature nothing verifies. The only
 * honest check is to make a real write and look at both databases.
 *
 * A student edits pages through a browser; this script writes through the same
 * Files API the browser's save ends up calling, so the SAME NodeWrittenEvent is
 * dispatched. What it does NOT cover is the browser half — the iframe, the
 * cookies, live cursors — which is what docs/plans/phase-2-verification.md
 * records as PENDING-HUMAN.
 *
 * Run:
 *   docker exec -w /var/www/html -u www-data mnc-stable33-1 php \
 *     apps-extra/moodle_collectives_sync/tests/manual/prove-contribution-pipeline.php [uid]
 *
 * Then check Moodle's side:
 *   docker exec mnc-moodle-db mysql -umoodle -pmoodle moodle -e \
 *     "select contributionid,userid,cmid from mdl_nextcloudcollective_contrib;"
 *
 * The page it writes is named with the marker below and DELETED afterwards, so
 * the dev fixture's own pages are never touched. The contribution rows it
 * creates are left in place deliberately — they are the evidence.
 */

require_once '/var/www/html/lib/base.php';

\OC_App::loadApp('collectives');
\OC_App::loadApp('moodle_collectives_sync');

$uid = $argv[1] ?? 'mdl-7';

$userManager = \OC::$server->get(\OCP\IUserManager::class);
$userSession = \OC::$server->get(\OCP\IUserSession::class);
$rootFolder = \OC::$server->get(\OCP\Files\IRootFolder::class);
$db = \OC::$server->get(\OCP\IDBConnection::class);

$user = $userManager->get($uid);
if ($user === null) {
    fwrite(STDERR, "no such user: {$uid}\n");
    exit(1);
}

// The listener asks IUserSession who is writing, and refuses to attribute a
// write with no session user (that is how the bot's own template seeding is kept
// out of the ledger). setupFS alone does NOT set one.
\OC_Util::setupFS($uid);
$userSession->setUser($user);

$userFolder = $rootFolder->getUserFolder($uid);

// --- locate a real Collective folder ---------------------------------------

$collectiveFolder = null;
foreach ($userFolder->getDirectoryListing() as $node) {
    if (!$node instanceof \OCP\Files\Folder || !str_starts_with($node->getName(), '.Collectives')) {
        continue;
    }
    foreach ($node->getDirectoryListing() as $candidate) {
        if ($candidate instanceof \OCP\Files\Folder
            && $candidate->getMountPoint()->getMountType() === 'collective') {
            $collectiveFolder = $candidate;
            break 2;
        }
    }
}

if ($collectiveFolder === null) {
    fwrite(STDERR, "no Collectives mount found for {$uid} — provision an activity first.\n");
    exit(1);
}

printf("collective_folder=%s\n", $collectiveFolder->getPath());
printf("collective_mount_type=%s\n", $collectiveFolder->getMountPoint()->getMountType());

// --- count rows before -----------------------------------------------------

$countRows = static function (\OCP\IDBConnection $db): int {
    $qb = $db->getQueryBuilder();
    $qb->select($qb->func()->count('id', 'c'))->from('moodlecoll_contribution');
    return (int) $qb->executeQuery()->fetchOne();
};

$before = $countRows($db);
printf("rows_before=%d\n", $before);

// --- write a page ----------------------------------------------------------

$pageName = 'zzz-pipeline-probe.md';
$page = null;
try {
    $page = $collectiveFolder->nodeExists($pageName)
        ? $collectiveFolder->get($pageName)
        : $collectiveFolder->newFile($pageName);
    /** @var \OCP\Files\File $page */
    // putContent dispatches NodeWrittenEvent, which is exactly what the listener
    // subscribes to.
    $page->putContent("# probe\n\nwritten at " . time() . "\n");
    printf("wrote_page=%s\n", $page->getPath());
    printf("page_id=%d\n", $page->getId());
} catch (\Throwable $e) {
    fwrite(STDERR, 'write failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$after = $countRows($db);
printf("rows_after=%d\n", $after);
printf("row_inserted=%s\n", $after > $before ? 'YES' : 'NO (debounced or refused)');

// --- what the row says -----------------------------------------------------

$qb = $db->getQueryBuilder();
$qb->select('contribution_id', 'cmid', 'collective_id', 'page_id', 'nc_uid', 'delivery_state', 'attempts', 'last_error')
   ->from('moodlecoll_contribution')
   ->orderBy('id', 'DESC')
   ->setMaxResults(1);
$row = $qb->executeQuery()->fetch();
printf("latest_row=%s\n", json_encode($row));

// --- drain the outbox ------------------------------------------------------

$container = \OC::$server->getRegisteredAppContainer('moodle_collectives_sync');
try {
    /** @var \OCA\MoodleCollectivesSync\Service\ContributionPusher $pusher */
    $pusher = $container->get(\OCA\MoodleCollectivesSync\Service\ContributionPusher::class);
    $summary = $pusher->drain(50, time());
    printf("drain=%s\n", json_encode($summary));
} catch (\Throwable $e) {
    printf("drain_failed=%s\n", $e->getMessage());
}

$qb = $db->getQueryBuilder();
$qb->select('contribution_id', 'delivery_state', 'attempts', 'last_error', 'moodle_userid')
   ->from('moodlecoll_contribution')
   ->orderBy('id', 'DESC')
   ->setMaxResults(3);
printf("rows_after_drain=%s\n", json_encode($qb->executeQuery()->fetchAll()));

// --- clean up the probe page ----------------------------------------------

try {
    $page->delete();
    printf("probe_page_deleted=YES\n");
} catch (\Throwable $e) {
    printf("probe_page_deleted=NO (%s)\n", $e->getMessage());
}
