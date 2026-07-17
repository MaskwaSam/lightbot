<?php
namespace mod_lightbot\event;

defined('MOODLE_INTERNAL') || die();

/**
 * Grading configuration changed event used for post-commit regrading.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grading_configuration_changed extends \core\event\base {
    /**
     * Initialize event data.
     */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'lightbot';
    }

    /**
     * Return localized event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('eventgrading_configuration_changed', 'mod_lightbot');
    }

    /**
     * Describe the event.
     *
     * @return string
     */
    public function get_description(): string {
        return "The grading configuration for Lightbot activity '{$this->objectid}' changed.";
    }

    /**
     * Link to the course containing the activity.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/course/view.php', ['id' => $this->courseid]);
    }
}
