<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Event observers for mod_lightbot.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$observers = [
    [
        'eventname' => '\core\event\course_reset_ended',
        'callback' => '\mod_lightbot\observer::course_reset_ended',
        // External observers are buffered until the enclosing reset DB
        // transaction commits. The final sweep must not run inside it.
        'internal' => false,
    ],
    [
        'eventname' => '\mod_lightbot\event\grading_configuration_changed',
        'callback' => '\mod_lightbot\observer::grading_configuration_changed',
        'internal' => false,
    ],
];
