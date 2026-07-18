<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/completionlib.php');

$id = required_param('id', PARAM_INT); // Course module ID.
$reviewuserid = optional_param('reviewuserid', 0, PARAM_INT);
$reviewlevel = optional_param('reviewlevel', -1, PARAM_INT);

$cm = get_coursemodule_from_id('lightbot', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$lightbot = $DB->get_record('lightbot', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/lightbot:view', $context);

$reviewmode = $reviewuserid > 0 || $reviewlevel >= 0;
$reviewuser = null;
$reviewrow = null;
$reviewprogram = [];
if ($reviewmode) {
    require_capability('mod/lightbot:viewreport', $context);
    if ($reviewuserid <= 0 || $reviewlevel < 0 || $reviewlevel >= LIGHTBOT_TOTAL_LEVELS) {
        throw new moodle_exception('invalidreviewtarget', 'mod_lightbot');
    }
    $reviewuser = $DB->get_record(
        'user',
        ['id' => $reviewuserid],
        'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename, email, deleted, suspended'
    );
    if (!\mod_lightbot\local\report_repository::is_reviewable_user($context, $reviewuser)) {
        // Match the report's active-enrolment/capability boundary and use one
        // error for missing or unauthorized IDs to avoid global-user probing.
        throw new moodle_exception('invalidreviewtarget', 'mod_lightbot');
    }
    $reviewrow = $DB->get_record('lightbot_progress', [
        'lightbotid' => $lightbot->id,
        'userid' => $reviewuserid,
        'generation' => (int)($lightbot->resetgeneration ?? 0),
        'level' => $reviewlevel,
    ], 'id, userid, level, medal, instructions, programjson, timecompleted');
    if ($reviewrow && !empty($reviewrow->programjson)) {
        $reviewprogram = lightbot_program_payload_from_json($reviewrow->programjson);
    }
}

// Mark view in completion if enabled.
$completion = new completion_info($course);
$completion->set_module_viewed($cm);

$pageparams = ['id' => $cm->id];
if ($reviewmode) {
    $pageparams['reviewuserid'] = $reviewuserid;
    $pageparams['reviewlevel'] = $reviewlevel;
}
$PAGE->set_url('/mod/lightbot/view.php', $pageparams);
$PAGE->set_title(format_string($lightbot->name) . ($reviewmode ? ' — ' . get_string('review_page_title', 'mod_lightbot') : ''));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->set_activity_record($lightbot);

// Build progress map for restore.
$rows = $DB->get_records('lightbot_progress', [
    'lightbotid' => $lightbot->id,
    'userid' => $USER->id,
    'generation' => (int)($lightbot->resetgeneration ?? 0),
], '', 'level, medal');
$medalmap = new stdClass();
$completioncount = 0;
$masterycount = 0;
foreach ($rows as $r) {
    $level = (int)$r->level;
    $medalmap->{$level} = (int)$r->medal;
    $completioncount++;
    if ((int)$r->medal >= LIGHTBOT_MEDAL_GOLD) $masterycount++;
}

$prefview = get_user_preferences('mod_lightbot_view', 'completion');
$canviewreport = has_capability('mod/lightbot:viewreport', $context);

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($lightbot->name));
if (!empty($lightbot->intro)) {
    echo $OUTPUT->box(format_module_intro('lightbot', $lightbot, $cm->id), 'generalbox', 'intro');
}
if ($reviewmode) {
    $backurl = new moodle_url('/mod/lightbot/report.php', ['id' => $cm->id]);
    $studentname = fullname($reviewuser);
    $details = (object)[
        'student' => $studentname,
        'level' => $reviewlevel,
        'instructions' => $reviewrow ? (int)$reviewrow->instructions : 0,
    ];
    echo html_writer::div(
        html_writer::tag('strong', s(get_string('review_page_title', 'mod_lightbot'))) . ': '
        . s(get_string('review_scratch_notice', 'mod_lightbot', $details)) . ' '
        . html_writer::link($backurl, s(get_string('review_back_to_report', 'mod_lightbot'))),
        'alert alert-info',
        ['style' => 'margin-bottom:1rem;']
    );
    if (!$reviewrow || !$reviewprogram) {
        echo $OUTPUT->notification(get_string('review_no_saved_program', 'mod_lightbot'), 'warning');
    }
}

// Layout: sidebar + iframe.
echo html_writer::start_div('lightbot-wrapper', ['style' => 'display:flex;gap:1rem;align-items:flex-start;flex-wrap:wrap;']);

// Sidebar.
echo html_writer::start_div('lightbot-sidebar', [
    'style' => 'flex:0 0 240px;padding:1rem;border:1px solid var(--border-color,#ddd);border-radius:.5rem;',
]);
$progressheading = html_writer::span(
    s(get_string($prefview === 'mastery' ? 'progress_mastery' : 'progress_completion', 'mod_lightbot')),
    'lightbot-progress-heading'
);
echo html_writer::tag('h4', s(get_string('pluginname', 'mod_lightbot')) . ' — ' . $progressheading);
echo html_writer::div('', 'lightbot-progress-display', [
    'data-completion' => $completioncount,
    'data-mastery' => $masterycount,
    'data-total' => LIGHTBOT_TOTAL_LEVELS,
    'data-view' => $prefview,
    'style' => 'font-size:2rem;font-weight:bold;margin:.5rem 0;',
]);
echo html_writer::div('', 'lightbot-progress-detail', [
    'style' => 'color:#666;margin-bottom:.75rem;',
]);
echo html_writer::tag('button',
    s(get_string($prefview === 'mastery' ? 'progress_show_completion' : 'progress_show_mastery', 'mod_lightbot')),
    ['type' => 'button', 'class' => 'btn btn-secondary lightbot-toggle-view', 'data-cmid' => $cm->id]);
if ($canviewreport) {
    $reporturl = new moodle_url('/mod/lightbot/report.php', ['id' => $cm->id]);
    echo html_writer::tag('div',
        html_writer::link($reporturl, s(get_string('view_report', 'mod_lightbot')), ['class' => 'btn btn-link']),
        ['style' => 'margin-top:.5rem;']);
}
echo html_writer::end_div();

// Game iframe. Opaque, Moodle-session-scoped tokens partition sessionStorage
// without exposing predictable user/activity identifiers to the game. A new
// login receives a different owner token, which makes the game clear drafts
// left by the previous owner in the same browser tab.
if (empty($SESSION->mod_lightbot_storage_seed)) {
    $SESSION->mod_lightbot_storage_seed = random_string(64);
}
$storageseed = $SESSION->mod_lightbot_storage_seed;
$storageowner = hash_hmac('sha256', 'owner:' . (int)$USER->id, $storageseed);
if ($reviewmode) {
    $scopematerial = 'review:' . (int)$cm->id . ':' . (int)$reviewuserid . ':' . (int)$reviewlevel;
} else {
    $scopematerial = 'play:' . (int)$cm->id;
}
$storagescope = hash_hmac('sha256', $scopematerial, $storageseed);

$gameurl = new moodle_url('/mod/lightbot/game/index.html');
if ($reviewmode) {
    $iframesrc = $gameurl->out(false) . '#/level/' . (int)$reviewlevel
        . '&owner=' . $storageowner . '&scope=' . $storagescope;
} else {
    $iframesrc = $gameurl->out(false) . '#owner=' . $storageowner . '&scope=' . $storagescope;
}
echo html_writer::start_div('lightbot-game', ['style' => 'flex:1 1 720px;min-width:600px;']);
echo html_writer::start_div('lightbot-game-frame', [
    'style' => 'background:#000;border-radius:.5rem;overflow:hidden;position:relative;',
]);
echo html_writer::tag('button',
    html_writer::tag('i', '', ['class' => 'icon fa fa-expand fa-fw', 'aria-hidden' => 'true']),
    [
        'type' => 'button',
        'class' => 'btn btn-secondary btn-sm lightbot-fullscreen',
        'data-fullscreen-label' => get_string('fullscreen', 'mod_lightbot'),
        'data-exit-fullscreen-label' => get_string('exitfullscreen', 'mod_lightbot'),
        'aria-label' => get_string('fullscreen', 'mod_lightbot'),
        'aria-pressed' => 'false',
        'title' => get_string('fullscreen', 'mod_lightbot'),
        'style' => 'position:absolute;top:.75rem;right:.75rem;z-index:2;opacity:.9;',
    ]
);
echo html_writer::tag('iframe', '', [
    'id' => 'lightbot-iframe',
    'src' => $iframesrc,
    'style' => 'width:100%;height:740px;border:0;display:block;',
    'title' => format_string($lightbot->name),
    'allow' => 'autoplay; fullscreen',
]);
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::end_div();

echo html_writer::tag('style',
    '.lightbot-game-frame:fullscreen{width:100vw;height:100vh;background:#000;border-radius:0;}'
    . '.lightbot-game-frame:fullscreen iframe{width:100%!important;height:100%!important;}'
    . '.lightbot-game-frame:-webkit-full-screen{width:100vw;height:100vh;background:#000;border-radius:0;}'
    . '.lightbot-game-frame:-webkit-full-screen iframe{width:100%!important;height:100%!important;}'
);

// Bootstrap data for the AMD bridge.
$initdata = [
    'cmid' => (int)$cm->id,
    'storageOwner' => $storageowner,
    'medals' => $medalmap,
    'completion' => $completioncount,
    'mastery' => $masterycount,
    'total' => LIGHTBOT_TOTAL_LEVELS,
    'view' => $prefview,
    'metric' => $lightbot->gradingmetric,
    'reviewMode' => $reviewmode,
    'reviewSolution' => $reviewmode ? [
        'level' => (int)$reviewlevel,
        'program' => $reviewprogram,
        'student' => fullname($reviewuser),
        'instructions' => $reviewrow ? (int)$reviewrow->instructions : 0,
    ] : null,
    'strings' => [
        'showCompletion' => get_string('progress_show_completion', 'mod_lightbot'),
        'showMastery' => get_string('progress_show_mastery', 'mod_lightbot'),
        'progressCompletion' => get_string('progress_completion', 'mod_lightbot'),
        'progressMastery' => get_string('progress_mastery', 'mod_lightbot'),
        'preferenceSaveFailed' => get_string('preference_save_failed', 'mod_lightbot'),
        'levelsCompleted' => get_string('levels_completed', 'mod_lightbot',
            (object)['done' => '__DONE__', 'total' => '__TOTAL__']),
    ],
];

$PAGE->requires->js_call_amd('mod_lightbot/bridge', 'init', [$initdata]);
$PAGE->requires->js_call_amd('mod_lightbot/view_toggle', 'init', [$initdata]);
$PAGE->requires->js_call_amd('mod_lightbot/fullscreen', 'init');

echo $OUTPUT->footer();
