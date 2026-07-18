<?php
defined('MOODLE_INTERNAL') || die();

const LIGHTBOT_TOTAL_LEVELS = 16;

const LIGHTBOT_MEDAL_NONE = 1;
const LIGHTBOT_MEDAL_BRONZE = 2;
const LIGHTBOT_MEDAL_SILVER = 3;
const LIGHTBOT_MEDAL_GOLD = 4;
const LIGHTBOT_GRADE_SYNC_ATTEMPTS = 10;
const LIGHTBOT_GRADE_OWNER_BATCH_SIZE = 500;
const LIGHTBOT_GRADE_WEB_PAGE_SECONDS = 20;
const LIGHTBOT_GRADE_TASK_PAGE_SECONDS = 50;

// Public helper retained for callers and tests. The authoritative thresholds
// now live beside the server-side level maps used by the program verifier.
function lightbot_level_thresholds() {
    return array_map(static function($level) {
        return $level['medals'];
    }, \mod_lightbot\local\level_catalog::all());
}

/**
 * Compute the best medal achievable at $level with $instructions count.
 * Mirrors `awardMedal` in lightbot.model.medals.js. This helper must only be
 * used after the submitted program has been verified to solve the level.
 */
function lightbot_medal_for_instructions($level, $instructions) {
    $thresholds = lightbot_level_thresholds();
    if (!isset($thresholds[$level]) || $instructions <= 0) {
        return LIGHTBOT_MEDAL_NONE;
    }
    $t = $thresholds[$level];
    if ($instructions <= $t['gold'])   return LIGHTBOT_MEDAL_GOLD;
    if ($instructions <= $t['silver']) return LIGHTBOT_MEDAL_SILVER;
    if ($instructions <= $t['bronze']) return LIGHTBOT_MEDAL_BRONZE;
    return LIGHTBOT_MEDAL_NONE;
}

function lightbot_is_plausible_completion($level, $instructions) {
    $thresholds = lightbot_level_thresholds();
    return isset($thresholds[$level]) && $instructions > 0;
}

function lightbot_array_is_list($value) {
    if (!is_array($value)) {
        return false;
    }
    $i = 0;
    foreach (array_keys($value) as $key) {
        if ($key !== $i++) {
            return false;
        }
    }
    return true;
}

function lightbot_clean_program_nodes($nodes, &$instructioncount, $depth = 0) {
    if (!is_array($nodes) || !lightbot_array_is_list($nodes)) {
        throw new \invalid_parameter_exception('program must be a list');
    }
    if ($depth > 20) {
        throw new \invalid_parameter_exception('program nesting too deep');
    }

    $out = [];
    $allowed = ['walk', 'jump', 'light', 'turnLeft', 'turnRight', 'repeat'];
    foreach ($nodes as $node) {
        if (!is_array($node)) {
            throw new \invalid_parameter_exception('program instruction must be an object');
        }
        $type = isset($node['type']) ? $node['type'] : (isset($node['name']) ? $node['name'] : '');
        if (!in_array($type, $allowed, true)) {
            throw new \invalid_parameter_exception('program instruction type is invalid');
        }
        $instructioncount++;
        if ($instructioncount > 1000) {
            throw new \invalid_parameter_exception('program has too many instructions');
        }

        if ($type === 'repeat') {
            $count = isset($node['count']) ? (int)$node['count'] : (isset($node['counter']) ? (int)$node['counter'] : 2);
            if ($count < 1) {
                $count = 1;
            } else if ($count > 99) {
                $count = 99;
            }
            $body = isset($node['body']) && is_array($node['body']) ? $node['body'] : [];
            $out[] = [
                'type' => 'repeat',
                'count' => $count,
                'body' => lightbot_clean_program_nodes($body, $instructioncount, $depth + 1),
            ];
        } else {
            $out[] = ['type' => $type];
        }
    }

    return $out;
}

function lightbot_normalize_program_json($raw, &$instructioncount = null) {
    $instructioncount = 0;
    $raw = trim((string)$raw);
    if ($raw === '') {
        return '';
    }
    if (strlen($raw) > 65535) {
        throw new \invalid_parameter_exception('program is too large');
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        throw new \invalid_parameter_exception('program must be valid json');
    }

    if (lightbot_array_is_list($decoded)) {
        $program = $decoded;
    } else if (isset($decoded['program']) && is_array($decoded['program'])) {
        $program = $decoded['program'];
    } else {
        throw new \invalid_parameter_exception('program payload is invalid');
    }

    $program = lightbot_clean_program_nodes($program, $instructioncount);
    if (!$program) {
        return '';
    }

    return json_encode([
        'version' => 1,
        'program' => $program,
    ], JSON_UNESCAPED_SLASHES);
}

function lightbot_program_payload_from_json($programjson) {
    $programjson = trim((string)$programjson);
    if ($programjson === '') {
        return [];
    }

    $decoded = json_decode($programjson, true);
    if (!is_array($decoded)) {
        return [];
    }
    if (lightbot_array_is_list($decoded)) {
        return $decoded;
    }
    if (isset($decoded['program']) && is_array($decoded['program'])) {
        return $decoded['program'];
    }
    return [];
}

function lightbot_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:               return true;
        case FEATURE_BACKUP_MOODLE2:          return true;
        case FEATURE_GRADE_HAS_GRADE:         return true;
        case FEATURE_GROUPS:                  return false;
        case FEATURE_GROUPINGS:               return false;
        case FEATURE_COMPLETION_TRACKS_VIEWS: return true;
        case FEATURE_SHOW_DESCRIPTION:        return true;
        case FEATURE_MOD_PURPOSE:             return defined('MOD_PURPOSE_INTERACTIVECONTENT')
            ? MOD_PURPOSE_INTERACTIVECONTENT : null;
        default:                              return null;
    }
}

