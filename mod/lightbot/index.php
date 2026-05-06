<?php
require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT); // Course ID.
$course = $DB->get_record('course', ['id' => $id], '*', MUST_EXIST);

require_course_login($course, true);

$PAGE->set_url('/mod/lightbot/index.php', ['id' => $id]);
$PAGE->set_title(format_string($course->shortname) . ': ' . get_string('modulenameplural', 'mod_lightbot'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', 'mod_lightbot'));

$instances = get_all_instances_in_course('lightbot', $course);
if (!$instances) {
    notice(get_string('noinstances', 'core'), new moodle_url('/course/view.php', ['id' => $id]));
}

$table = new html_table();
$table->head = [get_string('name'), get_string('section')];
foreach ($instances as $inst) {
    $url = new moodle_url('/mod/lightbot/view.php', ['id' => $inst->coursemodule]);
    $table->data[] = [
        html_writer::link($url, format_string($inst->name)),
        $inst->section,
    ];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
