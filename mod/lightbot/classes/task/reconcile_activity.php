<?php
namespace mod_lightbot\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Durable fallback for post-commit Lightbot lifecycle reconciliation.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconcile_activity extends \core\task\adhoc_task {
    /**
     * Return the localized task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskreconcileactivity', 'mod_lightbot');
    }

    /**
     * Run an idempotent reset or grade reconciliation.
     */
    public function execute(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/lightbot/lib.php');
        $data = $this->get_custom_data();
        $lightbotid = (int)($data->lightbotid ?? 0);
        $operation = (string)($data->operation ?? '');
        $courseid = (int)($data->courseid ?? 0);
        $token = (string)($data->token ?? '');
        $afteruserid = max(0, (int)($data->afteruserid ?? 0));
        $userid = max(0, (int)($data->userid ?? 0));
        $targetgeneration = (int)($data->resetgeneration ?? -1);
        if ($lightbotid <= 0 || !in_array($operation, ['regrade', 'usergrade', 'reset', 'delete'], true)) {
            throw new \coding_exception('Invalid Lightbot reconciliation task data');
        }

        if ($operation === 'delete') {
            if ($courseid <= 0) {
                throw new \coding_exception('Deleted Lightbot reconciliation requires a course id');
            }
            $activitylock = lightbot_get_activity_mutation_lock($lightbotid, 30);
            try {
                $DB->delete_records('lightbot_progress', ['lightbotid' => $lightbotid]);
                lightbot_grade_item_delete((object)[
                    'id' => $lightbotid,
                    'course' => $courseid,
                ]);
            } finally {
                $activitylock->release();
            }
            return;
        }

        $lightbot = $DB->get_record('lightbot', ['id' => $lightbotid]);
        if (!$lightbot) {
            return;
        }

        if ($operation === 'usergrade') {
            if ($userid <= 0) {
                throw new \coding_exception('Targeted Lightbot grade reconciliation requires a user id');
            }
            lightbot_update_grades($lightbot, $userid);
            return;
        }

        if ($operation === 'regrade') {
            $batch = lightbot_update_grade_owner_batch(
                $lightbotid,
                $afteruserid,
                true,
                10,
                LIGHTBOT_GRADE_TASK_PAGE_SECONDS
            );
            if (!$batch['done']) {
                lightbot_queue_activity_reconciliation(
                    $lightbotid,
                    'regrade',
                    (int)$lightbot->course,
                    $token,
                    (int)$batch['nextuserid']
                );
            }
            return;
        }

        // The persisted reset generation is the original linearization point,
        // so a prequeued or fallback task preserves later student work.
        $activitylock = lightbot_get_activity_mutation_lock($lightbotid, 30);
        try {
            $current = $DB->get_record('lightbot', ['id' => $lightbotid]);
            if (!$current) {
                return;
            }
            $currentgeneration = (int)($current->resetgeneration ?? 0);
            if ($targetgeneration >= 0 && $targetgeneration !== $currentgeneration) {
                // A continuation from an older reset must restart owner
                // reconciliation after a newer generation fence. Otherwise
                // low-ID stale grade owners already passed by its cursor could
                // survive if the newer observer was lost.
                $afteruserid = 0;
                $targetgeneration = $currentgeneration;
                $token = 'reset-generation:' . $currentgeneration;
            } else if ($targetgeneration < 0) {
                $targetgeneration = $currentgeneration;
            }
            $DB->delete_records_select(
                'lightbot_progress',
                'lightbotid = :lightbotid AND generation < :generation',
                [
                    'lightbotid' => $lightbotid,
                    'generation' => $currentgeneration,
                ]
            );
        } finally {
            $activitylock->release();
        }

        $current = $DB->get_record('lightbot', ['id' => $lightbotid]);
        if ($current) {
            $batch = lightbot_update_grade_owner_batch(
                $lightbotid,
                $afteruserid,
                true,
                10,
                LIGHTBOT_GRADE_TASK_PAGE_SECONDS
            );
            if (!$batch['done']) {
                lightbot_queue_activity_reconciliation(
                    $lightbotid,
                    'reset',
                    (int)$current->course,
                    $token,
                    (int)$batch['nextuserid'],
                    $targetgeneration
                );
            }
        }
    }
}
