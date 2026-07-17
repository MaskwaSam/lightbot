<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT); // Course module ID.
$activeonly = optional_param('activeonly', 0, PARAM_BOOL);
$page = max(0, optional_param('page', 0, PARAM_INT));
$perpage = 50;

$cm = get_coursemodule_from_id('lightbot', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$lightbot = $DB->get_record('lightbot', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/lightbot:viewreport', $context);

$pageparams = ['id' => $cm->id];
if ($activeonly) {
    $pageparams['activeonly'] = 1;
}
if ($page > 0) {
    $pageparams['page'] = $page;
}
$PAGE->set_url('/mod/lightbot/report.php', $pageparams);
$PAGE->set_title(format_string($lightbot->name) . ' — ' . get_string('report_title', 'mod_lightbot'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

$userpage = \mod_lightbot\local\report_repository::get_user_page(
    $context,
    $lightbot,
    (bool)$activeonly,
    $page,
    $perpage
);
$totalusers = $userpage['total'];
$page = $userpage['page'];
$users = $userpage['users'];

// Fetch only the 50 visible users' compact progress rows. Saved program JSON
// is loaded exclusively by the authorized review page, never by this grid.
if ($users) {
    list($insql, $inparams) = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'pageuser');
    $inparams['lightbotid'] = $lightbot->id;
    $inparams['generation'] = (int)($lightbot->resetgeneration ?? 0);
    $rows = $DB->get_records_select(
        'lightbot_progress',
        "lightbotid = :lightbotid AND generation = :generation AND userid {$insql}",
        $inparams,
        '',
        'id, userid, level, medal, instructions, timecompleted'
    );
} else {
    $rows = [];
}

// progress[userid][level] = (object){medal, instructions, timecompleted}
$progress = [];
$lastactivity = [];
foreach ($rows as $r) {
    $progress[$r->userid][$r->level] = $r;
    if (!isset($lastactivity[$r->userid]) || $r->timecompleted > $lastactivity[$r->userid]) {
        $lastactivity[$r->userid] = $r->timecompleted;
    }
}

// Aggregate the class summary in SQL across the full filtered enrolment set,
// independently of the current grid page.
$summary = \mod_lightbot\local\report_repository::get_summary($context, $lightbot);

$medalclass = [
    LIGHTBOT_MEDAL_NONE => ['C', '#bae6fd', get_string('medal_completed_no_medal', 'mod_lightbot'), '#075985'],
    LIGHTBOT_MEDAL_BRONZE => ['B', '#cd7f32', get_string('medal_bronze', 'mod_lightbot')],
    LIGHTBOT_MEDAL_SILVER => ['S', '#9ca3af', get_string('medal_silver', 'mod_lightbot')],
    LIGHTBOT_MEDAL_GOLD => ['G', '#f5c518', get_string('medal_gold', 'mod_lightbot')],
];

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($lightbot->name) . ' — ' . get_string('report_title', 'mod_lightbot'));

echo html_writer::div(
    html_writer::link(new moodle_url('/mod/lightbot/report.php', ['id' => $cm->id]),
        get_string('report_filter_all', 'mod_lightbot'),
        ['class' => 'btn ' . ($activeonly ? 'btn-secondary' : 'btn-primary')])
    . ' '
    . html_writer::link(new moodle_url('/mod/lightbot/report.php', ['id' => $cm->id, 'activeonly' => 1]),
        get_string('report_filter_active', 'mod_lightbot'),
        ['class' => 'btn ' . ($activeonly ? 'btn-primary' : 'btn-secondary')]),
    'lightbot-report-filter',
    ['style' => 'margin:0 0 1rem;']
);

if ($totalusers === 0) {
    echo $OUTPUT->notification(get_string($activeonly ? 'report_no_active_progress' : 'report_no_progress', 'mod_lightbot'), 'info');
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::start_tag('h4');
echo s(get_string('report_class_summary', 'mod_lightbot'));
echo html_writer::end_tag('h4');

$summarytable = new html_table();
$summaryhead = [''];
for ($i = 0; $i < LIGHTBOT_TOTAL_LEVELS; $i++) {
    $summaryhead[] = $i;
}
$summarytable->head = $summaryhead;
$nusers = $totalusers;
foreach ([LIGHTBOT_MEDAL_NONE => 'report_completed', LIGHTBOT_MEDAL_BRONZE => 'medal_bronze', LIGHTBOT_MEDAL_SILVER => 'medal_silver', LIGHTBOT_MEDAL_GOLD => 'medal_gold'] as $m => $skey) {
    $row = [get_string($skey, 'mod_lightbot') . ($m === LIGHTBOT_MEDAL_NONE ? '' : '+')];
    for ($i = 0; $i < LIGHTBOT_TOTAL_LEVELS; $i++) {
        $c = $summary[$i][$m];
        $pct = $nusers ? round(($c / $nusers) * 100) : 0;
        $row[] = $c . ' (' . $pct . '%)';
    }
    $summarytable->data[] = $row;
}
echo html_writer::table($summarytable);

echo $OUTPUT->paging_bar($totalusers, $page, $perpage, $PAGE->url);

// Per-student grid.
$gridtable = new html_table();
$gridtable->attributes['class'] = 'generaltable';
$head = [get_string('report_student', 'mod_lightbot')];
for ($i = 0; $i < LIGHTBOT_TOTAL_LEVELS; $i++) {
    $head[] = $i;
}
$head[] = get_string('report_completion', 'mod_lightbot');
$head[] = get_string('report_mastery', 'mod_lightbot');
$head[] = get_string('report_lastactivity', 'mod_lightbot');
$gridtable->head = $head;

foreach ($users as $u) {
    $row = [fullname($u)];
    $userprog = isset($progress[$u->id]) ? $progress[$u->id] : [];
    $compcount = 0;
    $masterycount = 0;
    for ($i = 0; $i < LIGHTBOT_TOTAL_LEVELS; $i++) {
        if (isset($userprog[$i])) {
            $m = (int)$userprog[$i]->medal;
            list($label, $colour, $title, $textcolour) = $medalclass[$m] + [3 => '#fff'];
            $badge = html_writer::tag('span', s($label), [
                'title' => $title,
                'style' => 'display:inline-block;width:1.6em;height:1.6em;line-height:1.6em;text-align:center;'
                    . 'border-radius:50%;background:' . $colour . ';color:' . $textcolour . ';font-weight:bold;',
            ]);
            $count = html_writer::tag('span', (int)$userprog[$i]->instructions, [
                'style' => 'display:block;font-size:.75em;line-height:1.2;color:#555;margin-top:.15rem;',
            ]);
            $reviewurl = new moodle_url('/mod/lightbot/view.php', [
                'id' => $cm->id,
                'reviewuserid' => $u->id,
                'reviewlevel' => $i,
            ]);
            $reviewlabel = get_string('review_solution_link', 'mod_lightbot', (object)[
                'student' => fullname($u),
                'level' => $i,
                'instructions' => (int)$userprog[$i]->instructions,
            ]);
            $cell = html_writer::link($reviewurl, $badge . $count, [
                'title' => $reviewlabel,
                'aria-label' => $reviewlabel,
                'style' => 'display:inline-block;text-align:center;text-decoration:none;',
            ]);
            $compcount++;
            if ($m >= LIGHTBOT_MEDAL_GOLD)   $masterycount++;
        } else {
            $cell = html_writer::tag('span', '·', ['style' => 'color:#ccc;']);
        }
        $row[] = $cell;
    }
    $row[] = round(($compcount / LIGHTBOT_TOTAL_LEVELS) * 100) . '%';
    $row[] = round(($masterycount / LIGHTBOT_TOTAL_LEVELS) * 100) . '%';
    $row[] = isset($lastactivity[$u->id]) ? userdate($lastactivity[$u->id]) : '—';
    $gridtable->data[] = $row;
}
echo html_writer::table($gridtable);
echo $OUTPUT->paging_bar($totalusers, $page, $perpage, $PAGE->url);

echo $OUTPUT->footer();
