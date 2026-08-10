<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Indexes for Phase 2's page-keyed debounce and the outbox drain.
 *
 * Version000100 shipped an index on (collective_id, nc_uid, occurred_at), built
 * for a debounce keyed on the collective. Task 7's review established that the
 * key is (page_id, nc_uid) — the plan contradicted itself and the Global
 * Constraints win. ContributionMapper::findRecentForPage() now filters on
 * page_id first, so without this index every debounce lookup is a table scan on
 * a table that grows once per student per page per window.
 *
 * The old index is KEPT, not replaced: findRecentForPage()'s null-page_id
 * fallback still uses the collective key, and the contributor report (Task 9)
 * reads by collective. Two indexes on a low-write table is cheaper than the one
 * scan either query would otherwise do.
 */
class Version000101Date20260803000000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('moodlecoll_contribution')) {
            // Version000100 owns creating it. If it is absent, that migration has
            // not run and adding an index here would fail on a missing table —
            // let the earlier step do its job first.
            return null;
        }

        $table = $schema->getTable('moodlecoll_contribution');

        // Index names are global to the database on some backends and capped at
        // 30 characters by Nextcloud's own schema checks, hence the mcs_ prefix
        // and the abbreviation.
        if (!$table->hasIndex('mcs_contrib_debounce')) {
            $table->addIndex(['page_id', 'nc_uid', 'occurred_at'], 'mcs_contrib_debounce');
        }

        return $schema;
    }
}
