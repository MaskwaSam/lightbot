<?php
// This file is part of Moodle - http://moodle.org/

namespace mod_lightbot;

use mod_lightbot\external\record_progress;

defined('MOODLE_INTERNAL') || die();

/**
 * End-to-end external progress and durable-task tests.
 */
final class record_progress_test extends \advanced_testcase {

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function test_progressive_successes_keep_recovery_task_cardinality_at_zero(): void {
        global $DB;

        $this->resetAfterTest();
        // The production external deliberately refuses to run inside an
        // enclosing transaction because its recovery-task ordering relies on
        // the progress transaction being the outermost commit boundary.
        // Moodle normally wraps advanced_testcase in a rollback transaction,
        // so use its supported slow-reset mode for this end-to-end call.
        $this->preventResetByRollback();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $lightbot = $this->getDataGenerator()->create_module('lightbot', [
            'course' => $course->id,
            'name' => 'Recovery task cardinality test',
        ]);
        $cm = get_coursemodule_from_instance(
            'lightbot',
            $lightbot->id,
            $course->id,
            false,
            MUST_EXIST
        );
        $this->setUser($student);

        // Commands after the light is solved are unreachable but still count
        // as authored instructions. Removing one each time yields many valid,
        // progressively better submissions for the same level.
        for ($trailing = 20; $trailing >= 0; $trailing--) {
            $program = [
                ['type' => 'walk'],
                ['type' => 'walk'],
                ['type' => 'light'],
            ];
            for ($index = 0; $index < $trailing; $index++) {
                $program[] = ['type' => 'walk'];
            }
            $result = record_progress::execute(
                $cm->id,
                0,
                LIGHTBOT_MEDAL_GOLD,
                3,
                json_encode(['version' => 1, 'program' => $program], JSON_UNESCAPED_SLASHES)
            );
            $this->assertTrue($result['updated']);
            $this->assertSame(0, $DB->count_records('task_adhoc', [
                'classname' => '\\mod_lightbot\\task\\reconcile_activity',
            ]));
        }

        $progress = $DB->get_record('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $student->id,
            'level' => 0,
        ], '*', MUST_EXIST);
        $this->assertSame(3, (int)$progress->instructions);
        $this->assertSame(LIGHTBOT_MEDAL_GOLD, (int)$progress->medal);
        $itemid = $DB->get_field('grade_items', 'id', [
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
            'itemnumber' => 0,
        ], MUST_EXIST);
        $grade = $DB->get_record('grade_grades', [
            'itemid' => $itemid,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(6.25, (float)$grade->rawgrade, 0.00001);
    }
}
