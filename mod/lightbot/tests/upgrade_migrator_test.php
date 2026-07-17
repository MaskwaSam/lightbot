<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_lightbot;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lightbot/lib.php');

use mod_lightbot\local\upgrade_migrator;

/**
 * Regression tests for the destructive 0.2.0 data migration.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upgrade_migrator_test extends \advanced_testcase {

    public function test_migration_canonicalizes_deletes_repairs_and_regrades(): void {
        global $DB;

        $this->resetAfterTest();
        $validuser = $this->getDataGenerator()->create_user();
        $invaliduser = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $lightbot = $this->getDataGenerator()->create_module('lightbot', (object)[
            'course' => $course->id,
            'name' => 'Upgrade migration test',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'gradingmetric' => 'completion',
            'grademax' => 100,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        lightbot_grade_item_update($lightbot, [
            $validuser->id => (object)[
                'userid' => $validuser->id,
                'rawgrade' => 100,
            ],
            $invaliduser->id => (object)[
                'userid' => $invaliduser->id,
                'rawgrade' => 50,
            ],
        ]);

        $canonical = json_encode([
            'version' => 1,
            'program' => [
                ['type' => 'walk'],
                ['type' => 'walk'],
                ['type' => 'light'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $validid = $DB->insert_record('lightbot_progress', (object)[
            'lightbotid' => $lightbot->id,
            'userid' => $validuser->id,
            'level' => 0,
            'medal' => LIGHTBOT_MEDAL_NONE,
            'instructions' => 999,
            'programjson' => $canonical,
            'timecompleted' => $now,
        ]);
        $DB->insert_record('lightbot_progress', (object)[
            'lightbotid' => $lightbot->id,
            'userid' => $invaliduser->id,
            'level' => 1,
            'medal' => LIGHTBOT_MEDAL_GOLD,
            'instructions' => 1,
            'programjson' => '',
            'timecompleted' => $now,
        ]);
        $DB->set_field('lightbot', 'grademax', 0, ['id' => $lightbot->id]);

        $itemid = $DB->get_field('grade_items', 'id', [
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
            'itemnumber' => 0,
        ], MUST_EXIST);
        $locktime = time();
        $DB->set_field('grade_items', 'locked', $locktime, ['id' => $itemid]);
        foreach ([$validuser->id, $invaliduser->id] as $userid) {
            $DB->set_field('grade_grades', 'locked', $locktime, [
                'itemid' => $itemid,
                'userid' => $userid,
            ]);
            $DB->set_field('grade_grades', 'overridden', $locktime, [
                'itemid' => $itemid,
                'userid' => $userid,
            ]);
        }

        upgrade_migrator::run();
        // The destructive repair must be safe to resume or repeat.
        upgrade_migrator::run();

        $valid = $DB->get_record('lightbot_progress', ['id' => $validid], '*', MUST_EXIST);
        $this->assertSame(LIGHTBOT_MEDAL_GOLD, (int)$valid->medal);
        $this->assertSame(3, (int)$valid->instructions);
        $this->assertSame($canonical, $valid->programjson);
        $this->assertFalse($DB->record_exists('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $invaliduser->id,
        ]));
        $this->assertSame(100, (int)$DB->get_field(
            'lightbot',
            'grademax',
            ['id' => $lightbot->id],
            MUST_EXIST
        ));

        $item = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
            'itemnumber' => 0,
        ], '*', MUST_EXIST);
        $validgrade = $DB->get_record('grade_grades', [
            'itemid' => $item->id,
            'userid' => $validuser->id,
        ], '*', MUST_EXIST);
        $invalidgrade = $DB->get_record('grade_grades', [
            'itemid' => $item->id,
            'userid' => $invaliduser->id,
        ]);
        $this->assertEqualsWithDelta(6.25, (float)$validgrade->rawgrade, 0.00001);
        $this->assertEqualsWithDelta(6.25, (float)$validgrade->finalgrade, 0.00001);
        $this->assertSame($locktime, (int)$validgrade->locked);
        $this->assertEmpty($validgrade->overridden);
        $this->assertSame($locktime, (int)$item->locked);
        $this->assertFalse($invalidgrade);
    }
}
