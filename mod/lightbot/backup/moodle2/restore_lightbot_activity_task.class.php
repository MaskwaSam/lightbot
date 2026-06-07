<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/lightbot/backup/moodle2/restore_lightbot_stepslib.php');

/**
 * Restore activity task for mod_lightbot.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_lightbot_activity_task extends restore_activity_task {

    protected function define_my_settings() {
    }

    protected function define_my_steps() {
        $this->add_step(new restore_lightbot_activity_structure_step('lightbot_structure', 'lightbot.xml'));
    }

    public static function define_decode_contents() {
        return [
            new restore_decode_content('lightbot', ['intro'], 'lightbot'),
        ];
    }

    public static function define_decode_rules() {
        return [
            new restore_decode_rule('LIGHTBOTVIEWBYID', '/mod/lightbot/view.php?id=$1', 'course_module'),
            new restore_decode_rule('LIGHTBOTINDEX', '/mod/lightbot/index.php?id=$1', 'course'),
        ];
    }

    public static function define_restore_log_rules() {
        return [
            new restore_log_rule('lightbot', 'add', 'view.php?id={course_module}', '{lightbot}'),
            new restore_log_rule('lightbot', 'update', 'view.php?id={course_module}', '{lightbot}'),
            new restore_log_rule('lightbot', 'view', 'view.php?id={course_module}', '{lightbot}'),
        ];
    }

    public static function define_restore_log_rules_for_course() {
        return [
            new restore_log_rule('lightbot', 'view all', 'index.php?id={course}', null),
        ];
    }
}
