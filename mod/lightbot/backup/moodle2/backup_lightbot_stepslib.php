<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Backup steps for mod_lightbot.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_lightbot_activity_structure_step extends backup_activity_structure_step {

    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $lightbot = new backup_nested_element('lightbot', ['id'], [
            'name', 'intro', 'introformat', 'gradingmetric', 'grademax',
            'timecreated', 'timemodified',
        ]);

        $progresses = new backup_nested_element('progresses');
        $progress = new backup_nested_element('progress', ['id'], [
            'userid', 'level', 'medal', 'instructions', 'programjson',
            'timecompleted',
        ]);

        $lightbot->add_child($progresses);
        $progresses->add_child($progress);

        $lightbot->set_source_table('lightbot', ['id' => backup::VAR_ACTIVITYID]);

        if ($userinfo) {
            $progress->set_source_table('lightbot_progress', ['lightbotid' => backup::VAR_PARENTID]);
        }

        $progress->annotate_ids('user', 'userid');
        $lightbot->annotate_files('mod_lightbot', 'intro', null);

        return $this->prepare_activity_structure($lightbot);
    }
}
