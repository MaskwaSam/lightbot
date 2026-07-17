<?php
// This file is part of Moodle - http://moodle.org/

defined('MOODLE_INTERNAL') || die();

/**
 * Lightbot module data generator.
 *
 * @package    mod_lightbot
 * @category   test
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mod_lightbot_generator extends testing_module_generator {

    /**
     * Create a Lightbot course module with grading defaults.
     *
     * @param stdClass|array|null $record
     * @param array|null $options
     * @return stdClass
     */
    public function create_instance($record = null, ?array $options = null) {
        $record = (object)(array)$record;
        $record->name = $record->name ?? 'Test Lightbot';
        $record->intro = $record->intro ?? '';
        $record->introformat = $record->introformat ?? FORMAT_HTML;
        $record->gradingmetric = $record->gradingmetric ?? 'completion';
        $record->grademax = $record->grademax ?? 100;
        return parent::create_instance($record, $options);
    }
}
