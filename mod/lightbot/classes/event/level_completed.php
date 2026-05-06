<?php
namespace mod_lightbot\event;

defined('MOODLE_INTERNAL') || die();

class level_completed extends \core\event\base {

    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'lightbot';
    }

    public static function get_name() {
        return get_string('eventlevel_completed', 'mod_lightbot');
    }

    public function get_description() {
        $level = isset($this->other['level']) ? $this->other['level'] : '?';
        $medal = isset($this->other['medal']) ? $this->other['medal'] : '?';
        return "User {$this->userid} completed level {$level} with medal {$medal} in lightbot {$this->objectid}.";
    }

    public function get_url() {
        return new \moodle_url('/mod/lightbot/view.php', ['id' => $this->contextinstanceid]);
    }
}
