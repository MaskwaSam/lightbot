<?php
defined('MOODLE_INTERNAL') || die();

const LIGHTBOT_TOTAL_LEVELS = 16;

const LIGHTBOT_MEDAL_NONE = 1;
const LIGHTBOT_MEDAL_BRONZE = 2;
const LIGHTBOT_MEDAL_SILVER = 3;
const LIGHTBOT_MEDAL_GOLD = 4;

// Mirror of per-level instruction-count thresholds in
// Lightbot/src/lightbot/lightbot.model.map.js. Used for consistency-checking
// inbound progress submissions: a claimed medal must be reachable with the
// claimed instruction count for the given level. This raises the bar for
// trivial gradebook tampering; a determined cheater who reads the game source
// can still forge a valid pair, so do not treat this as cryptographic proof.
function lightbot_level_thresholds() {
    return [
        ['gold' => 3,  'silver' => 4,  'bronze' => 5],
        ['gold' => 5,  'silver' => 7,  'bronze' => 11],
        ['gold' => 6,  'silver' => 8,  'bronze' => 11],
        ['gold' => 4,  'silver' => 5,  'bronze' => 6],
        ['gold' => 7,  'silver' => 8,  'bronze' => 11],
        ['gold' => 7,  'silver' => 10, 'bronze' => 13],
        ['gold' => 10, 'silver' => 17, 'bronze' => 22],
        ['gold' => 16, 'silver' => 25, 'bronze' => 26],
        ['gold' => 3,  'silver' => 14, 'bronze' => 15],
        ['gold' => 3,  'silver' => 7,  'bronze' => 13],
        ['gold' => 7,  'silver' => 9,  'bronze' => 11],
        ['gold' => 13, 'silver' => 33, 'bronze' => 104],
        ['gold' => 11, 'silver' => 29, 'bronze' => 29],
        ['gold' => 7,  'silver' => 24, 'bronze' => 28],
        ['gold' => 13, 'silver' => 16, 'bronze' => 26],
        ['gold' => 10, 'silver' => 32, 'bronze' => 43],
    ];
}

/**
 * Compute the best medal achievable at $level with $instructions count.
 * Mirrors `awardMedal` in lightbot.model.medals.js but ALSO enforces a lower
 * bound: the gold threshold equals the per-level optimal solution, so any
 * submission below it is physically impossible and is rejected.
 *
 * Without the lower bound, a forged submission of `instructions=1` would
 * derive GOLD for every level, since the game's thresholds are only upper
 * bounds (≤ gold ⇒ gold).
 */
function lightbot_medal_for_instructions($level, $instructions) {
    $thresholds = lightbot_level_thresholds();
    if (!isset($thresholds[$level]) || $instructions <= 0) {
        return LIGHTBOT_MEDAL_NONE;
    }
    $t = $thresholds[$level];
    if ($instructions < $t['gold']) {
        // Below the per-level optimum — impossible without forgery.
        return LIGHTBOT_MEDAL_NONE;
    }
    if ($instructions <= $t['gold'])   return LIGHTBOT_MEDAL_GOLD;
    if ($instructions <= $t['silver']) return LIGHTBOT_MEDAL_SILVER;
    if ($instructions <= $t['bronze']) return LIGHTBOT_MEDAL_BRONZE;
    return LIGHTBOT_MEDAL_NONE;
}

function lightbot_is_plausible_completion($level, $instructions) {
    $thresholds = lightbot_level_thresholds();
    if (!isset($thresholds[$level]) || $instructions <= 0) {
        return false;
    }
    return $instructions >= $thresholds[$level]['gold'];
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
    if (empty($data->grademax)) {
        $data->grademax = 100;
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
    if (empty($data->grademax)) {
        $data->grademax = 100;
    }
    $DB->update_record('lightbot', $data);
    lightbot_grade_item_update($data);
    lightbot_update_grades($data);
    return true;
}

function lightbot_delete_instance($id) {
    global $DB;
    $lightbot = $DB->get_record('lightbot', ['id' => $id]);
    if (!$lightbot) {
        return false;
    }
    $DB->delete_records('lightbot_progress', ['lightbotid' => $id]);
    $DB->delete_records('lightbot', ['id' => $id]);
    lightbot_grade_item_delete($lightbot);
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
    return grade_update('mod/lightbot', $lightbot->course, 'mod', 'lightbot',
        $lightbot->id, 0, $grades, $params);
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
    return grade_update('mod/lightbot', $lightbot->course, 'mod', 'lightbot',
        $lightbot->id, 0, null, ['deleted' => 1]);
}

function lightbot_update_grades($lightbot, $userid = 0, $nullifnone = true) {
    global $DB;
    if (!isset($lightbot->course)) {
        $lightbot = $DB->get_record('lightbot', ['id' => $lightbot->id], '*', MUST_EXIST);
    }
    if (!lightbot_is_graded($lightbot)) {
        lightbot_grade_item_delete($lightbot);
        return;
    }
    if ($userid) {
        $userids = [$userid];
    } else {
        $cm = get_coursemodule_from_instance('lightbot', $lightbot->id, $lightbot->course);
        $context = context_module::instance($cm->id);
        $users = get_enrolled_users($context, 'mod/lightbot:submit', 0, 'u.id', null, 0, 0, true);
        $userids = array_keys($users);
    }
    $grades = [];
    foreach ($userids as $uid) {
        $score = lightbot_calculate_score($lightbot, $uid);
        if ($score == 0 && $nullifnone) {
            // Only push a zero if a row exists; otherwise leave gradebook null.
            $exists = $DB->record_exists('lightbot_progress', ['lightbotid' => $lightbot->id, 'userid' => $uid]);
            if (!$exists) {
                continue;
            }
        }
        $grades[$uid] = (object)[
            'userid' => $uid,
            'rawgrade' => $score,
        ];
    }
    if ($grades) {
        lightbot_grade_item_update($lightbot, $grades);
    } else {
        lightbot_grade_item_update($lightbot);
    }
}
