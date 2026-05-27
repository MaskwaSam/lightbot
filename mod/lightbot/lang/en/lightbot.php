<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Lightbot';
$string['modulename'] = 'Lightbot';
$string['modulenameplural'] = 'Lightbots';
$string['modulename_help'] = 'The Lightbot activity embeds the Lightbot puzzle game and tracks each student\'s level completion and medal mastery.';
$string['lightbotname'] = 'Activity name';
$string['lightbot:addinstance'] = 'Add a new Lightbot activity';
$string['lightbot:view'] = 'View Lightbot activity';
$string['lightbot:viewreport'] = 'View Lightbot class report';
$string['lightbot:submit'] = 'Submit Lightbot progress';

$string['gradingmetric'] = 'Grading metric';
$string['gradingsection'] = 'Grade';
$string['gradingmetric_help'] = 'Choose what counts toward the gradebook score. Not Graded keeps Lightbot out of the gradebook while still tracking progress. Completion = any level completed. Mastery = gold medal earned. Hybrid = 50% for completing levels and 50% for earning gold medals.';
$string['gradingmetric_notgraded'] = 'Not Graded';
$string['gradingmetric_completion'] = 'Completion (level completed)';
$string['gradingmetric_mastery'] = 'Mastery (gold medal)';
$string['gradingmetric_hybrid'] = 'Hybrid (50% completion + 50% gold medals)';

$string['progress_completion'] = 'Levels completed';
$string['progress_mastery'] = 'Levels mastered (gold)';
$string['progress_show_completion'] = 'Show completion';
$string['progress_show_mastery'] = 'Show mastery';
$string['fullscreen'] = 'Fullscreen';
$string['exitfullscreen'] = 'Exit fullscreen';
$string['levels_completed'] = '{$a->done} of {$a->total} levels';
$string['view_report'] = 'View class report';
$string['report_title'] = 'Lightbot class progress';
$string['report_student'] = 'Student';
$string['report_level'] = 'Level {$a}';
$string['report_completion'] = '% complete';
$string['report_mastery'] = '% gold';
$string['report_lastactivity'] = 'Last activity';
$string['report_class_summary'] = 'Class summary';
$string['report_completed'] = 'Completed';
$string['report_filter_active'] = 'Completed at least one level';
$string['report_filter_all'] = 'All students';
$string['report_no_active_progress'] = 'No students have completed a level yet.';
$string['report_no_progress'] = 'No progress recorded yet.';
$string['review_page_title'] = 'Review solution';
$string['review_solution_link'] = 'Review {$a->student}\'s level {$a->level} solution ({$a->instructions} instructions)';
$string['review_scratch_notice'] = 'Viewing {$a->student}\'s level {$a->level} solution ({$a->instructions} instructions). This is an editable scratch copy; running or editing it will not change student progress.';
$string['review_back_to_report'] = 'Back to class report';
$string['review_no_saved_program'] = 'This progress row does not have saved instructions yet. New completions after this update will store the best program.';
$string['invalidreviewtarget'] = 'Invalid Lightbot solution review target.';

$string['medal_none'] = 'No medal';
$string['medal_completed_no_medal'] = 'Completed, no medal';
$string['medal_bronze'] = 'Bronze';
$string['medal_silver'] = 'Silver';
$string['medal_gold'] = 'Gold';

$string['eventlevel_completed'] = 'Lightbot level completed';
$string['privacy:metadata:lightbot_progress'] = 'Records each student\'s completed levels, best medal, and instruction count for every Lightbot level they have played.';
$string['privacy:metadata:lightbot_progress:userid'] = 'The ID of the user.';
$string['privacy:metadata:lightbot_progress:lightbotid'] = 'The Lightbot activity instance.';
$string['privacy:metadata:lightbot_progress:level'] = 'The level number (0-based).';
$string['privacy:metadata:lightbot_progress:medal'] = 'The completion medal (1=completed with no medal, 2=bronze, 3=silver, 4=gold).';
$string['privacy:metadata:lightbot_progress:instructions'] = 'The instruction count of the best attempt.';
$string['privacy:metadata:lightbot_progress:programjson'] = 'The saved instruction program for the best attempt.';
$string['privacy:metadata:lightbot_progress:timecompleted'] = 'When the best attempt was recorded.';
$string['privacy:metadata:preference:mod_lightbot_view'] = 'The student\'s preferred view mode (completion or mastery).';
