<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Restore steps for mod_lightbot.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_lightbot_activity_structure_step extends restore_activity_structure_step {

    protected function define_structure() {
        $paths = [
            new restore_path_element('lightbot', '/activity/lightbot'),
        ];

        if ($this->get_setting_value('userinfo')) {
            $paths[] = new restore_path_element('lightbot_progress', '/activity/lightbot/progresses/progress');
        }

        return $this->prepare_activity_structure($paths);
    }

    protected function process_lightbot($data) {
        global $DB;

        $data = (object)$data;
        $data->course = $this->get_courseid();

        if (!isset($data->gradingmetric) || $data->gradingmetric === '') {
            $data->gradingmetric = 'completion';
        }
        if (!isset($data->grademax) || (int)$data->grademax <= 0) {
            $data->grademax = 100;
        }

        $newitemid = $DB->insert_record('lightbot', $data);
        $this->apply_activity_instance($newitemid);
    }

    protected function process_lightbot_progress($data) {
        global $DB;

        $data = (object)$data;
        $data->lightbotid = $this->get_new_parentid('lightbot');
        $data->userid = $this->get_mappingid('user', $data->userid);

        if ($data->userid) {
            $DB->insert_record('lightbot_progress', $data);
        }
    }

    protected function after_execute() {
        $this->add_related_files('mod_lightbot', 'intro', null);
    }
}
