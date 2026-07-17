<?php
// This file is part of Moodle - http://moodle.org/

namespace mod_lightbot;

use backup;
use backup_controller;
use backup_setting;
use restore_controller;
use restore_dbops;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/mod/lightbot/backup/moodle2/restore_lightbot_stepslib.php');

/**
 * Restore step with deterministic mappings and captured warnings.
 */
final class testable_restore_lightbot_activity_structure_step
        extends \restore_lightbot_activity_structure_step {

    /** @var int Restored parent activity id. */
    private int $parentid;

    /** @var array<int, int> Source-to-current user mappings. */
    private array $usermappings;

    /** @var array<int, array{message:string,level:int}> Captured restore logs. */
    public array $logs = [];

    public function __construct(int $parentid, array $usermappings) {
        parent::__construct('lightbot_restore_policy_test', 'lightbot.xml');
        $this->parentid = $parentid;
        $this->usermappings = $usermappings;
    }

    public function get_new_parentid($itemname) {
        return $itemname === 'lightbot' ? $this->parentid : null;
    }

    public function get_mappingid($itemname, $oldid, $ifnotfound = false) {
        if ($itemname !== 'user') {
            return $ifnotfound;
        }
        return $this->usermappings[(int)$oldid] ?? $ifnotfound;
    }

    public function process_progress(array $data): void {
        $this->process_lightbot_progress($data);
    }

    public function emit_warnings(stdClass $lightbot): void {
        $this->log_skipped_progress_warnings($lightbot);
    }

    public function log($message, $level, $a = null, $depth = null, $display = false) {
        $this->logs[] = ['message' => (string)$message, 'level' => (int)$level];
    }
}

/**
 * Backup and restore policy tests.
 */
final class restore_test extends \advanced_testcase {

