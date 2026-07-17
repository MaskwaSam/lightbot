<?php
defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lightbot/lib.php');

/**
 * Restore steps for mod_lightbot.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_lightbot_activity_structure_step extends restore_activity_structure_step {

    /** @var int Legacy progress rows that have no proof program. */
    private $skippedlegacyprogress = 0;

    /** @var int Modern progress rows rejected by the current verifier. */
    private $skippedinvalidprogress = 0;

    /** @var int Archived rows outside the restored parent generation. */
    private $skippedstaleprogress = 0;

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
        $data->resetgeneration = max(0, (int)($data->resetgeneration ?? 0));

        $newitemid = $DB->insert_record('lightbot', $data);
        $this->apply_activity_instance($newitemid);
    }

    protected function process_lightbot_progress($data) {
        global $DB;

        $data = (object)$data;
        $data->lightbotid = $this->get_new_parentid('lightbot');
        $data->userid = $this->get_mappingid('user', $data->userid);

        if (!$data->userid) {
            return;
        }

        if (!isset($data->programjson) || trim((string)$data->programjson) === '') {
            // The programjson field did not exist in early Lightbot backups.
            // Those medals cannot prove completion to the current verifier.
            $this->skippedlegacyprogress++;
            return;
        }

        // Backups are external input too. Restore only progress whose saved
        // program independently proves completion, and correct all derived
        // fields from the verifier rather than trusting the archive.
        try {
            $verified = \mod_lightbot\local\program_verifier::verify(
                (int)$data->level,
                (string)($data->programjson ?? '')
            );
        } catch (\invalid_parameter_exception $e) {
            $this->skippedinvalidprogress++;
            return;
        }
        $data->medal = $verified['medal'];
        $data->instructions = $verified['instructions'];
        $data->programjson = $verified['programjson'];
        // Do not trust an archive's row generation independently of its
        // restored parent. This still imports older backups because both the
        // missing parent and row generations default to zero.
        $parentgeneration = (int)$DB->get_field(
            'lightbot',
            'resetgeneration',
            ['id' => $data->lightbotid],
            MUST_EXIST
        );
        $archivedgeneration = max(0, (int)($data->generation ?? 0));
        if ($archivedgeneration !== $parentgeneration) {
            $this->skippedstaleprogress++;
            return;
        }
        $data->generation = $parentgeneration;
        $DB->insert_record('lightbot_progress', $data);
    }

    protected function after_execute() {
        $this->add_related_files('mod_lightbot', 'intro', null);

        // Structure-step counters are not guaranteed to survive controller
        // persistence until the late after_restore phase. Emit the aggregate
        // warning now, immediately after every progress element was processed.
        global $DB;
        $lightbot = $DB->get_record(
            'lightbot',
            ['id' => $this->task->get_activityid()],
            '*',
            MUST_EXIST
        );
        $this->log_skipped_progress_warnings($lightbot);
    }

    /**
     * Report every progress row rejected under the strict restore policy.
     *
     * @param stdClass $lightbot Restored activity record.
     */
    protected function log_skipped_progress_warnings(stdClass $lightbot): void {
        $warningdata = (object)[
            'activity' => format_string($lightbot->name),
            'count' => $this->skippedlegacyprogress,
        ];
        if ($this->skippedlegacyprogress > 0) {
            $this->log(
                get_string('restorelegacyskipped', 'mod_lightbot', $warningdata),
                backup::LOG_WARNING
            );
        }
        $warningdata->count = $this->skippedinvalidprogress + $this->skippedstaleprogress;
        if ($warningdata->count > 0) {
            $this->log(
                get_string('restoreinvalidskipped', 'mod_lightbot', $warningdata),
                backup::LOG_WARNING
            );
        }
    }

    /**
     * Recalculate grades after core has processed grades.xml.
     */
    protected function after_restore() {
        global $DB;

        $lightbot = $DB->get_record(
            'lightbot',
            ['id' => $this->task->get_activityid()],
            '*',
            MUST_EXIST
        );
        lightbot_replace_restored_grades($lightbot);
    }
}
