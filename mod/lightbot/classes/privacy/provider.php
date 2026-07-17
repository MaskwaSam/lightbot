<?php
namespace mod_lightbot\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\user_preference_provider {

    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('lightbot_progress', [
            'userid' => 'privacy:metadata:lightbot_progress:userid',
            'lightbotid' => 'privacy:metadata:lightbot_progress:lightbotid',
            'generation' => 'privacy:metadata:lightbot_progress:generation',
            'level' => 'privacy:metadata:lightbot_progress:level',
            'medal' => 'privacy:metadata:lightbot_progress:medal',
            'instructions' => 'privacy:metadata:lightbot_progress:instructions',
            'programjson' => 'privacy:metadata:lightbot_progress:programjson',
            'timecompleted' => 'privacy:metadata:lightbot_progress:timecompleted',
        ], 'privacy:metadata:lightbot_progress');
        $collection->add_user_preference('mod_lightbot_view',
            'privacy:metadata:preference:mod_lightbot_view');
        return $collection;
    }

    public static function export_user_preferences(int $userid) {
        $value = get_user_preferences('mod_lightbot_view', null, $userid);
        if ($value === null) {
            return;
        }
        $description = ($value === 'mastery')
            ? get_string('progress_mastery', 'mod_lightbot')
            : get_string('progress_completion', 'mod_lightbot');
        writer::export_user_preference('mod_lightbot', 'mod_lightbot_view', $value, $description);
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :clevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'lightbot'
                  JOIN {lightbot_progress} lp ON lp.lightbotid = cm.instance
                 WHERE lp.userid = :userid";
        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, ['clevel' => CONTEXT_MODULE, 'userid' => $userid]);
        return $contextlist;
    }

    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) return;
        $sql = "SELECT lp.userid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'lightbot'
                  JOIN {lightbot_progress} lp ON lp.lightbotid = cm.instance
                 WHERE cm.id = :cmid";
        $userlist->add_from_sql('userid', $sql, ['cmid' => $context->instanceid]);
    }

    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) continue;
            $cm = get_coursemodule_from_id('lightbot', $context->instanceid);
            if (!$cm) continue;
            $rows = $DB->get_records('lightbot_progress', [
                'lightbotid' => $cm->instance,
                'userid' => $userid,
            ], 'level ASC');
            $export = [];
            foreach ($rows as $r) {
                $export[] = [
                    'level' => (int)$r->level,
                    'generation' => (int)($r->generation ?? 0),
                    'medal' => (int)$r->medal,
                    'instructions' => (int)$r->instructions,
                    'programjson' => isset($r->programjson) ? $r->programjson : '',
                    'timecompleted' => userdate($r->timecompleted),
                ];
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'mod_lightbot')],
                (object)['progress' => $export]
            );
        }
    }

    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_module) return;
        $cm = get_coursemodule_from_id('lightbot', $context->instanceid);
        if (!$cm) return;
        $DB->delete_records('lightbot_progress', ['lightbotid' => $cm->instance]);
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) continue;
            $cm = get_coursemodule_from_id('lightbot', $context->instanceid);
            if (!$cm) continue;
            $DB->delete_records('lightbot_progress', [
                'lightbotid' => $cm->instance,
                'userid' => $userid,
            ]);
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) return;
        $cm = get_coursemodule_from_id('lightbot', $context->instanceid);
        if (!$cm) return;
        list($insql, $params) = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $params['lightbotid'] = $cm->instance;
        $DB->delete_records_select('lightbot_progress',
            "lightbotid = :lightbotid AND userid {$insql}", $params);
    }
}