/**
 * Register user preferences owned by the Lightbot activity module.
 *
 * Moodle ignores preferences submitted through core_user_update_user_preferences
 * unless the owning plugin registers them here.
 *
 * @return array Preference definitions keyed by preference name.
 */
function mod_lightbot_user_preferences(): array {
    return [
        'mod_lightbot_view' => [
            'type' => PARAM_ALPHA,
            'null' => NULL_NOT_ALLOWED,
            'default' => 'completion',
            'choices' => ['completion', 'mastery'],
            'permissioncallback' => [core_user::class, 'is_current_user'],
        ],
    ];
}

function lightbot_is_graded($lightbot) {
    return !isset($lightbot->gradingmetric) || $lightbot->gradingmetric !== 'notgraded';
}

function lightbot_get_coursemodule_info($coursemodule) {
    global $DB;

    $info = new cached_cm_info();
    $info->customdata['filtericon'] = false;

    $lightbot = $DB->get_record('lightbot', ['id' => $coursemodule->instance], 'id, name, intro, introformat');
    if (!$lightbot) {
        return $info;
    }

    $info->name = $lightbot->name;
    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('lightbot', $lightbot, $coursemodule->id, false);
    }

    return $info;
}

function lightbot_add_instance(stdClass $data, $mform = null) {
    global $DB;
    $data->timecreated = time();
    $data->timemodified = $data->timecreated;
    if (empty($data->gradingmetric)) {
        $data->gradingmetric = 'completion';
    }
    if (!isset($data->grademax)) {
        $data->grademax = 100;
    }
    $data->grademax = (int)$data->grademax;
    if ($data->grademax <= 0) {
        throw new moodle_exception('invalidgrademax', 'mod_lightbot');
    }
    $id = $DB->insert_record('lightbot', $data);
    $data->id = $id;
    lightbot_grade_item_update($data);
    return $id;
}

function lightbot_update_instance(stdClass $data, $mform = null) {
    global $DB;
    $data->id = $data->instance;
    $data->timemodified = time();
    if (empty($data->gradingmetric)) {
        $data->gradingmetric = 'completion';
    }
    if (!isset($data->grademax)) {
        $data->grademax = 100;
    }
    $data->grademax = (int)$data->grademax;
    if ($data->grademax <= 0) {
        throw new moodle_exception('invalidgrademax', 'mod_lightbot');
    }
    $token = 'config-event:' . bin2hex(random_bytes(16));
    $transaction = $DB->start_delegated_transaction();
    try {
        $DB->update_record('lightbot', $data);
        // Persist cursor zero in the same transaction as the configuration.
        // The external observer is the fast path, but process death between
        // commit and dispatch cannot now strand old grade metadata or values.
        lightbot_queue_activity_reconciliation(
            (int)$data->id,
            'regrade',
            (int)$data->course,
            $token,
            0,
            -1,
            60
        );
        $event = \mod_lightbot\event\grading_configuration_changed::create([
            'context' => context_course::instance((int)$data->course),
            'courseid' => (int)$data->course,
            'objectid' => (int)$data->id,
            'other' => ['reconciliationtoken' => $token],
        ]);
        $event->trigger();
        $transaction->allow_commit();
    } catch (\Throwable $e) {
        if (!$transaction->is_disposed()) {
            $transaction->rollback($e);
        }
        throw $e;
    }
    return true;
}

function lightbot_delete_instance($id) {
    global $DB;

    // The normal Moodle deletion path has no caller-owned transaction, so the
    // activity gate makes deletion linearizable with a progress commit. A
    // transaction-wrapped integration cannot safely wait on that gate while
    // holding database locks; queue an idempotent post-commit sweep instead.
    $hasoutertransaction = $DB->is_transaction_started();
    $activitylock = $hasoutertransaction
        ? null
        : lightbot_get_activity_mutation_lock((int)$id, 60);
    $transaction = $DB->start_delegated_transaction();
    try {
        $lightbot = $DB->get_record('lightbot', ['id' => $id]);
        if (!$lightbot) {
            $transaction->allow_commit();
            return false;
        }
        // Queue the idempotent sweep before deletion. The task insert and all
        // database removals commit atomically, closing the crash window between
        // an activity delete and orphan/grade cleanup.
        lightbot_queue_activity_reconciliation((int)$id, 'delete', (int)$lightbot->course);
        $DB->delete_records('lightbot_progress', ['lightbotid' => $id]);
        $DB->delete_records('lightbot', ['id' => $id]);
        lightbot_grade_item_delete($lightbot);
        $transaction->allow_commit();
    } catch (\Throwable $e) {
        if (!$transaction->is_disposed()) {
            $transaction->rollback($e);
        }
        throw $e;
    } finally {
        if ($activitylock) {
            $activitylock->release();
        }
    }
    return true;
}

/**
 * Compute a user's score (0–grademax) for a Lightbot instance under the configured metric.
 *
 * @param stdClass $lightbot
 * @param int $userid
 * @return float
 */
