<?php
declare(strict_types=1);

/**
 * Proves CollectiveMapMapper::findCollectiveIdByName()'s SQL against the REAL
 * database, which the unit suite cannot do (tests/bootstrap.php never boots the
 * server, so no QBMapper query can execute).
 *
 * Task 7's review disclosed this gap and named the regression it hides: adding
 * `setMaxResults(1)` to that query would turn "ambiguous → null" into "pick
 * whichever row came back first", i.e. a student's edit in one course ticking
 * completion on a different course's activity, with nothing failing anywhere.
 * CollectiveMapMapperNameLookupTest pins the decision rule; this pins the query.
 *
 * Four assertions, each against rows this script inserts and then removes:
 *   1. one active row with a unique name  → its collective_id
 *   2. no row with that name              → null
 *   3. TWO active rows sharing a name     → null (not the first one)
 *   4. one active + one archived, same name → the ACTIVE one's id
 *
 * Assertion 4 is why the query filters on state: archived rows are kept, not
 * deleted, so without that filter a re-provisioned Collective would be
 * permanently ambiguous with its own predecessor.
 *
 * Run:
 *   docker exec -w /var/www/html -u www-data mnc-stable33-1 php \
 *     apps-extra/moodle_collectives_sync/tests/manual/prove-collective-name-lookup.php
 *
 * Expected: four PASS lines and `all_passed=YES`. The probe uses names prefixed
 * with the marker below and deletes every row it created, including on failure,
 * so it never disturbs the dev fixture (cmid 13 / collective 8).
 */

require_once '/var/www/html/lib/base.php';

\OC_App::loadApp('moodle_collectives_sync');

$container = \OC::$server->getRegisteredAppContainer('moodle_collectives_sync');
/** @var \OCA\MoodleCollectivesSync\Db\CollectiveMapMapper $mapper */
$mapper = $container->get(\OCA\MoodleCollectivesSync\Db\CollectiveMapMapper::class);
$db = \OC::$server->get(\OCP\IDBConnection::class);

const MARKER = 'zzz-name-lookup-probe';
// Well clear of any real cmid in the dev fixture.
const CMID_BASE = 990001;

$created = [];

function insertRow(
    \OCA\MoodleCollectivesSync\Db\CollectiveMapMapper $mapper,
    array &$created,
    int $cmid,
    int $collectiveId,
    string $name,
    string $state,
): void {
    $row = $mapper->insertMapping(
        'http://probe.invalid',
        $cmid,
        1,
        $collectiveId,
        'circle-' . $cmid,
        'slug-' . $cmid,
        $name,
        'blank'
    );
    if ($state !== 'active') {
        $mapper->setState($row, $state);
    }
    $created[] = $row->getId();
}

function cleanup(\OCP\IDBConnection $db, array $created): void {
    if ($created === []) {
        return;
    }
    $qb = $db->getQueryBuilder();
    $qb->delete('moodlecoll_collective_map')
       ->where($qb->expr()->in('id', $qb->createNamedParameter(
           $created,
           \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY
       )));
    $qb->executeStatement();
}

$results = [];
$check = function (string $label, $expected, $actual) use (&$results): void {
    $pass = $expected === $actual;
    $results[] = $pass;
    printf(
        "%s %s (expected %s, got %s)\n",
        $pass ? 'PASS' : 'FAIL',
        $label,
        var_export($expected, true),
        var_export($actual, true)
    );
};

try {
    // 1. exactly one active row
    $unique = MARKER . '-unique';
    insertRow($mapper, $created, CMID_BASE, 900001, $unique, 'active');
    $check('one active match returns its collective_id', 900001, $mapper->findCollectiveIdByName($unique));

    // 2. no row at all
    $check(
        'no match returns null',
        null,
        $mapper->findCollectiveIdByName(MARKER . '-absent')
    );

    // 3. two ACTIVE rows sharing a name — the setMaxResults(1) regression
    $dup = MARKER . '-duplicate';
    insertRow($mapper, $created, CMID_BASE + 1, 900002, $dup, 'active');
    insertRow($mapper, $created, CMID_BASE + 2, 900003, $dup, 'active');
    $check(
        'ambiguous match returns null rather than the first row',
        null,
        $mapper->findCollectiveIdByName($dup)
    );

    // 4. one active, one archived, same name
    $mixed = MARKER . '-mixed';
    insertRow($mapper, $created, CMID_BASE + 3, 900004, $mixed, 'archived');
    insertRow($mapper, $created, CMID_BASE + 4, 900005, $mixed, 'active');
    $check(
        'an archived namesake does not make the active row ambiguous',
        900005,
        $mapper->findCollectiveIdByName($mixed)
    );
} finally {
    cleanup($db, $created);
    printf("cleaned_up_rows=%d\n", count($created));
}

$allPassed = $results !== [] && !in_array(false, $results, true);
printf("all_passed=%s\n", $allPassed ? 'YES' : 'NO');
exit($allPassed ? 0 : 1);
