<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_lightbot;

use context_course;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lightbot/lib.php');

/**
 * Unit tests for Lightbot grading calculations.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lib_test extends \advanced_testcase {

    public function test_no_progress_returns_zero(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('hybrid');

        $this->assertEqualsWithDelta(0.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_sidebar_view_preference_persists_through_core_webservice(): void {
        global $CFG;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        require_once($CFG->dirroot . '/user/externallib.php');

        \core_user_external::update_user_preferences(0, null, [[
            'type' => 'mod_lightbot_view',
            'value' => 'mastery',
        ]]);

        $this->assertSame(
            'mastery',
            get_user_preferences('mod_lightbot_view', null, $user->id)
        );
    }

    public function test_sidebar_view_preference_normalizes_unsupported_value(): void {
        global $CFG;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        require_once($CFG->dirroot . '/user/externallib.php');

        \core_user_external::update_user_preferences(0, null, [[
            'type' => 'mod_lightbot_view',
            'value' => 'unsupported',
        ]]);

        $this->assertSame(
            'completion',
            get_user_preferences('mod_lightbot_view', null, $user->id)
        );
    }

    public function test_score_ignores_progress_from_an_older_reset_generation(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        $this->add_progress($lightbot, $user->id, 1, 0, 0);
        $DB->set_field('lightbot', 'resetgeneration', 1, ['id' => $lightbot->id]);
        $lightbot->resetgeneration = 1;

        $this->assertEqualsWithDelta(0.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_completion_metric_scores_completed_levels_only(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        $this->add_progress($lightbot, $user->id, 8, 0);

        $this->assertEqualsWithDelta(50.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_mastery_metric_scores_gold_levels_only(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('mastery');
        $this->add_progress($lightbot, $user->id, 16, 4);

        $this->assertEqualsWithDelta(25.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_hybrid_metric_scores_all_completed_no_gold_as_half_grade(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('hybrid');
        $this->add_progress($lightbot, $user->id, 16, 0);

        $this->assertEqualsWithDelta(50.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_hybrid_metric_scores_all_completed_half_gold_as_three_quarters_grade(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('hybrid');
        $this->add_progress($lightbot, $user->id, 16, 8);

        $this->assertEqualsWithDelta(75.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_hybrid_metric_scores_all_gold_as_full_grade(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('hybrid');
        $this->add_progress($lightbot, $user->id, 16, 16);

        $this->assertEqualsWithDelta(100.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_hybrid_metric_respects_custom_grademax(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('hybrid', 80);
        $this->add_progress($lightbot, $user->id, 16, 8);

        $this->assertEqualsWithDelta(60.0, lightbot_calculate_score($lightbot, $user->id), 0.00001);
    }

    public function test_targeted_regrade_clears_stale_grade_after_progress_deletion(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);
        $this->assertEqualsWithDelta(6.25, (float)$this->get_grade($lightbot, $user->id)->rawgrade, 0.00001);

        $DB->delete_records('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $user->id,
        ]);
        lightbot_update_grades($lightbot, $user->id);

        $this->assertNull($this->get_grade($lightbot, $user->id)->rawgrade);
    }

    public function test_full_regrade_clears_stale_grade_owner_without_progress(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 2, 0);
        lightbot_update_grades($lightbot);
        $this->assertEqualsWithDelta(12.5, (float)$this->get_grade($lightbot, $user->id)->rawgrade, 0.00001);

        $DB->delete_records('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $user->id,
        ]);
        lightbot_update_grades($lightbot);

        $this->assertNull($this->get_grade($lightbot, $user->id)->rawgrade);
    }

    public function test_full_regrade_includes_unenrolled_progress_owner(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);

        lightbot_update_grades($lightbot);

        $this->assertEqualsWithDelta(6.25, (float)$this->get_grade($lightbot, $user->id)->rawgrade, 0.00001);
    }

    public function test_mastery_progress_without_gold_pushes_real_zero(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('mastery');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);

        lightbot_update_grades($lightbot);

        $grade = $this->get_grade($lightbot, $user->id);
        $this->assertNotNull($grade->rawgrade);
        $this->assertEqualsWithDelta(0.0, (float)$grade->rawgrade, 0.00001);
    }

    public function test_targeted_regrade_reloads_latest_instance_configuration(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $stale = $this->create_lightbot('completion', 100);
        lightbot_grade_item_update($stale);
        $this->add_progress($stale, $user->id, 1, 0);
        $DB->set_field('lightbot', 'grademax', 200, ['id' => $stale->id]);

        lightbot_update_grades($stale, $user->id);

        $this->assertEqualsWithDelta(
            12.5,
            (float)$this->get_grade($stale, $user->id)->rawgrade,
            0.00001
        );
    }

    public function test_course_reset_deletes_only_selected_course_progress(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $othercourse = $this->getDataGenerator()->create_course();
        $first = $this->create_lightbot('completion', 100, $course);
        $second = $this->create_lightbot('completion', 100, $course);
        $other = $this->create_lightbot('completion', 100, $othercourse);
        $this->add_progress($first, $user->id, 1, 0);
        $this->add_progress($second, $user->id, 1, 0);
        $this->add_progress($other, $user->id, 1, 0);

        $status = lightbot_reset_userdata((object)[
            'courseid' => $course->id,
            'reset_lightbot' => 1,
            'reset_gradebook_grades' => 0,
        ]);

        $this->assertCount(1, $status);
        $this->assertFalse($DB->record_exists('lightbot_progress', ['lightbotid' => $first->id]));
        $this->assertFalse($DB->record_exists('lightbot_progress', ['lightbotid' => $second->id]));
        $this->assertTrue($DB->record_exists('lightbot_progress', ['lightbotid' => $other->id]));
        $this->assertEquals(1, (int)$DB->get_field('lightbot', 'resetgeneration', ['id' => $first->id]));
        $this->assertEquals(1, (int)$DB->get_field('lightbot', 'resetgeneration', ['id' => $second->id]));
        $this->assertEquals(0, (int)$DB->get_field('lightbot', 'resetgeneration', ['id' => $other->id]));
    }

    public function test_course_progress_reset_removes_locked_overridden_grade(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $lightbot = $this->create_lightbot('completion', 100, $course);
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);
        $grade = $this->get_grade($lightbot, $user->id);
        $DB->set_field('grade_grades', 'overridden', time(), ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'locked', time(), ['id' => $grade->id]);
        $DB->set_field('grade_items', 'locked', time(), ['id' => $grade->itemid]);

        lightbot_reset_userdata((object)[
            'courseid' => $course->id,
            'reset_lightbot' => 1,
            'reset_gradebook_grades' => 0,
        ]);

        $this->assertFalse($DB->record_exists('lightbot_progress', [
            'lightbotid' => $lightbot->id,
        ]));
        $this->assertFalse($DB->record_exists('grade_grades', ['id' => $grade->id]));
    }

    public function test_restore_replaces_locked_override_with_verified_progress_grade(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);

        $grade = $this->get_grade($lightbot, $user->id);
        $DB->set_field('grade_grades', 'rawgrade', 100, ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'finalgrade', 100, ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'overridden', time(), ['id' => $grade->id]);
        $DB->set_field('grade_grades', 'locked', time(), ['id' => $grade->id]);
        $DB->set_field('grade_items', 'locked', time(), ['id' => $grade->itemid]);

        lightbot_replace_restored_grades($lightbot);

        $restored = $this->get_grade($lightbot, $user->id);
        $this->assertEqualsWithDelta(6.25, (float)$restored->rawgrade, 0.00001);
        $this->assertEqualsWithDelta(6.25, (float)$restored->finalgrade, 0.00001);
        $this->assertEmpty($restored->locked);
        $this->assertEmpty($restored->overridden);
    }

    public function test_restore_clears_future_item_and_row_locktimes(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);

        $grade = $this->get_grade($lightbot, $user->id);
        $future = time() + DAYSECS;
        $DB->set_field('grade_items', 'locktime', $future, ['id' => $grade->itemid]);
        $DB->set_field('grade_grades', 'locktime', $future, ['id' => $grade->id]);

        lightbot_replace_restored_grades($lightbot);

        $item = $DB->get_record('grade_items', ['id' => $grade->itemid], '*', MUST_EXIST);
        $restored = $this->get_grade($lightbot, $user->id);
        $this->assertEmpty($item->locked);
        $this->assertEmpty($item->locktime);
        $this->assertEmpty($restored->locked);
        $this->assertEmpty($restored->locktime);

        $DB->insert_record('lightbot_progress', (object)[
            'lightbotid' => $lightbot->id,
            'userid' => $user->id,
            'generation' => 0,
            'level' => 1,
            'medal' => LIGHTBOT_MEDAL_NONE,
            'instructions' => 1,
            'programjson' => '',
            'timecompleted' => time(),
        ]);
        lightbot_update_grades($lightbot, $user->id);
        $this->assertEqualsWithDelta(
            12.5,
            (float)$this->get_grade($lightbot, $user->id)->rawgrade,
            0.00001
        );
    }

    public function test_usergrade_recovery_tasks_coalesce_and_retire_exactly(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');

        $firstid = lightbot_queue_activity_reconciliation(
            (int)$lightbot->id,
            'usergrade',
            (int)$lightbot->course,
            '',
            0,
            -1,
            60,
            (int)$user->id
        );
        $secondid = lightbot_queue_activity_reconciliation(
            (int)$lightbot->id,
            'usergrade',
            (int)$lightbot->course,
            '',
            0,
            -1,
            60,
            (int)$user->id
        );

        $this->assertSame($firstid, $secondid);
        $this->assertSame(1, $DB->count_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]));

        // Simulate the worker claiming/removing the old row, followed by a
        // newer progress commit queuing the same stable recovery key. The old
        // completion must not retire the new database row.
        \core\task\manager::delete_adhoc_task($firstid);
        $newid = lightbot_queue_activity_reconciliation(
            (int)$lightbot->id,
            'usergrade',
            (int)$lightbot->course,
            '',
            0,
            -1,
            60,
            (int)$user->id,
        );
        $this->assertNotSame($firstid, $newid);
        $this->assertFalse(lightbot_retire_activity_reconciliation(
            (int)$lightbot->id,
            'usergrade',
            (int)$lightbot->course,
            '',
            0,
            -1,
            (int)$user->id,
            $firstid
        ));
        $this->assertTrue($DB->record_exists('task_adhoc', ['id' => $newid]));
        $this->assertTrue(lightbot_retire_activity_reconciliation(
            (int)$lightbot->id,
            'usergrade',
            (int)$lightbot->course,
            '',
            0,
            -1,
            (int)$user->id,
            $newid
        ));
        $this->assertFalse($DB->record_exists('task_adhoc', ['id' => $newid]));
    }

    public function test_configuration_and_reset_fast_paths_retire_cursor_zero_tasks(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $lightbot = $this->create_lightbot('completion', 100, $course);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);

        $updated = clone $lightbot;
        $updated->instance = $lightbot->id;
        $updated->gradingmetric = 'mastery';
        lightbot_update_instance($updated);
        $this->assertSame(1, $DB->count_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]));
        $queued = $DB->get_record('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ], '*', MUST_EXIST);
        $queueddata = json_decode($queued->customdata);
        $event = \mod_lightbot\event\grading_configuration_changed::create([
            'context' => \context_course::instance($course->id),
            'courseid' => $course->id,
            'objectid' => $lightbot->id,
            'other' => ['reconciliationtoken' => $queueddata->token],
        ]);
        \mod_lightbot\observer::grading_configuration_changed($event);
        $this->assertSame(0, $DB->count_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]));

        lightbot_reset_userdata((object)[
            'courseid' => $course->id,
            'reset_lightbot' => 1,
            'reset_gradebook_grades' => 0,
        ]);
        $this->assertSame(1, $DB->count_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]));
        $event = \core\event\course_reset_ended::create([
            'context' => \context_course::instance($course->id),
            'courseid' => $course->id,
            'other' => ['reset_options' => ['reset_lightbot' => 1]],
        ]);
        \mod_lightbot\observer::course_reset_ended($event);
        $this->assertSame(0, $DB->count_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]));
    }

    public function test_configuration_and_reset_fast_paths_queue_only_advanced_continuations(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $lightbot = $this->create_lightbot('completion', 100, $course);
        lightbot_grade_item_update($lightbot);

        // One more owner than a bounded page guarantees a continuation even
        // on a fast test database. Moodle's XMLDB relations are intentionally
        // logical rather than physical, so high synthetic owner IDs keep this
        // regression focused and avoid creating 501 full user accounts.
        $firstuserid = (int)$DB->get_field_sql('SELECT MAX(id) FROM {user}') + 1000;
        $now = time();
        for ($offset = 0; $offset <= LIGHTBOT_GRADE_OWNER_BATCH_SIZE; $offset++) {
            $DB->insert_record('lightbot_progress', (object)[
                'lightbotid' => $lightbot->id,
                'userid' => $firstuserid + $offset,
                'generation' => 0,
                'level' => 0,
                'medal' => LIGHTBOT_MEDAL_GOLD,
                'instructions' => 3,
                'programjson' => '',
                'timecompleted' => $now,
            ]);
        }

        $configtoken = 'test-config-continuation';
        lightbot_queue_activity_reconciliation(
            (int)$lightbot->id,
            'regrade',
            (int)$course->id,
            $configtoken
        );
        $event = \mod_lightbot\event\grading_configuration_changed::create([
            'context' => \context_course::instance($course->id),
            'courseid' => $course->id,
            'objectid' => $lightbot->id,
            'other' => ['reconciliationtoken' => $configtoken],
        ]);
        \mod_lightbot\observer::grading_configuration_changed($event);

        $queued = $DB->get_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]);
        $this->assertCount(1, $queued);
        $configdata = json_decode(reset($queued)->customdata);
        $this->assertSame('regrade', $configdata->operation);
        $this->assertGreaterThan(0, (int)$configdata->afteruserid);
        $this->assertSame($configtoken, $configdata->token);
        \core\task\manager::delete_adhoc_task((int)reset($queued)->id);

        // Reuse the same owners in the new generation to force the reset
        // observer through the identical bounded fast-path/continuation edge.
        $DB->set_field('lightbot', 'resetgeneration', 1, ['id' => $lightbot->id]);
        $DB->set_field('lightbot_progress', 'generation', 1, ['lightbotid' => $lightbot->id]);
        lightbot_queue_activity_reconciliation(
            (int)$lightbot->id,
            'reset',
            (int)$course->id,
            'reset-generation:1',
            0,
            1
        );
        $event = \core\event\course_reset_ended::create([
            'context' => \context_course::instance($course->id),
            'courseid' => $course->id,
            'other' => ['reset_options' => ['reset_lightbot' => 1]],
        ]);
        \mod_lightbot\observer::course_reset_ended($event);

        $queued = $DB->get_records('task_adhoc', [
            'classname' => '\\mod_lightbot\\task\\reconcile_activity',
        ]);
        $this->assertCount(1, $queued);
        $resetdata = json_decode(reset($queued)->customdata);
        $this->assertSame('reset', $resetdata->operation);
        $this->assertGreaterThan(0, (int)$resetdata->afteruserid);
        $this->assertSame(1, (int)$resetdata->resetgeneration);
        $this->assertSame('reset-generation:1', $resetdata->token);
    }

    public function test_post_commit_reset_observer_removes_late_progress_and_grade(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $lightbot = $this->create_lightbot('completion', 100, $course);
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);
        $DB->set_field('lightbot', 'resetgeneration', 1, ['id' => $lightbot->id]);

        $event = \core\event\course_reset_ended::create([
            'context' => context_course::instance($course->id),
            'courseid' => $course->id,
            'other' => ['reset_options' => ['reset_lightbot' => 1]],
        ]);
        \mod_lightbot\observer::course_reset_ended($event);

        $this->assertFalse($DB->record_exists('lightbot_progress', [
            'lightbotid' => $lightbot->id,
        ]));
        $item = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
            'itemnumber' => 0,
        ], '*', MUST_EXIST);
        $grade = $DB->get_record('grade_grades', [
            'itemid' => $item->id,
            'userid' => $user->id,
        ]);
        $this->assertTrue(!$grade || $grade->rawgrade === null);
    }

    public function test_deferred_reset_reconciliation_task_is_idempotent(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);
        $DB->set_field('lightbot', 'resetgeneration', 1, ['id' => $lightbot->id]);

        $task = new \mod_lightbot\task\reconcile_activity();
        $task->set_custom_data([
            'lightbotid' => $lightbot->id,
            'operation' => 'reset',
        ]);
        $task->execute();
        $task->execute();

        $this->assertFalse($DB->record_exists('lightbot_progress', [
            'lightbotid' => $lightbot->id,
        ]));
        $grade = $DB->get_record('grade_grades', [
            'itemid' => $DB->get_field('grade_items', 'id', [
                'courseid' => $lightbot->course,
                'itemtype' => 'mod',
                'itemmodule' => 'lightbot',
                'iteminstance' => $lightbot->id,
                'itemnumber' => 0,
            ], MUST_EXIST),
            'userid' => $user->id,
        ]);
        $this->assertTrue(!$grade || $grade->rawgrade === null);
    }

    public function test_deferred_reset_task_preserves_current_generation_progress(): void {
        global $DB;

        $this->resetAfterTest();
        $olduser = $this->getDataGenerator()->create_user();
        $currentuser = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $olduser->id, 1, 0, 0);
        $DB->set_field('lightbot', 'resetgeneration', 1, ['id' => $lightbot->id]);
        $lightbot->resetgeneration = 1;
        $this->add_progress($lightbot, $currentuser->id, 1, 0, 1);

        $task = new \mod_lightbot\task\reconcile_activity();
        $task->set_custom_data([
            'lightbotid' => $lightbot->id,
            'operation' => 'reset',
            'token' => 'reset-generation:1',
        ]);
        $task->execute();

        $this->assertFalse($DB->record_exists('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $olduser->id,
        ]));
        $this->assertTrue($DB->record_exists('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $currentuser->id,
            'generation' => 1,
        ]));
        $this->assertEqualsWithDelta(
            6.25,
            (float)$this->get_grade($lightbot, $currentuser->id)->rawgrade,
            0.00001
        );
    }

    public function test_targeted_usergrade_task_recovers_a_missing_grade_push(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);

        $task = new \mod_lightbot\task\reconcile_activity();
        $task->set_custom_data([
            'lightbotid' => $lightbot->id,
            'operation' => 'usergrade',
            'userid' => $user->id,
            'token' => 'test-progress-recovery',
        ]);
        $task->execute();

        $this->assertEqualsWithDelta(
            6.25,
            (float)$this->get_grade($lightbot, $user->id)->rawgrade,
            0.00001
        );
    }

    public function test_ordinary_progress_respects_an_intentional_grade_lock(): void {
        global $DB;

        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('completion');
        lightbot_grade_item_update($lightbot);
        $this->add_progress($lightbot, $user->id, 1, 0);
        lightbot_update_grades($lightbot, $user->id);
        $grade = $this->get_grade($lightbot, $user->id);
        $DB->set_field('grade_grades', 'locked', time(), ['id' => $grade->id]);

        $DB->insert_record('lightbot_progress', (object)[
            'lightbotid' => $lightbot->id,
            'userid' => $user->id,
            'generation' => 0,
            'level' => 1,
            'medal' => LIGHTBOT_MEDAL_NONE,
            'instructions' => 1,
            'programjson' => '',
            'timecompleted' => time(),
        ]);
        lightbot_update_grades($lightbot, $user->id);

        $this->assertEqualsWithDelta(
            6.25,
            (float)$this->get_grade($lightbot, $user->id)->rawgrade,
            0.00001
        );
    }

    public function test_unlocked_grade_update_failure_is_not_silently_accepted(): void {
        $this->resetAfterTest();
        $lightbot = $this->create_lightbot('completion');

        $this->expectException(moodle_exception::class);
        lightbot_require_grade_update_result(GRADE_UPDATE_FAILED, $lightbot, 0, false);
    }

    public function test_direct_instance_callback_rejects_non_positive_grademax(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $this->expectException(moodle_exception::class);
        lightbot_add_instance((object)[
            'course' => $course->id,
            'name' => 'Invalid grade maximum',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'gradingmetric' => 'completion',
            'grademax' => -1,
        ]);
    }

    /**
     * Create a minimal Lightbot instance record for grading tests.
     *
     * @param string $gradingmetric
     * @param int $grademax
     * @return stdClass
     */
    private function create_lightbot(
        string $gradingmetric,
        int $grademax = 100,
        ?stdClass $course = null
    ): stdClass {
        if ($course === null) {
            $course = $this->getDataGenerator()->create_course();
        }
        return $this->getDataGenerator()->create_module('lightbot', (object)[
            'course' => $course->id,
            'name' => 'Test Lightbot',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'gradingmetric' => $gradingmetric,
            'grademax' => $grademax,
            'resetgeneration' => 0,
        ]);
    }

    /**
     * Return one user's grade record for an instance.
     *
     * @param stdClass $lightbot
     * @param int $userid
     * @return stdClass
     */
    private function get_grade(stdClass $lightbot, int $userid): stdClass {
        global $DB;

        $item = $DB->get_record('grade_items', [
            'courseid' => $lightbot->course,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
            'itemnumber' => 0,
        ], '*', MUST_EXIST);
        return $DB->get_record('grade_grades', [
            'itemid' => $item->id,
            'userid' => $userid,
        ], '*', MUST_EXIST);
    }

    /**
     * Add synthetic progress rows for one user.
     *
     * @param stdClass $lightbot
     * @param int $userid
     * @param int $completed
     * @param int $gold
     */
    private function add_progress(
        stdClass $lightbot,
        int $userid,
        int $completed,
        int $gold,
        ?int $generation = null
    ): void {
        global $DB;

        $now = time();
        for ($level = 0; $level < $completed; $level++) {
            $DB->insert_record('lightbot_progress', (object)[
                'lightbotid' => $lightbot->id,
                'userid' => $userid,
                'generation' => $generation ?? (int)($lightbot->resetgeneration ?? 0),
                'level' => $level,
                'medal' => $level < $gold ? LIGHTBOT_MEDAL_GOLD : LIGHTBOT_MEDAL_NONE,
                'instructions' => 1,
                'programjson' => '',
                'timecompleted' => $now,
            ]);
        }
    }
}