function lightbot_calculate_score($lightbot, $userid) {
    global $DB;
    if (!lightbot_is_graded($lightbot)) {
        return 0.0;
    }
    $rows = $DB->get_records('lightbot_progress', [
        'lightbotid' => $lightbot->id,
        'userid' => $userid,
        'generation' => (int)($lightbot->resetgeneration ?? 0),
    ], '', 'level, medal');
    if (!$rows) {
        return 0.0;
    }
    $completioncount = count($rows);
    $masterycount = 0;
    foreach ($rows as $r) {
        if ((int)$r->medal >= LIGHTBOT_MEDAL_GOLD) {
            $masterycount++;
        }
    }
    $grademax = (float)$lightbot->grademax;

    if ($lightbot->gradingmetric === 'mastery') {
        return ((float)$masterycount / LIGHTBOT_TOTAL_LEVELS) * $grademax;
    }
    if ($lightbot->gradingmetric === 'hybrid') {
        $completionratio = (float)$completioncount / LIGHTBOT_TOTAL_LEVELS;
        $masteryratio = (float)$masterycount / LIGHTBOT_TOTAL_LEVELS;
        return (($completionratio * 0.5) + ($masteryratio * 0.5)) * $grademax;
    }
    return ((float)$completioncount / LIGHTBOT_TOTAL_LEVELS) * $grademax;
}

require_once($CFG->libdir . '/gradelib.php');

/**
 * Decide whether a failed grade push is the expected result of a teacher lock.
 *
 * Normal progress updates deliberately preserve manual grade/item locks and
 * overrides. Restore and course reset use separate strict replacement paths.
 *
 * @param stdClass $lightbot
 * @param int $userid Optional target user.
 * @return bool
 */
function lightbot_grade_target_is_locked(stdClass $lightbot, int $userid = 0): bool {
    $item = grade_item::fetch([
        'courseid' => $lightbot->course,
        'itemtype' => 'mod',
        'itemmodule' => 'lightbot',
        'iteminstance' => $lightbot->id,
        'itemnumber' => 0,
    ]);
    if (!$item) {
        return false;
    }
    return $item->is_locked($userid > 0 ? $userid : null);
}

/**
 * Convert Moodle grade_update status codes into an explicit policy decision.
 *
 * @param int $status grade_update() status.
 * @param stdClass $lightbot
 * @param int $userid Optional target user.
 * @param bool $respectlocks Whether an intentional teacher lock is acceptable.
 */
function lightbot_require_grade_update_result(
    int $status,
    stdClass $lightbot,
    int $userid = 0,
    bool $respectlocks = true
): void {
    if ($status === GRADE_UPDATE_OK) {
        return;
    }
    if ($respectlocks && ($status === GRADE_UPDATE_ITEM_LOCKED
            || ($status === GRADE_UPDATE_FAILED
                && lightbot_grade_target_is_locked($lightbot, $userid)))) {
        // Teacher locks are authoritative during ordinary play/configuration.
        return;
    }
    throw new moodle_exception('gradeupdatefailed', 'mod_lightbot', '', (object)[
        'status' => $status,
        'lightbotid' => $lightbot->id,
        'userid' => $userid,
    ]);
}

function lightbot_grade_item_update($lightbot, $grades = null) {
    if (!lightbot_is_graded($lightbot)) {
        return lightbot_grade_item_delete($lightbot);
    }
    $params = [
        'itemname' => $lightbot->name,
        'gradetype' => GRADE_TYPE_VALUE,
        'grademax' => isset($lightbot->grademax) ? $lightbot->grademax : 100,
        'grademin' => 0,
    ];
    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }
    $status = grade_update('mod/lightbot', $lightbot->course, 'mod', 'lightbot',
        $lightbot->id, 0, $grades, $params);
    $userid = 0;
    if (is_array($grades) && count($grades) === 1) {
        $grade = reset($grades);
        $userid = (int)(is_object($grade) ? ($grade->userid ?? 0) : ($grade['userid'] ?? 0));
    }
    lightbot_require_grade_update_result($status, $lightbot, $userid, true);
    return $status;
}

function lightbot_grade_item_delete($lightbot) {
    global $DB;
    if (!isset($lightbot->course) || !isset($lightbot->id)) {
        return GRADE_UPDATE_OK;
    }
    if (!$DB->record_exists('grade_items', [
        'itemtype' => 'mod',
        'itemmodule' => 'lightbot',
        'iteminstance' => $lightbot->id,
        'itemnumber' => 0,
    ])) {
        return GRADE_UPDATE_OK;
    }
    $status = grade_update('mod/lightbot', $lightbot->course, 'mod', 'lightbot',
        $lightbot->id, 0, null, ['deleted' => 1]);
    lightbot_require_grade_update_result($status, $lightbot, 0, false);
    return $status;
}

/**
 * Queue or reschedule an idempotent lifecycle reconciliation.
 *
 * @param int $lightbotid
 * @param string $operation regrade, usergrade, reset, or delete
 * @param int $courseid Required for delete cleanup after the instance is gone.
 * @param string $token Lifecycle generation/signature used for safe task deduplication.
 * @param int $afteruserid Exclusive owner cursor for a regrade continuation.
 * @param int $resetgeneration Reset generation represented by a reset task.
 * @param int $delayseconds Minimum delay before this task is eligible to run.
 * @param int $userid Target user for a usergrade task.
 * @return int Database id of the queued or coalesced task.
 */
function lightbot_queue_activity_reconciliation(
    int $lightbotid,
    string $operation,
    int $courseid = 0,
    string $token = '',
    int $afteruserid = 0,
    int $resetgeneration = -1,
    int $delayseconds = 0,
    int $userid = 0
): int {
    $task = new \mod_lightbot\task\reconcile_activity();
    $task->set_custom_data([
        'lightbotid' => $lightbotid,
        'operation' => $operation,
        'courseid' => $courseid,
        'token' => $token,
        'afteruserid' => $afteruserid,
        'resetgeneration' => $resetgeneration,
        'userid' => $userid,
    ]);
    if ($delayseconds > 0) {
        $task->set_next_run_time(time() + $delayseconds);
    }
    // Unlike queue_adhoc_task(..., true), this treats an already queued
    // matching task as the durable success case instead of returning false.
    \core\task\manager::reschedule_or_queue_adhoc_task($task);
    $record = \core\task\manager::get_queued_adhoc_task_record($task, false);
    if (!$record) {
        throw new moodle_exception('reconciliationqueuefailed', 'mod_lightbot');
    }
    return (int)$record->id;
}

