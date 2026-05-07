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
            'medal'        => new external_value(PARAM_INT, 'Medal: 1=none 2=bronze 3=silver 4=gold'),
            'instructions' => new external_value(PARAM_INT, 'Instruction count', VALUE_DEFAULT, 0),
            'programjson'  => new external_value(PARAM_RAW, 'Serialized best program JSON', VALUE_DEFAULT, ''),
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

        $programinstructions = 0;
        $programjson = lightbot_normalize_program_json($params['programjson'], $programinstructions);
        if ($programjson !== '' && $programinstructions !== (int)$params['instructions']) {
            // Keep the progress attempt, but do not store a program that does not
            // match the claimed instruction count.
            $programjson = '';
        }

        // Server-side consistency check: derive the medal from the claimed
        // instruction count and trust THAT, not the client-supplied medal.
        // This blocks the trivial "POST medal:gold to all 16 levels" attack.
        // It does NOT block a determined cheater who reads the game source
        // and submits a valid (level, instructions) pair without playing.
        $plausiblecompletion = lightbot_is_plausible_completion($params['level'], $params['instructions']);
        $derivedmedal = lightbot_medal_for_instructions($params['level'], $params['instructions']);
        $effectivemedal = min($params['medal'], $derivedmedal);
        if (!$plausiblecompletion) {
            // Below the per-level optimum — impossible without forgery.
            // Still return current aggregate so the client can refresh.
            $effectivemedal = LIGHTBOT_MEDAL_NONE;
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

        $updated = false;
        $existing = $DB->get_record('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $USER->id,
            'level' => $params['level'],
        ]);

        $now = time();
        if (!$existing && $plausiblecompletion) {
            $row = (object)[
                'lightbotid' => $lightbot->id,
                'userid' => $USER->id,
                'level' => $params['level'],
                'medal' => $effectivemedal,
                'instructions' => $params['instructions'],
                'programjson' => $programjson,
                'timecompleted' => $now,
            ];
            $DB->insert_record('lightbot_progress', $row);
            $updated = true;
            $storedmedal = $effectivemedal;
        } else if ($existing && $plausiblecompletion) {
            $existinginstructions = (int)$existing->instructions;
            $existingprogramjson = isset($existing->programjson) ? trim((string)$existing->programjson) : '';
            $bettermedal = $effectivemedal > (int)$existing->medal;
            $bettercount = $effectivemedal === (int)$existing->medal
                && (int)$params['instructions'] > 0
                && ($existinginstructions === 0 || (int)$params['instructions'] < $existinginstructions);
            $fillsmissingprogram = $effectivemedal === (int)$existing->medal
                && (int)$params['instructions'] === $existinginstructions
                && $programjson !== ''
                && $existingprogramjson === '';

            if (!$bettermedal && !$bettercount && !$fillsmissingprogram) {
                $storedmedal = (int)$existing->medal;
            } else {
                $existing->medal = $effectivemedal;
                $existing->instructions = $params['instructions'];
                if ($bettermedal || $bettercount || $programjson !== '') {
                    $existing->programjson = $programjson;
                }
                $existing->timecompleted = $now;
                $DB->update_record('lightbot_progress', $existing);
                $updated = true;
                $storedmedal = $effectivemedal;
            }
        } else {
            $storedmedal = $existing ? (int)$existing->medal : LIGHTBOT_MEDAL_NONE;
        }

        if ($updated) {
            // Log completion event.
            $event = \mod_lightbot\event\level_completed::create([
                'context' => $context,
                'objectid' => $lightbot->id,
                'other' => [
                    'level' => $params['level'],
                    'medal' => $effectivemedal,
                    'instructions' => $params['instructions'],
                ],
            ]);
            $event->trigger();

            // Push grade.
            lightbot_update_grades($lightbot, $USER->id);
        }

        // Return aggregate progress for the client to refresh its sidebar.
        $rows = $DB->get_records('lightbot_progress', [
            'lightbotid' => $lightbot->id,
            'userid' => $USER->id,
        ], '', 'level, medal');
        $completion = 0;
        $mastery = 0;
        foreach ($rows as $r) {
            $completion++;
            if ((int)$r->medal >= LIGHTBOT_MEDAL_GOLD) $mastery++;
        }

        return [
            'updated' => $updated,
            'medal' => $storedmedal,
            'completion' => $completion,
            'mastery' => $mastery,
            'total' => LIGHTBOT_TOTAL_LEVELS,
            'score' => lightbot_calculate_score($lightbot, $USER->id),
            'metric' => $lightbot->gradingmetric,
        ];
    }
}
