<?php
namespace mod_lightbot\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/externallib.php');
require_once($CFG->dirroot . '/mod/lightbot/lib.php');

use external_api;
use external_function_parameters;
use external_single_structure;
use external_value;
use context_module;

class record_progress extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid'         => new external_value(PARAM_INT, 'Course module id'),
            'level'        => new external_value(PARAM_INT, 'Level number (0-based)'),
            'medal'        => new external_value(PARAM_INT, 'Legacy client medal (ignored by server verification)'),
            'instructions' => new external_value(PARAM_INT, 'Legacy client instruction count (ignored by server verification)', VALUE_DEFAULT, 0),
            'programjson'  => new external_value(PARAM_RAW, 'Canonical v1 program JSON to verify', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute_returns() {
        return new external_single_structure([
            'updated'    => new external_value(PARAM_BOOL, 'Whether stored progress changed'),
            'medal'      => new external_value(PARAM_INT, 'Stored medal after this call'),
            'completion' => new external_value(PARAM_INT, 'Completed levels'),
            'mastery'    => new external_value(PARAM_INT, 'Levels with gold'),
            'total'      => new external_value(PARAM_INT, 'Total level count'),
            'score'      => new external_value(PARAM_FLOAT, 'Computed gradebook score for the active metric; 0 when not graded'),
            'metric'     => new external_value(PARAM_ALPHA, 'Active grading metric'),
        ]);
    }

    public static function execute($cmid, $level, $medal, $instructions = 0, $programjson = '') {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'level' => $level,
            'medal' => $medal,
            'instructions' => $instructions,
            'programjson' => $programjson,
        ]);

        if ($params['level'] < 0 || $params['level'] >= LIGHTBOT_TOTAL_LEVELS) {
            throw new \invalid_parameter_exception('level out of range');
        }
        if ($params['medal'] < LIGHTBOT_MEDAL_NONE || $params['medal'] > LIGHTBOT_MEDAL_GOLD) {
            throw new \invalid_parameter_exception('medal out of range');
        }
        if ($params['instructions'] < 0 || $params['instructions'] > 1000) {
            throw new \invalid_parameter_exception('instructions out of range');
        }

        $cm = get_coursemodule_from_id('lightbot', $params['cmid'], 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        // Match the gating in view.php: enforces course/activity visibility,
        // availability restrictions, and group access for the calling user.
        require_login($course, false, $cm);
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/lightbot:submit', $context);

        $lightbot = $DB->get_record('lightbot', ['id' => $cm->instance], '*', MUST_EXIST);

        // The legacy medal and instruction-count parameters are retained for
        // cached clients, but neither is trusted. The server executes the
        // canonical submitted program against its own copy of the level.
        $verified = \mod_lightbot\local\program_verifier::verify(
            $params['level'],
            $params['programjson']
        );

        // The post-commit targeted regrade below relies on allow_commit()
        // being the outermost transaction. Normal AJAX/webservice dispatch is
        // not transaction-wrapped; fail explicitly for unsupported embedded
        // callers instead of risking a DB-lock/advisory-lock inversion.
        if ($DB->is_transaction_started()) {
            throw new \moodle_exception('progressoutertransaction', 'mod_lightbot');
        }

        // Briefly gate the progress commit against the post-commit course-reset
        // sweep, then retain the per-user lock through the grade push. The
        // activity gate is released before touching gradebook rows, avoiding a
        // DB-lock/advisory-lock cycle with Moodle's reset transaction.
        $activitylock = lightbot_get_activity_mutation_lock((int)$lightbot->id);
        $reconciliationtaskid = 0;
        try {
            $lock = lightbot_get_progress_lock((int)$lightbot->id, (int)$USER->id);
        } catch (\Throwable $e) {
            $activitylock->release();
            throw $e;
        }

        try {
            try {
                $transaction = $DB->start_delegated_transaction();
                try {
                    $lightbot = $DB->get_record('lightbot', ['id' => $cm->instance], '*', MUST_EXIST);
                    $generation = (int)($lightbot->resetgeneration ?? 0);
                    $updated = false;
                    $existing = $DB->get_record('lightbot_progress', [
                        'lightbotid' => $lightbot->id,
                        'userid' => $USER->id,
                        'level' => $params['level'],
                    ]);
                    $now = time();

                    if (!$existing) {
                        $DB->insert_record('lightbot_progress', (object)[
                            'lightbotid' => $lightbot->id,
                            'userid' => $USER->id,
                            'generation' => $generation,
                            'level' => $params['level'],
                            'medal' => $verified['medal'],
                            'instructions' => $verified['instructions'],
                            'programjson' => $verified['programjson'],
                            'timecompleted' => $now,
                        ]);
                        $updated = true;
                        $storedmedal = $verified['medal'];
                    } else {
                        $existinggeneration = (int)($existing->generation ?? 0);
                        $existinginstructions = (int)$existing->instructions;
                        $existingprogramjson = trim((string)$existing->programjson);
                        $bettermedal = $verified['medal'] > (int)$existing->medal;
                        $bettercount = $verified['medal'] === (int)$existing->medal
                            && ($existinginstructions === 0
                                || $verified['instructions'] < $existinginstructions);
                        $fillsmissingprogram = $verified['medal'] === (int)$existing->medal
                            && $verified['instructions'] === $existinginstructions
                            && $existingprogramjson === '';

                        // The unique key intentionally remains one row per
                        // user/level. A deferred reset sweep may leave an old
                        // generation occupying that key, so a first attempt
                        // after reset replaces it unconditionally.
                        if ($existinggeneration !== $generation
                                || $bettermedal || $bettercount || $fillsmissingprogram) {
                            $existing->generation = $generation;
                            $existing->medal = $verified['medal'];
                            $existing->instructions = $verified['instructions'];
                            $existing->programjson = $verified['programjson'];
                            $existing->timecompleted = $now;
                            $DB->update_record('lightbot_progress', $existing);
                            $updated = true;
                            $storedmedal = $verified['medal'];
                        } else {
                            $storedmedal = (int)$existing->medal;
                        }
                    }

                    if ($updated) {
                        $event = \mod_lightbot\event\level_completed::create([
                            'context' => $context,
                            'objectid' => $lightbot->id,
                            'other' => [
                                'level' => $params['level'],
                                'medal' => $verified['medal'],
                                'instructions' => $verified['instructions'],
                            ],
                        ]);
                        $event->trigger();

                        // Persist the recovery task in the same transaction as
                        // progress. The synchronous push below remains the fast
                        // path; if PHP dies after commit, cron still converges
                        // this exact user/activity grade from authoritative rows.
                        // A stable per-user customdata record bounds queue
                        // cardinality. The task reads authoritative current
                        // progress, so it does not need one token per program.
                        $reconciliationtaskid = lightbot_queue_activity_reconciliation(
                            (int)$lightbot->id,
                            'usergrade',
                            (int)$lightbot->course,
                            '',
                            0,
                            -1,
                            60,
                            (int)$USER->id
                        );
                    }

                    $transaction->allow_commit();
                } catch (\Throwable $e) {
                    if (!$transaction->is_disposed()) {
                        $transaction->rollback($e);
                    }
                    throw $e;
                }
            } finally {
                $activitylock->release();
                $activitylock = null;
            }

            // Regrade only after progress is committed. Keep the user lock so
            // an administrative full regrade cannot overwrite this push with
            // a stale aggregate, and reload configuration inside the helper.
            lightbot_update_grades($lightbot, $USER->id, true, true);
            if ($reconciliationtaskid > 0) {
                // The per-user progress lock is still held, so no newer task
                // for this activity/user can be enqueued before this exact
                // delayed fallback is retired.
                lightbot_retire_activity_reconciliation(
                    (int)$lightbot->id,
                    'usergrade',
                    (int)$lightbot->course,
                    '',
                    0,
                    -1,
                    (int)$USER->id,
                    $reconciliationtaskid
                );
            }
            $lightbot = $DB->get_record('lightbot', ['id' => $cm->instance], '*', MUST_EXIST);
            $generation = (int)($lightbot->resetgeneration ?? 0);
            $rows = $DB->get_records('lightbot_progress', [
                'lightbotid' => $lightbot->id,
                'userid' => $USER->id,
                'generation' => $generation,
            ], '', 'level, medal');
            $currentlevel = $DB->get_record('lightbot_progress', [
                'lightbotid' => $lightbot->id,
                'userid' => $USER->id,
                'generation' => $generation,
                'level' => $params['level'],
            ], 'id, medal');
            $storedmedal = $currentlevel
                ? (int)$currentlevel->medal
                : LIGHTBOT_MEDAL_NONE;
            $completion = count($rows);
            $mastery = 0;
            foreach ($rows as $row) {
                if ((int)$row->medal >= LIGHTBOT_MEDAL_GOLD) {
                    $mastery++;
                }
            }

            $result = [
                'updated' => $updated,
                'medal' => $storedmedal,
                'completion' => $completion,
                'mastery' => $mastery,
                'total' => LIGHTBOT_TOTAL_LEVELS,
                'score' => lightbot_calculate_score($lightbot, $USER->id),
                'metric' => $lightbot->gradingmetric,
            ];
        } finally {
            if ($activitylock) {
                $activitylock->release();
            }
            $lock->release();
        }

        return $result;
    }
}