/**
 * Retire only the exact durable fallback represented by these task fields.
 *
 * @param int $lightbotid
 * @param string $operation
 * @param int $courseid
 * @param string $token
 * @param int $afteruserid
 * @param int $resetgeneration
 * @param int $userid
 * @param int $expectedtaskid Optional exact id returned when the task was queued.
 * @return bool Whether the matching task was deleted.
 */
function lightbot_retire_activity_reconciliation(
    int $lightbotid,
    string $operation,
    int $courseid = 0,
    string $token = '',
    int $afteruserid = 0,
    int $resetgeneration = -1,
    int $userid = 0,
    int $expectedtaskid = 0
): bool {
    $task = new \mod_lightbot\task\reconcile_activity();
    $task->set_custom_data([
        'lightbotid' => $lightbotid,
        'operation' => $operation,
        'courseid' => $courseid,
        'token' => $token,
        'afteruserid' => $afteruserid,
        'resetgeneration' => $resetgeneration,
        'userid' => $userid,
    ]);
    $record = \core\task\manager::get_queued_adhoc_task_record($task, false);
    if (!$record || ($expectedtaskid > 0 && (int)$record->id !== $expectedtaskid)) {
        return false;
    }
    \core\task\manager::delete_adhoc_task((int)$record->id);
    return true;
}

/**
 * Acquire the short activity mutation gate used by progress commits and the
 * post-commit course-reset sweep.
 *
 * This lock is deliberately released before a submission touches gradebook
 * rows, so reset callbacks running inside a core DB transaction cannot form a
 * DB-lock/advisory-lock cycle.
 *
 * @param int $lightbotid
 * @param int $timeout Seconds to wait for the gate.
 * @return \core\lock\lock
 */
function lightbot_get_activity_mutation_lock(int $lightbotid, int $timeout = 10): \core\lock\lock {
    $factory = \core\lock\lock_config::get_lock_factory('mod_lightbot_activity_mutation');
    $lock = $factory->get_lock((string)$lightbotid, $timeout, 3600);
    if (!$lock) {
        throw new moodle_exception('activitylocktimeout', 'mod_lightbot');
    }
    return $lock;
}

/**
 * Acquire the shared activity/user progress lock.
 *
 * Submissions and administrative regrades must use the same lock key so an
 * older batch calculation cannot overwrite a newer student grade.
 *
 * @param int $lightbotid
 * @param int $userid
 * @param int $timeout Seconds to wait for the user lock.
 * @return \core\lock\lock
 */
function lightbot_get_progress_lock(int $lightbotid, int $userid, int $timeout = 10): \core\lock\lock {
    $factory = \core\lock\lock_config::get_lock_factory('mod_lightbot_progress');
    $lock = $factory->get_lock($lightbotid . ':' . $userid, $timeout, 3600);
    if (!$lock) {
        throw new moodle_exception('progresslocktimeout', 'mod_lightbot');
    }
    return $lock;
}

/**
 * Return the grade-item configuration fields whose changes require a retry.
 *
 * @param stdClass $lightbot
 * @return string
 */
function lightbot_grade_configuration_signature(stdClass $lightbot): string {
    return json_encode([
        (int)$lightbot->id,
        (int)$lightbot->course,
        (string)$lightbot->name,
        (string)$lightbot->gradingmetric,
        (float)$lightbot->grademax,
        (int)($lightbot->resetgeneration ?? 0),
    ], JSON_UNESCAPED_SLASHES);
}

/**
 * Return the progress state that determines one user's raw grade.
 *
 * @param stdClass $lightbot
 * @param int $userid
 * @return string
 */
function lightbot_user_grade_state_signature(stdClass $lightbot, int $userid): string {
    global $DB;

    $hasprogress = $DB->record_exists('lightbot_progress', [
        'lightbotid' => $lightbot->id,
        'userid' => $userid,
        'generation' => (int)($lightbot->resetgeneration ?? 0),
    ]);
    $score = $hasprogress && lightbot_is_graded($lightbot)
        ? lightbot_calculate_score($lightbot, $userid)
        : null;
    return json_encode([$hasprogress, $score], JSON_UNESCAPED_SLASHES);
}

/**
 * Recalculate and push one user's grade without acquiring a lock.
 *
 * Callers must hold lightbot_get_progress_lock() for this activity/user. The
 * instance is reloaded after the lock is acquired so metric and grademax edits
 * cannot leave a stale grade behind.
 *
 * @param int $lightbotid
 * @param int $userid
 * @param bool $nullifnone
 */
