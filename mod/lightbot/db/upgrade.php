<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_lightbot_upgrade($oldversion) {
    global $DB;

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

    return true;
}