    public function test_mixed_legacy_and_invalid_rows_warn_while_valid_progress_restores(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->getDataGenerator()->create_module('lightbot', [
            'course' => $this->getDataGenerator()->create_course()->id,
            'name' => 'Restore policy activity',
        ]);
        $step = new testable_restore_lightbot_activity_structure_step(
            (int)$lightbot->id,
            [101 => (int)$user->id]
        );

        $base = [
            'userid' => 101,
            'generation' => 0,
            'medal' => LIGHTBOT_MEDAL_GOLD,
            'instructions' => 3,
            'timecompleted' => time(),
        ];
        $step->process_progress($base + ['level' => 0]);
        $step->process_progress($base + ['level' => 1, 'programjson' => '{invalid']);
        $canonical = json_encode([
            'version' => 1,
            'program' => [
                ['type' => 'walk'],
                ['type' => 'walk'],
                ['type' => 'light'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $step->process_progress($base + ['level' => 0, 'programjson' => $canonical]);
        $step->emit_warnings($lightbot);

        $this->assertSame(1, $DB->count_records('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $user->id,
        ]));
        $restored = $DB->get_record('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $user->id,
        ], '*', MUST_EXIST);
        $this->assertSame($canonical, $restored->programjson);
        $this->assertCount(2, $step->logs);
        $this->assertSame(backup::LOG_WARNING, $step->logs[0]['level']);
        $this->assertStringContainsString('skipped 1 legacy progress row', $step->logs[0]['message']);
        $this->assertStringContainsString('skipped 1 archived progress row', $step->logs[1]['message']);
        $this->assertStringContainsString('Restore policy activity', $step->logs[0]['message']);
    }

    public function test_native_restore_rebuilds_grade_and_discards_archived_locks(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $lightbot = $this->getDataGenerator()->create_module('lightbot', [
            'course' => $course->id,
            'name' => 'Native restore activity',
        ]);
        $canonical = json_encode([
            'version' => 1,
            'program' => [
                ['type' => 'walk'],
                ['type' => 'walk'],
                ['type' => 'light'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        $DB->insert_record('lightbot_progress', (object)[
            'lightbotid' => $lightbot->id,
            'userid' => $student->id,
            'generation' => 0,
            'level' => 0,
            'medal' => LIGHTBOT_MEDAL_GOLD,
            'instructions' => 3,
            'programjson' => $canonical,
            'timecompleted' => time(),
        ]);
        lightbot_update_grades($lightbot, $student->id);
        $item = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
        ], '*', MUST_EXIST);
        $grade = $DB->get_record('grade_grades', [
            'itemid' => $item->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $future = time() + DAYSECS;
        $DB->set_field('grade_items', 'locked', time(), ['id' => $item->id]);
        $DB->set_field('grade_items', 'locktime', $future, ['id' => $item->id]);
        $DB->set_field('grade_grades', 'rawgrade', 100, ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'finalgrade', 100, ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'overridden', time(), ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'locked', time(), ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'locktime', $future, ['id' => $grade->id]);

        $restoredcourseid = $this->backup_and_restore_course($course);
        $restoredlightbot = $DB->get_record(
            'lightbot',
            ['course' => $restoredcourseid],
            '*',
            MUST_EXIST
        );
        $restoredprogress = $DB->get_record('lightbot_progress', [
            'lightbotid' => $restoredlightbot->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertSame($canonical, $restoredprogress->programjson);
        $restoreditem = $DB->get_record('grade_items', [
            'courseid' => $restoredcourseid,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $restoredlightbot->id,
        ], '*', MUST_EXIST);
        $restoredgrade = $DB->get_record('grade_grades', [
            'itemid' => $restoreditem->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(6.25, (float)$restoredgrade->rawgrade, 0.00001);
        $this->assertEqualsWithDelta(6.25, (float)$restoredgrade->finalgrade, 0.00001);
        $this->assertEmpty($restoreditem->locked);
        $this->assertEmpty($restoreditem->locktime);
        $this->assertEmpty($restoredgrade->locked);
        $this->assertEmpty($restoredgrade->locktime);
        $this->assertEmpty($restoredgrade->overridden);
    }

    public function test_legacy_mbz_warns_and_rebuilds_grade_from_only_verified_rows(): void {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $lightbot = $this->getDataGenerator()->create_module('lightbot', [
            'course' => $course->id,
            'name' => 'Legacy MBZ policy activity',
        ]);
        $programs = [
            0 => json_encode([
                'version' => 1,
                'program' => [
                    ['type' => 'walk'],
                    ['type' => 'walk'],
                    ['type' => 'light'],
                ],
            ], JSON_UNESCAPED_SLASHES),
            1 => json_encode([
                'version' => 1,
                'program' => [[
                    'type' => 'repeat',
                    'count' => 3,
                    'body' => [
                        [
                            'type' => 'repeat',
                            'count' => 4,
                            'body' => [['type' => 'walk']],
                        ],
                        ['type' => 'light'],
                        ['type' => 'turnLeft'],
                    ],
                ]],
            ], JSON_UNESCAPED_SLASHES),
        ];
        foreach ($programs as $level => $programjson) {
            $verified = \mod_lightbot\local\program_verifier::verify($level, $programjson);
            $DB->insert_record('lightbot_progress', (object)[
                'lightbotid' => $lightbot->id,
                'userid' => $student->id,
                'generation' => 0,
                'level' => $level,
                'medal' => $verified['medal'],
                'instructions' => $verified['instructions'],
                'programjson' => $verified['programjson'],
                'timecompleted' => time(),
            ]);
        }
        lightbot_update_grades($lightbot, $student->id);
        $sourceitem = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
        ], '*', MUST_EXIST);
        $sourcegrade = $DB->get_record('grade_grades', [
            'itemid' => $sourceitem->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(12.5, (float)$sourcegrade->finalgrade, 0.00001);

        // Create a real Moodle backup, then remove programjson from level zero
        // in its extracted MBZ payload to represent the pre-proof format.
        $CFG->backup_file_logger_level = backup::LOG_DEBUG;
        $CFG->backup_database_logger_level = backup::LOG_DEBUG;
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid = $bc->get_backupid();
        $backupbasepath = $bc->get_plan()->get_basepath();
        $bc->execute_plan();
        $results = $bc->get_results();
        if (!file_exists($backupbasepath . '/moodle_backup.xml')) {
            $results['backup_destination']->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'),
                $backupbasepath
            );
        }
        $bc->destroy();

        $activityxmlfiles = glob($backupbasepath . '/activities/lightbot_*/lightbot.xml');
        $this->assertCount(1, $activityxmlfiles);
        $document = new \DOMDocument();
        $this->assertTrue($document->load($activityxmlfiles[0]));
        $xpath = new \DOMXPath($document);
        $modified = 0;
        foreach ($xpath->query('//progress') as $progressnode) {
            $levelnode = $xpath->query('./level', $progressnode)->item(0);
            if (!$levelnode || (int)$levelnode->textContent !== 0) {
                continue;
            }
            $programnode = $xpath->query('./programjson', $progressnode)->item(0);
            $this->assertNotNull($programnode);
            $progressnode->removeChild($programnode);
            $modified++;
        }
        $this->assertSame(1, $modified);
        $this->assertNotFalse($document->save($activityxmlfiles[0]));

        $newcourseid = restore_dbops::create_new_course(
            $course->fullname,
            $course->shortname . '_legacy_restored',
            $course->category
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value(true);
        $restoreid = $rc->get_restoreid();
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        // The standard restore log is the administrator-visible audit trail.
        // Read it before destroy() closes/removes controller resources.
        $restorelog = make_backup_temp_directory('') . '/' . $restoreid . '.log';
        $this->assertFileExists($restorelog);
        $warningtext = file_get_contents($restorelog);
        $this->assertNotFalse($warningtext);
        $rc->destroy();

        $restoredlightbot = $DB->get_record('lightbot', ['course' => $newcourseid], '*', MUST_EXIST);
        $restoredrows = $DB->get_records('lightbot_progress', [
            'lightbotid' => $restoredlightbot->id,
            'userid' => $student->id,
        ]);
        $this->assertCount(1, $restoredrows);
        $restoredprogress = reset($restoredrows);
        $this->assertSame(1, (int)$restoredprogress->level);
        $this->assertSame($programs[1], $restoredprogress->programjson);

        $restoreditem = $DB->get_record('grade_items', [
            'courseid' => $newcourseid,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $restoredlightbot->id,
        ], '*', MUST_EXIST);
        $restoredgrade = $DB->get_record('grade_grades', [
            'itemid' => $restoreditem->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(6.25, (float)$restoredgrade->rawgrade, 0.00001);
        $this->assertEqualsWithDelta(6.25, (float)$restoredgrade->finalgrade, 0.00001);

        $this->assertStringContainsString('Legacy MBZ policy activity', $warningtext);
        $this->assertStringContainsString('skipped 1 legacy progress row', $warningtext);
        $this->assertStringContainsString('complete the levels again', $warningtext);
        $this->assertStringNotContainsString($programs[0], $warningtext);
        $this->assertStringNotContainsString($programs[1], $warningtext);
    }

    private function backup_and_restore_course(stdClass $course): int {
        global $CFG, $USER;

        $CFG->backup_file_logger_level = backup::LOG_NONE;
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = restore_dbops::create_new_course(
            $course->fullname,
            $course->shortname . '_restored',
            $course->category
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $newcourseid;
    }
}