function lightbot_update_user_grade_unlocked(int $lightbotid, int $userid, bool $nullifnone): void {
    global $DB;

    for ($attempt = 0; $attempt < LIGHTBOT_GRADE_SYNC_ATTEMPTS; $attempt++) {
        $lightbot = $DB->get_record('lightbot', ['id' => $lightbotid]);
        if (!$lightbot) {
            // A transaction-wrapped or concurrent activity deletion may leave
            // this just-committed row behind until its durable cleanup runs.
            $DB->delete_records('lightbot_progress', [
                'lightbotid' => $lightbotid,
                'userid' => $userid,
            ]);
            return;
        }
        $configsignature = lightbot_grade_configuration_signature($lightbot);
        $statesignature = lightbot_user_grade_state_signature($lightbot, $userid);

        if (!lightbot_is_graded($lightbot)) {
            lightbot_grade_item_delete($lightbot);
        } else {
            $hasprogress = $DB->record_exists('lightbot_progress', [
                'lightbotid' => $lightbot->id,
                'userid' => $userid,
                'generation' => (int)($lightbot->resetgeneration ?? 0),
            ]);
            $grade = (object)[
                'userid' => $userid,
                // NULL means "not graded" and actively clears a stale raw
                // grade. A real zero with progress remains a real grade.
                'rawgrade' => !$hasprogress && $nullifnone
                    ? null
                    : lightbot_calculate_score($lightbot, $userid),
            ];
            lightbot_grade_item_update($lightbot, [$userid => $grade]);
        }

        $current = $DB->get_record('lightbot', ['id' => $lightbotid]);
        if (!$current) {
            // The activity was deleted after the stale write. Remove any item
            // that grade_update may just have recreated from the old object.
            $DB->delete_records('lightbot_progress', [
                'lightbotid' => $lightbotid,
                'userid' => $userid,
            ]);
            lightbot_grade_item_delete($lightbot);
            return;
        }
        if ($configsignature === lightbot_grade_configuration_signature($current)
                && $statesignature === lightbot_user_grade_state_signature($current, $userid)) {
            return;
        }
    }

    throw new moodle_exception('gradesyncfailed', 'mod_lightbot');
}

/**
 * Reconcile grade-item existence and metadata with current configuration.
 *
 * @param int $lightbotid
 * @param stdClass|null $stale Cleanup metadata if the activity was deleted.
 * @param bool $reset Whether to clear every raw grade while synchronizing.
 */
function lightbot_sync_grade_item_unlocked(
    int $lightbotid,
    ?stdClass $stale = null,
    bool $reset = false
): void {
    global $DB;

    for ($attempt = 0; $attempt < LIGHTBOT_GRADE_SYNC_ATTEMPTS; $attempt++) {
        $lightbot = $DB->get_record('lightbot', ['id' => $lightbotid]);
        if (!$lightbot) {
            if ($stale) {
                lightbot_grade_item_delete($stale);
            }
            return;
        }
        $stale = $lightbot;
        $signature = lightbot_grade_configuration_signature($lightbot);
        lightbot_grade_item_update($lightbot, $reset ? 'reset' : null);

        $current = $DB->get_record('lightbot', ['id' => $lightbotid]);
        if (!$current) {
            lightbot_grade_item_delete($lightbot);
            return;
        }
        if ($signature === lightbot_grade_configuration_signature($current)) {
            return;
        }
    }

    throw new moodle_exception('gradesyncfailed', 'mod_lightbot');
}

/**
 * Return the next bounded union of progress and grade owners.
 *
 * Fetching one capped page from each sorted stream is sufficient to identify
 * the lowest capped page in their union. IDs discarded above that boundary
 * are fetched again from the next keyset cursor.
 *
 * @param stdClass $lightbot Current activity record.
 * @param int $afteruserid Exclusive user-id cursor.
 * @param int $limit Maximum union page size.
 * @return int[] Sorted unique user ids.
 */
function lightbot_get_grade_owner_batch(
    stdClass $lightbot,
    int $afteruserid,
    int $limit = LIGHTBOT_GRADE_OWNER_BATCH_SIZE
): array {
    global $DB;

    $progressuserids = $DB->get_fieldset_sql(
        "SELECT DISTINCT lp.userid
           FROM {lightbot_progress} lp
          WHERE lp.lightbotid = :lightbotid
            AND lp.generation = :generation
            AND lp.userid > :afteruserid
       ORDER BY lp.userid ASC",
        [
            'lightbotid' => $lightbot->id,
            'generation' => (int)($lightbot->resetgeneration ?? 0),
            'afteruserid' => $afteruserid,
        ],
        0,
        $limit
    );
    $gradeuserids = $DB->get_fieldset_sql(
        "SELECT DISTINCT gg.userid
           FROM {grade_grades} gg
           JOIN {grade_items} gi ON gi.id = gg.itemid
          WHERE gi.courseid = :courseid
            AND gi.itemtype = 'mod'
            AND gi.itemmodule = 'lightbot'
            AND gi.iteminstance = :iteminstance
            AND gi.itemnumber = 0
            AND gg.userid > :afteruserid
       ORDER BY gg.userid ASC",
        [
            'courseid' => $lightbot->course,
            'iteminstance' => $lightbot->id,
            'afteruserid' => $afteruserid,
        ],
        0,
        $limit
    );

    $userids = array_values(array_unique(array_map(
        'intval',
        array_merge($progressuserids, $gradeuserids)
    )));
    sort($userids, SORT_NUMERIC);
    return array_slice($userids, 0, $limit);
}

/**
 * Reconcile at most one bounded owner page.
 *
 * @param int $lightbotid
 * @param int $afteruserid Exclusive user-id cursor.
 * @param bool $nullifnone Clear stale raw grades for owners without progress.
 * @param int $locktimeout Seconds to wait for each user lock.
 * @param int $timebudgetseconds Approximate elapsed-time budget; zero is unlimited.
 * @return array{nextuserid:int,done:bool}
 */
