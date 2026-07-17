<?php
namespace mod_lightbot;

defined('MOODLE_INTERNAL') || die();

/**
 * Post-commit lifecycle reconciliation.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class observer {
    /** Number of post-commit attempts before surfacing an observer failure. */
    private const POST_COMMIT_ATTEMPTS = 3;

    /**
     * Persist a final reconciliation attempt for cron.
     *
     * @param int $lightbotid
     * @param string $operation reset or regrade
     * @param int $courseid Required for deleted-instance cleanup.
     * @param string $token Lifecycle generation/signature for safe deduplication.
     * @param int $afteruserid Exclusive owner cursor for a continuation.
     * @param int $resetgeneration Reset generation represented by a reset task.
     */
    private static function queue_reconciliation(
        int $lightbotid,
        string $operation,
        int $courseid = 0,
        string $token = '',
        int $afteruserid = 0,
        int $resetgeneration = -1
    ): void {
        lightbot_queue_activity_reconciliation(
            $lightbotid,
            $operation,
            $courseid,
            $token,
            $afteruserid,
            $resetgeneration
        );
    }

    /**
     * Regrade an activity after a transaction-wrapped instance edit commits.
     *
     * @param event\grading_configuration_changed $event
     */
    public static function grading_configuration_changed(
        event\grading_configuration_changed $event
    ): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/lightbot/lib.php');
        $lightbot = $DB->get_record('lightbot', ['id' => $event->objectid]);
        if (!$lightbot) {
            return;
        }
        $token = (string)($event->other['reconciliationtoken'] ?? '');
        if ($token === '') {
            // Compatibility for an event raised by code cached from the prior
            // release. Current edits prequeue and carry their durable token.
            $token = 'config-event:' . bin2hex(random_bytes(16));
        }

        for ($attempt = 0; $attempt < self::POST_COMMIT_ATTEMPTS; $attempt++) {
            try {
                $batch = lightbot_update_grade_owner_batch(
                    (int)$lightbot->id,
                    0,
                    true,
                    5,
                    LIGHTBOT_GRADE_WEB_PAGE_SECONDS
                );
                // The prequeued cursor-zero task was only crash recovery for
                // this fast path. Retire that exact token before persisting a
                // continuation so normal edits do not repeat from zero.
                lightbot_retire_activity_reconciliation(
                    (int)$lightbot->id,
                    'regrade',
                    (int)$lightbot->course,
                    $token
                );
                if (!$batch['done']) {
                    self::queue_reconciliation(
                        (int)$lightbot->id,
                        'regrade',
                        (int)$lightbot->course,
                        $token,
                        (int)$batch['nextuserid']
                    );
                }
                return;
            } catch (\Throwable $e) {
                if ($attempt + 1 >= self::POST_COMMIT_ATTEMPTS) {
                    self::queue_reconciliation(
                        (int)$lightbot->id,
                        'regrade',
                        (int)$lightbot->course,
                        $token
                    );
                    debugging(
                        'Deferred Lightbot configuration regrade to an ad-hoc task: ' . $e->getMessage(),
                        DEBUG_DEVELOPER
                    );
                    return;
                }
            }
        }
    }

    /**
     * Finish a requested Lightbot progress reset after core commits its reset.
     *
     * The normal reset callback performs the transactional deletion. This
     * external observer is dispatched after that transaction commits and
     * closes the small window in which a first submission could otherwise be
     * invisible to the reset DELETE.
     *
     * @param \core\event\course_reset_ended $event
     */
    public static function course_reset_ended(\core\event\course_reset_ended $event): void {
        global $CFG, $DB;

        $options = (array)($event->other['reset_options'] ?? []);
        if (empty($options['reset_lightbot'])) {
            return;
        }

        require_once($CFG->dirroot . '/mod/lightbot/lib.php');
        $lightbots = $DB->get_records('lightbot', ['course' => $event->courseid]);
        foreach ($lightbots as $lightbot) {
            $targetgeneration = (int)($lightbot->resetgeneration ?? 0);
            for ($attempt = 0; $attempt < self::POST_COMMIT_ATTEMPTS; $attempt++) {
                $activitylock = null;
                try {
                    $activitylock = lightbot_get_activity_mutation_lock((int)$lightbot->id, 5);
                    $current = $DB->get_record('lightbot', ['id' => $lightbot->id]);
                    if (!$current) {
                        break;
                    }
                    $targetgeneration = (int)($current->resetgeneration ?? 0);
                    $DB->delete_records_select(
                        'lightbot_progress',
                        'lightbotid = :lightbotid AND generation < :generation',
                        [
                            'lightbotid' => $current->id,
                            'generation' => $targetgeneration,
                        ]
                    );
                    $activitylock->release();
                    $activitylock = null;

                    // Reconcile, rather than blindly reset, so a legitimate
                    // submission in the new generation survives a delayed
                    // observer and retains its grade.
                    $batch = lightbot_update_grade_owner_batch(
                        (int)$current->id,
                        0,
                        true,
                        5,
                        LIGHTBOT_GRADE_WEB_PAGE_SECONDS
                    );
                    lightbot_retire_activity_reconciliation(
                        (int)$lightbot->id,
                        'reset',
                        (int)$lightbot->course,
                        'reset-generation:' . $targetgeneration,
                        0,
                        $targetgeneration
                    );
                    if (!$batch['done']) {
                        self::queue_reconciliation(
                            (int)$lightbot->id,
                            'reset',
                            (int)$lightbot->course,
                            'reset-generation:' . $targetgeneration,
                            (int)$batch['nextuserid'],
                            $targetgeneration
                        );
                    }
                    break;
                } catch (\Throwable $e) {
                    if ($attempt + 1 >= self::POST_COMMIT_ATTEMPTS) {
                        self::queue_reconciliation(
                            (int)$lightbot->id,
                            'reset',
                            (int)$lightbot->course,
                            'reset-generation:' . $targetgeneration,
                            0,
                            $targetgeneration
                        );
                        debugging(
                            'Deferred Lightbot reset reconciliation to an ad-hoc task: ' . $e->getMessage(),
                            DEBUG_DEVELOPER
                        );
                        break;
                    }
                } finally {
                    if ($activitylock) {
                        $activitylock->release();
                    }
                }
            }
        }
    }
}
