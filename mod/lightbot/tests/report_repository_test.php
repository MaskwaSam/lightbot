<?php
// This file is part of Moodle - http://moodle.org/

namespace mod_lightbot;

use mod_lightbot\local\report_repository;

defined('MOODLE_INTERNAL') || die();

/**
 * Report membership consistency tests.
 */
final class report_repository_test extends \advanced_testcase {

    public function test_report_and_review_membership_excludes_every_suspended_user(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $lightbot = $this->getDataGenerator()->create_module('lightbot', [
            'course' => $course->id,
            'name' => 'Report membership test',
        ]);
        $cm = get_coursemodule_from_instance(
            'lightbot',
            $lightbot->id,
            $course->id,
            false,
            MUST_EXIST
        );
        $context = \context_module::instance($cm->id);

        $active = $this->create_enrolled_user($course, 'Active');
        $inactive = $this->create_enrolled_user($course, 'Inactive');
        $sitesuspended = $this->create_enrolled_user($course, 'Site suspended');
        $enrolsuspended = $this->create_enrolled_user(
            $course,
            'Enrol suspended',
            ENROL_USER_SUSPENDED
        );
        $deleted = $this->create_enrolled_user($course, 'Deleted');
        $DB->set_field('user', 'suspended', 1, ['id' => $sitesuspended->id]);
        delete_user($deleted);

        foreach ([$active, $sitesuspended, $enrolsuspended, $deleted] as $user) {
            $DB->insert_record('lightbot_progress', (object)[
                'lightbotid' => $lightbot->id,
                'userid' => $user->id,
                'generation' => 0,
                'level' => 0,
                'medal' => LIGHTBOT_MEDAL_GOLD,
                'instructions' => 3,
                'programjson' => '{}',
                'timecompleted' => time(),
            ]);
        }

        $all = report_repository::get_user_page($context, $lightbot, false, 0, 50);
        $this->assertSame(2, $all['total']);
        $this->assertEqualsCanonicalizing(
            [(int)$active->id, (int)$inactive->id],
            array_map('intval', array_keys($all['users']))
        );

        $activeonly = report_repository::get_user_page($context, $lightbot, true, 0, 50);
        $this->assertSame(1, $activeonly['total']);
        $this->assertSame([(int)$active->id], array_map('intval', array_keys($activeonly['users'])));

        $summary = report_repository::get_summary($context, $lightbot);
        $this->assertSame(1, $summary[0][LIGHTBOT_MEDAL_NONE]);
        $this->assertSame(1, $summary[0][LIGHTBOT_MEDAL_GOLD]);
        $this->assertTrue(report_repository::is_reviewable_user($context, $active));
        $this->assertTrue(report_repository::is_reviewable_user($context, $inactive));
        $this->assertFalse(report_repository::is_reviewable_user(
            $context,
            $DB->get_record('user', ['id' => $sitesuspended->id])
        ));
        $this->assertFalse(report_repository::is_reviewable_user($context, $enrolsuspended));
        $this->assertFalse(report_repository::is_reviewable_user(
            $context,
            $DB->get_record('user', ['id' => $deleted->id])
        ));
    }

    private function create_enrolled_user(
        \stdClass $course,
        string $lastname,
        int $status = ENROL_USER_ACTIVE
    ): \stdClass {
        global $DB;

        $user = $this->getDataGenerator()->create_user(['lastname' => $lastname]);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $instance = $DB->get_record(
            'enrol',
            ['courseid' => $course->id, 'enrol' => 'manual'],
            '*',
            MUST_EXIST
        );
        enrol_get_plugin('manual')->enrol_user($instance, $user->id, $roleid, 0, 0, $status);
        return $user;
    }
}