function lightbot_update_grade_owner_batch(
    int $lightbotid,
    int $afteruserid = 0,
    bool $nullifnone = true,
    int $locktimeout = 10,
    int $timebudgetseconds = 0
): array {
    global $DB;

    $lightbot = $DB->get_record('lightbot', ['id' => $lightbotid], '*', MUST_EXIST);
    if (!lightbot_is_graded($lightbot)) {
        lightbot_sync_grade_item_unlocked($lightbotid);
        return ['nextuserid' => $afteruserid, 'done' => true];
    }

    $userids = lightbot_get_grade_owner_batch(
        $lightbot,
        $afteruserid,
        LIGHTBOT_GRADE_OWNER_BATCH_SIZE
    );
    $started = microtime(true);
    $processed = 0;
    $nextuserid = $afteruserid;
    foreach ($userids as $uid) {
        if ($processed > 0
                && $timebudgetseconds > 0
                && microtime(true) - $started >= $timebudgetseconds) {
            break;
        }
        $lock = lightbot_get_progress_lock($lightbotid, $uid, $locktimeout);
        try {
            lightbot_update_user_grade_unlocked($lightbotid, $uid, $nullifnone);
        } finally {
            $lock->release();
        }
        $nextuserid = $uid;
        $processed++;
    }

    // Each page reconciles item metadata, so a queued continuation is safe to
    // retry independently and a concurrent configuration edit converges.
    lightbot_sync_grade_item_unlocked($lightbotid);
    return [
        'nextuserid' => $nextuserid,
        // An exact-size final page schedules/executes one harmless empty page.
        'done' => $processed === count($userids)
            && count($userids) < LIGHTBOT_GRADE_OWNER_BATCH_SIZE,
    ];
}

/**
 * Recalculate Lightbot grades.
 *
 * @param stdClass $lightbot
 * @param int $userid Zero for a full refresh.
 * @param bool $nullifnone Clear stale grades when no progress remains.
 * @param bool $lockheld Whether the caller already holds the user lock. Only
 *     valid for a targeted refresh.
 * @param int $locktimeout Seconds to wait for each user lock.
 */
function lightbot_update_grades(
    $lightbot,
    $userid = 0,
    $nullifnone = true,
    $lockheld = false,
    $locktimeout = 10
): void {
    global $DB;

    $lightbot = $DB->get_record('lightbot', ['id' => $lightbot->id], '*', MUST_EXIST);

    if ($userid) {
        if ($lockheld) {
            lightbot_update_user_grade_unlocked(
                (int)$lightbot->id,
                (int)$userid,
                (bool)$nullifnone
            );
            return;
        }

        $lock = lightbot_get_progress_lock(
            (int)$lightbot->id,
            (int)$userid,
            (int)$locktimeout
        );
        try {
            lightbot_update_user_grade_unlocked(
                (int)$lightbot->id,
                (int)$userid,
                (bool)$nullifnone
            );
        } finally {
            $lock->release();
        }
        return;
    }

    if ($lockheld) {
        throw new coding_exception('A held Lightbot lock requires a target user');
    }

    // Full synchronous callers (restore, upgrade, explicit grade refresh) walk
    // the bounded primitive to completion. Lifecycle observers use one page
    // per invocation and persist continuations, avoiding an unbounded request.
    $afteruserid = 0;
    do {
        $batch = lightbot_update_grade_owner_batch(
            (int)$lightbot->id,
            $afteruserid,
            (bool)$nullifnone,
            (int)$locktimeout,
            0
        );
        $afteruserid = $batch['nextuserid'];
        if (function_exists('upgrade_set_timeout')) {
            upgrade_set_timeout(600);
        }
    } while (!$batch['done']);
}

/**
 * Strictly replace every grade with values derived from current progress.
 *
 * The ordinary grade-update path intentionally respects teacher locks. Data
 * repair and restore cannot do that: stale archived values must first be
 * removed, including overridden rows, and then recreated from authoritative
 * verifier-accepted progress. Upgrade migration preserves lock scheduling and
 * row lock state only after the rebuilt values are in place; restore discards
 * all archived locks and overrides.
 *
 * @param stdClass $lightbot Activity record.
 * @param bool $preservelocks Whether to restore item/row lock metadata after rebuilding.
 */
function lightbot_replace_grades_strict(stdClass $lightbot, bool $preservelocks = false): void {
    global $DB;

    $gradeitem = grade_item::fetch([
        'courseid' => $lightbot->course,
        'itemtype' => 'mod',
        'itemmodule' => 'lightbot',
        'iteminstance' => $lightbot->id,
        'itemnumber' => 0,
    ]);
    $itemlock = null;
    $rowlocks = [];
    if ($gradeitem) {
        if ($preservelocks) {
            $itemlock = [
                'locked' => (int)$gradeitem->locked,
                'locktime' => (int)$gradeitem->locktime,
            ];
            $existinggrades = $DB->get_records(
                'grade_grades',
                ['itemid' => $gradeitem->id],
                '',
                'id, userid, locked, locktime'
            );
            foreach ($existinggrades as $existinggrade) {
                $rowlocks[(int)$existinggrade->userid] = [
                    'locked' => (int)$existinggrade->locked,
                    'locktime' => (int)$existinggrade->locktime,
                ];
            }
        }

        // grade_item::set_locked(0) intentionally retains a future locktime.
        // Strict replacement must clear both fields explicitly before any
        // grade_update() or delete_all_grades() operation.
        $gradeitem->locked = 0;
        $gradeitem->locktime = 0;
        if (!$gradeitem->update('mod/lightbot')) {
            throw new moodle_exception('restoregradeunlockfailed', 'mod_lightbot');
        }
    }

    try {
        if ($gradeitem && !$gradeitem->delete_all_grades('mod/lightbot')) {
            throw new moodle_exception('restoregraderesetfailed', 'mod_lightbot');
        }
        lightbot_grade_item_update($lightbot);
        lightbot_update_grades($lightbot);
    } finally {
        if ($preservelocks && $itemlock !== null) {
            $currentitem = grade_item::fetch([
                'courseid' => $lightbot->course,
                'itemtype' => 'mod',
                'itemmodule' => 'lightbot',
                'iteminstance' => $lightbot->id,
                'itemnumber' => 0,
            ]);
            if ($currentitem) {
                // Restore only lock metadata for rows that still exist after
                // authoritative reconstruction. Deleted invalid owners do not
                // regain a grade merely because their legacy row was locked.
                foreach ($rowlocks as $userid => $lockstate) {
                    $currentgrade = grade_grade::fetch([
                        'itemid' => $currentitem->id,
                        'userid' => $userid,
                    ]);
                    if (!$currentgrade) {
                        continue;
                    }
                    $currentgrade->locked = $lockstate['locked'];
                    $currentgrade->locktime = $lockstate['locktime'];
                    if (!$currentgrade->update('mod/lightbot')) {
                        throw new moodle_exception('restoregradelockfailed', 'mod_lightbot');
                    }
                }
                $currentitem->locked = $itemlock['locked'];
                $currentitem->locktime = $itemlock['locktime'];
                if (!$currentitem->update('mod/lightbot')) {
                    throw new moodle_exception('restoregradelockfailed', 'mod_lightbot');
                }
            }
        }
    }
}

