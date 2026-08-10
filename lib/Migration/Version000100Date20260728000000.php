<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20260728000000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('moodlecoll_user_map')) {
            $t = $schema->createTable('moodlecoll_user_map');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('moodle_site', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('moodle_userid', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('nc_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('created_by_us', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
            $t->addColumn('email_at_link', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('last_seen_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['moodle_site', 'moodle_userid'], 'mcs_map_site_user');
            $t->addUniqueIndex(['moodle_site', 'nc_uid'], 'mcs_map_site_uid');
            $t->addIndex(['nc_uid'], 'mcs_map_uid');
        }

        if (!$schema->hasTable('moodlecoll_collective_map')) {
            $t = $schema->createTable('moodlecoll_collective_map');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('moodle_site', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('cmid', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('course_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('collective_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('circle_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('slug', Types::STRING, ['notnull' => true, 'length' => 255]);
            // Required: WebDAV addresses page content as .Collectives/{name}/{title}.md
            // and Phase 2's write listener resolves the collective from that segment.
            // Store the SANITISED name returned by the create response.
            $t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
            $t->addColumn('template', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'active']);
            $t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['moodle_site', 'cmid'], 'mcs_coll_site_cmid');
            $t->addUniqueIndex(['collective_id'], 'mcs_coll_id');
        }

        if (!$schema->hasTable('moodlecoll_event_dedupe')) {
            $t = $schema->createTable('moodlecoll_event_dedupe');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
            $t->addColumn('value', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('expires_at', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['kind', 'value'], 'mcs_dedupe_kind_value');
            $t->addIndex(['expires_at'], 'mcs_dedupe_expires');
        }

        // Phase 2 uses this; created now so there is one migration, not two.
        if (!$schema->hasTable('moodlecoll_contribution')) {
            $t = $schema->createTable('moodlecoll_contribution');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('contribution_id', Types::STRING, ['notnull' => true, 'length' => 36]);
            $t->addColumn('moodle_site', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('cmid', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('collective_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('page_id', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('nc_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('moodle_userid', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('occurred_at', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('delivery_state', Types::STRING, ['notnull' => true, 'length' => 12, 'default' => 'pending']);
            $t->addColumn('attempts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('last_error', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('next_attempt_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['contribution_id'], 'mcs_contrib_uuid');
            $t->addIndex(['delivery_state', 'next_attempt_at'], 'mcs_contrib_queue');
            $t->addIndex(['collective_id', 'nc_uid', 'occurred_at'], 'mcs_contrib_report');
        }

        return $schema;
    }
}
