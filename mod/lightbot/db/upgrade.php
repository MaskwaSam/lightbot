<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_lightbot_upgrade($oldversion) {
    global $CFG, $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026050701) {
        $table = new xmldb_table('lightbot_progress');
        $field = new xmldb_field('programjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'instructions');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026050701, 'lightbot');
    }

    if ($oldversion < 2026052700) {
        upgrade_mod_savepoint(true, 2026052700, 'lightbot');
    }

    if ($oldversion < 2026071500) {
        // Current regrade code filters by the reset generation. Add the fence
        // columns before invoking the legacy-row migrator so upgrades from
        // any pre-fence release cannot reference a missing field.
        $activitytable = new xmldb_table('lightbot');
        $resetgeneration = new xmldb_field(
            'resetgeneration',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'grademax'
        );
        if (!$dbman->field_exists($activitytable, $resetgeneration)) {
            $dbman->add_field($activitytable, $resetgeneration);
        }

        $progresstable = new xmldb_table('lightbot_progress');
        $generation = new xmldb_field(
            'generation',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'userid'
        );
        if (!$dbman->field_exists($progresstable, $generation)) {
            $dbman->add_field($progresstable, $generation);
        }
        $generationindex = new xmldb_index(
            'ix_lightbot_generation_user',
            XMLDB_INDEX_NOTUNIQUE,
            ['lightbotid', 'generation', 'userid']
        );
        if (!$dbman->index_exists($progresstable, $generationindex)) {
            $dbman->add_index($progresstable, $generationindex);
        }

        require_once($CFG->dirroot . '/mod/lightbot/lib.php');
        // Upgrade runs may still have a component class map from the previous
        // plugin version, so load newly introduced migration classes directly.
        require_once($CFG->dirroot . '/mod/lightbot/classes/local/level_catalog.php');
        require_once($CFG->dirroot . '/mod/lightbot/classes/local/program_verifier.php');
        require_once($CFG->dirroot . '/mod/lightbot/classes/local/upgrade_migrator.php');
        upgrade_set_timeout(600);

        // Revalidate legacy progress under the same rules as new submissions.
        // Rows that cannot prove a completed level must not continue to affect
        // grades. Valid rows are canonicalized and corrected from server data.
        // The migrator uses keyset batches to bound memory, remains safe when
        // deleting rows, and can be rerun after an interrupted upgrade.
        \mod_lightbot\local\upgrade_migrator::run();

        upgrade_mod_savepoint(true, 2026071500, 'lightbot');
    }

    if ($oldversion < 2026071501) {
        $activitytable = new xmldb_table('lightbot');
        $resetgeneration = new xmldb_field(
            'resetgeneration',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'grademax'
        );
        if (!$dbman->field_exists($activitytable, $resetgeneration)) {
            $dbman->add_field($activitytable, $resetgeneration);
        }

        $progresstable = new xmldb_table('lightbot_progress');
        $generation = new xmldb_field(
            'generation',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'userid'
        );
        if (!$dbman->field_exists($progresstable, $generation)) {
            $dbman->add_field($progresstable, $generation);
        }

        $generationindex = new xmldb_index(
            'ix_lightbot_generation_user',
            XMLDB_INDEX_NOTUNIQUE,
            ['lightbotid', 'generation', 'userid']
        );
        if (!$dbman->index_exists($progresstable, $generationindex)) {
            $dbman->add_index($progresstable, $generationindex);
        }

        upgrade_mod_savepoint(true, 2026071501, 'lightbot');
    }

    return true;
}