/**
 * Replace grades during a Moodle upgrade without invoking course caches.
 *
 * The public Gradebook API calls get_fast_modinfo() while checking locks. Core
 * deliberately forbids that cache access while upgrade.php is running, so the
 * destructive data migration has to use bounded direct DML. Only lock state is
 * retained; overrides and every other archived grade value are discarded.
 * This helper is upgrade-only. Runtime and restore callers must use
 * lightbot_replace_grades_strict() instead.
 *
 * @param stdClass $lightbot Activity record.
 */
function lightbot_replace_upgrade_grades(stdClass $lightbot): void {
    global $DB;

    $gradeitem = $DB->get_record('grade_items', [
        'courseid' => $lightbot->course,
        'itemtype' => 'mod',
        'itemmodule' => 'lightbot',
        'iteminstance' => $lightbot->id,
        'itemnumber' => 0,
    ]);

    if (!$gradeitem) {
        if (!lightbot_is_graded($lightbot)) {
            return;
        }
        throw new moodle_exception('upgradegradeitemmissing', 'mod_lightbot', '', $lightbot->name);
    }

    $itemlock = [
        'locked' => (int)$gradeitem->locked,
        'locktime' => (int)$gradeitem->locktime,
    ];
    $now = time();

    // Match grade_item::force_regrading() without instantiating grade objects,
    // whose update paths are unsafe during an active Moodle upgrade.
    $DB->set_field_select(
        'grade_items',
        'needsupdate',
        1,
        'courseid = :courseid AND (itemtype = :courseitemtype OR id = :itemid)',
        [
            'courseid' => $lightbot->course,
            'courseitemtype' => 'course',
            'itemid' => $gradeitem->id,
        ]
    );

    if (!lightbot_is_graded($lightbot)) {
        $DB->delete_records('grade_grades', ['itemid' => $gradeitem->id]);
        $DB->delete_records('grade_items', ['id' => $gradeitem->id]);
        return;
    }

    $DB->update_record('grade_items', (object)[
        'id' => $gradeitem->id,
        'itemname' => $lightbot->name,
        'gradetype' => GRADE_TYPE_VALUE,
        'grademax' => $lightbot->grademax,
        'grademin' => 0,
        'locked' => 0,
        'locktime' => 0,
        'needsupdate' => 1,
        'timemodified' => $now,
    ]);

    try {
        // Remove owners whose proof was rejected or belongs to an obsolete
        // reset generation. Valid owners retain their old row just long enough
        // for its lock state to be captured before the values are replaced.
        $DB->execute(
            "DELETE FROM {grade_grades}
                   WHERE itemid = :itemid
                     AND NOT EXISTS (
                         SELECT 1
                           FROM {lightbot_progress} lp
                          WHERE lp.lightbotid = :lightbotid
                            AND lp.generation = :generation
                            AND lp.userid = {grade_grades}.userid
                     )",
            [
                'itemid' => $gradeitem->id,
                'lightbotid' => $lightbot->id,
                'generation' => (int)($lightbot->resetgeneration ?? 0),
            ]
        );

        $lastuserid = 0;
        do {
            $userids = $DB->get_fieldset_sql(
                "SELECT DISTINCT userid
                   FROM {lightbot_progress}
                  WHERE lightbotid = :lightbotid
                    AND generation = :generation
                    AND userid > :lastuserid
               ORDER BY userid ASC",
                [
                    'lightbotid' => $lightbot->id,
                    'generation' => (int)($lightbot->resetgeneration ?? 0),
                    'lastuserid' => $lastuserid,
                ],
                0,
                LIGHTBOT_GRADE_OWNER_BATCH_SIZE
            );
            foreach ($userids as $userid) {
                $userid = (int)$userid;
                $lastuserid = $userid;
                $existinggrade = $DB->get_record('grade_grades', [
                    'itemid' => $gradeitem->id,
                    'userid' => $userid,
                ], 'id, locked, locktime');
                $score = lightbot_calculate_score($lightbot, $userid);
                $replacement = (object)[
                    'itemid' => $gradeitem->id,
                    'userid' => $userid,
                    'rawgrade' => $score,
                    'rawgrademax' => $lightbot->grademax,
                    'rawgrademin' => 0,
                    'rawscaleid' => null,
                    'usermodified' => null,
                    'finalgrade' => $score,
                    'hidden' => 0,
                    'locked' => $existinggrade ? (int)$existinggrade->locked : 0,
                    'locktime' => $existinggrade ? (int)$existinggrade->locktime : 0,
                    'exported' => 0,
                    'overridden' => 0,
                    'excluded' => 0,
                    'feedback' => null,
                    'feedbackformat' => 0,
                    'information' => null,
                    'informationformat' => 0,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    'aggregationstatus' => 'unknown',
                    'aggregationweight' => null,
                    'deductedmark' => 0,
                ];
                if ($existinggrade) {
                    $replacement->id = $existinggrade->id;
                    $DB->update_record('grade_grades', $replacement);
                } else {
                    $DB->insert_record('grade_grades', $replacement);
                }
            }
            if (function_exists('upgrade_set_timeout')) {
                upgrade_set_timeout(600);
            }
        } while ($userids);
    } finally {
        $DB->update_record('grade_items', (object)[
            'id' => $gradeitem->id,
            'locked' => $itemlock['locked'],
            'locktime' => $itemlock['locktime'],
            'timemodified' => time(),
        ]);
    }
}

