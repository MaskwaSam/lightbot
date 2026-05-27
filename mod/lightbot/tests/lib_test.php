<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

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
final class mod_lightbot_lib_testcase extends advanced_testcase {

    public function test_no_progress_returns_zero(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $lightbot = $this->create_lightbot('hybrid');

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

    /**
     * Create a minimal Lightbot instance record for grading tests.
     *
     * @param string $gradingmetric
     * @param int $grademax
     * @return stdClass
     */
    private function create_lightbot(string $gradingmetric, int $grademax = 100): stdClass {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $lightbot = (object)[
            'course' => $course->id,
            'name' => 'Test Lightbot',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'gradingmetric' => $gradingmetric,
            'grademax' => $grademax,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $lightbot->id = $DB->insert_record('lightbot', $lightbot);

        return $lightbot;
    }

    /**
     * Add synthetic progress rows for one user.
     *
     * @param stdClass $lightbot
     * @param int $userid
     * @param int $completed
     * @param int $gold
     */
    private function add_progress(stdClass $lightbot, int $userid, int $completed, int $gold): void {
        global $DB;

        $now = time();
        for ($level = 0; $level < $completed; $level++) {
            $DB->insert_record('lightbot_progress', (object)[
                'lightbotid' => $lightbot->id,
                'userid' => $userid,
                'level' => $level,
                'medal' => $level < $gold ? LIGHTBOT_MEDAL_GOLD : LIGHTBOT_MEDAL_NONE,
                'instructions' => 1,
                'programjson' => '',
                'timecompleted' => $now,
            ]);
        }
    }
}
