<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/lightbot/backup/moodle2/backup_lightbot_stepslib.php');

/**
 * Backup activity task for mod_lightbot.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_lightbot_activity_task extends backup_activity_task {

    protected function define_my_settings() {
    }

    protected function define_my_steps() {
        $this->add_step(new backup_lightbot_activity_structure_step('lightbot_structure', 'lightbot.xml'));
    }

    public static function encode_content_links($content) {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '/');

        $search = '/(' . $base . '\/mod\/lightbot\/view.php\?id\=)([0-9]+)/';
        $content = preg_replace($search, '$@LIGHTBOTVIEWBYID*$2@$', $content);

        $search = '/(' . $base . '\/mod\/lightbot\/index.php\?id\=)([0-9]+)/';
        $content = preg_replace($search, '$@LIGHTBOTINDEX*$2@$', $content);

        return $content;
    }
}