/**
 * Replace core-restored grade rows with grades derived from verified programs.
 *
 * Moodle restores grades.xml before the activity after_restore hook. Lightbot
 * intentionally does not preserve archived manual overrides or locks: a grade
 * in the restored course must be reproducible from a program accepted by the
 * current server-side verifier.
 *
 * @param stdClass $lightbot Restored activity record.
 */
function lightbot_replace_restored_grades(stdClass $lightbot): void {
    lightbot_replace_grades_strict($lightbot, false);
}

/**
 * Add Lightbot progress deletion to the standard course reset form.
 *
 * @param MoodleQuickForm $mform
 */
function lightbot_reset_course_form_definition(&$mform): void {
    $mform->addElement('header', 'lightbotheader', get_string('modulenameplural', 'mod_lightbot'));
    $mform->addElement('advcheckbox', 'reset_lightbot', get_string('deleteallprogress', 'mod_lightbot'));
}

/**
 * Default Lightbot reset options.
 *
 * @param stdClass $course
 * @return array
 */
function lightbot_reset_course_form_defaults(stdClass $course): array {
    return ['reset_lightbot' => 1];
}

/**
 * Reset every Lightbot grade item in a course.
 *
 * @param int $courseid
 * @param string $type
 */
function lightbot_reset_gradebook(int $courseid, string $type = ''): void {
    global $DB;

    $lightbots = $DB->get_records('lightbot', ['course' => $courseid]);
    foreach ($lightbots as $lightbot) {
        $gradeitem = grade_item::fetch([
            'courseid' => $courseid,
            'itemtype' => 'mod',
            'itemmodule' => 'lightbot',
            'iteminstance' => $lightbot->id,
            'itemnumber' => 0,
        ]);
        if ($gradeitem) {
            // grade_update() refuses a locked item before handling its reset
            // flag. Core course reset bypasses that guard the same way so all
            // grades, including locked/overridden rows, are actually removed
            // while item metadata is preserved.
            $gradeitem->delete_all_grades('reset');
        }
    }
}

/**
 * Delete student progress during a standard course reset.
 *
 * @param stdClass $data
 * @return array
 */
function lightbot_reset_userdata(stdClass $data): array {
    global $DB;

    if (empty($data->reset_lightbot)) {
        return [];
    }

    $lightbots = $DB->get_records('lightbot', ['course' => $data->courseid], '', 'id');
    $transaction = $DB->start_delegated_transaction();
    try {
        foreach ($lightbots as $lightbot) {
            // The increment is the reset's durable linearization point. It is
            // committed atomically with removal of rows from older
            // generations, even when this callback is invoked outside the
            // normal transaction-wrapped course reset path.
            $DB->execute(
                'UPDATE {lightbot}
                    SET resetgeneration = resetgeneration + 1
                  WHERE id = :lightbotid',
                ['lightbotid' => $lightbot->id]
            );
            $generation = $DB->get_field(
                'lightbot',
                'resetgeneration',
                ['id' => $lightbot->id]
            );
            if ($generation === false) {
                // A concurrent standard deletion may win between the course
                // snapshot and this update. It has already removed the data
                // this reset would have fenced, so continue benignly.
                continue;
            }
            $generation = (int)$generation;
            $DB->delete_records_select(
                'lightbot_progress',
                'lightbotid = :lightbotid AND generation < :generation',
                ['lightbotid' => $lightbot->id, 'generation' => $generation]
            );
            lightbot_queue_activity_reconciliation(
                (int)$lightbot->id,
                'reset',
                (int)$data->courseid,
                'reset-generation:' . $generation,
                0,
                $generation,
                30
            );
        }
        if (empty($data->reset_gradebook_grades)) {
            // A targeted rawgrade=NULL update intentionally respects manual
            // locks/overrides. A course reset must remove those too, so use
            // Moodle's whole-item reset at the same transaction boundary as
            // the generation increment. The post-commit observer then
            // restores only legitimate new-generation submissions.
            lightbot_reset_gradebook((int)$data->courseid);
        }
        $transaction->allow_commit();
    } catch (\Throwable $e) {
        if (!$transaction->is_disposed()) {
            $transaction->rollback($e);
        }
        throw $e;
    }

    return [[
        'component' => get_string('modulenameplural', 'mod_lightbot'),
        'item' => get_string('deleteallprogress', 'mod_lightbot'),
        'error' => false,
    ]];
}
