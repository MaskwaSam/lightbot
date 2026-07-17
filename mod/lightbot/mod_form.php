<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

class mod_lightbot_mod_form extends moodleform_mod {

    public function definition() {
        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('lightbotname', 'mod_lightbot'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');

        $this->standard_intro_elements();

        $mform->addElement('header', 'gradingsection', get_string('gradingsection', 'mod_lightbot'));
        $mform->addElement('select', 'gradingmetric', get_string('gradingmetric', 'mod_lightbot'), [
            'notgraded' => get_string('gradingmetric_notgraded', 'mod_lightbot'),
            'completion' => get_string('gradingmetric_completion', 'mod_lightbot'),
            'mastery'    => get_string('gradingmetric_mastery', 'mod_lightbot'),
            'hybrid'     => get_string('gradingmetric_hybrid', 'mod_lightbot'),
        ]);
        $mform->setDefault('gradingmetric', 'completion');
        $mform->addHelpButton('gradingmetric', 'gradingmetric', 'mod_lightbot');

        $mform->addElement('text', 'grademax', get_string('grademax', 'grades'), ['size' => 5]);
        $mform->setType('grademax', PARAM_INT);
        $mform->setDefault('grademax', 100);
        $mform->addRule('grademax', null, 'required', null, 'client');
        $mform->addRule('grademax', null, 'numeric', null, 'client');
        $mform->hideIf('grademax', 'gradingmetric', 'eq', 'notgraded');
        $mform->disabledIf('grademax', 'gradingmetric', 'eq', 'notgraded');

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (($data['gradingmetric'] ?? 'completion') !== 'notgraded'
                && (!isset($data['grademax']) || (int)$data['grademax'] <= 0)) {
            $errors['grademax'] = get_string('invalidgrademax', 'mod_lightbot');
        }
        return $errors;
    }
}
