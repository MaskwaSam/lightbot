<?php
namespace mod_lightbot\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Shared report membership and summary queries.
 *
 * Keeping the grid, count, summary, and review authorization boundaries here
 * prevents a suspended user from appearing in one surface but being rejected
 * by another.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_repository {
    /**
     * Return one report page and its filtered total.
     *
     * @return array{total:int,page:int,users:array}
     */
    public static function get_user_page(
        \context_module $context,
        \stdClass $lightbot,
        bool $activeonly,
        int $page,
        int $perpage
    ): array {
        global $DB;

        $enroljoin = get_enrolled_with_capabilities_join(
            $context,
            'lbr_',
            'mod/lightbot:submit',
            0,
            true
        );
        if ($enroljoin->cannotmatchanyrows) {
            return ['total' => 0, 'page' => 0, 'users' => []];
        }

        $params = $enroljoin->params;
        $activejoin = '';
        if ($activeonly) {
            $activejoin = "JOIN {lightbot_progress} lbr_active
                             ON lbr_active.userid = lbr_u.id
                            AND lbr_active.lightbotid = :active_lightbotid
                            AND lbr_active.generation = :active_generation";
            $params['active_lightbotid'] = $lightbot->id;
            $params['active_generation'] = (int)($lightbot->resetgeneration ?? 0);
        }
        $fromsql = "FROM {user} lbr_u
                    {$enroljoin->joins}
                    {$activejoin}
                   WHERE {$enroljoin->wheres}
                     AND lbr_u.suspended = 0";
        $total = (int)$DB->count_records_sql(
            "SELECT COUNT(DISTINCT lbr_u.id) {$fromsql}",
            $params
        );
        $page = $total > 0
            ? min(max(0, $page), (int)ceil($total / $perpage) - 1)
            : 0;
        $users = $total > 0 ? $DB->get_records_sql(
            "SELECT DISTINCT lbr_u.id, lbr_u.firstname, lbr_u.lastname,
                             lbr_u.firstnamephonetic, lbr_u.lastnamephonetic,
                             lbr_u.middlename, lbr_u.alternatename
               {$fromsql}
           ORDER BY lbr_u.lastname, lbr_u.firstname, lbr_u.id",
            $params,
            $page * $perpage,
            $perpage
        ) : [];

        return ['total' => $total, 'page' => $page, 'users' => $users];
    }

    /**
     * Aggregate progress across exactly the same active membership boundary.
     *
     * @return array<int, array<int, int>>
     */
    public static function get_summary(
        \context_module $context,
        \stdClass $lightbot
    ): array {
        global $DB;

        $summary = array_fill(0, LIGHTBOT_TOTAL_LEVELS, [
            LIGHTBOT_MEDAL_NONE => 0,
            LIGHTBOT_MEDAL_BRONZE => 0,
            LIGHTBOT_MEDAL_SILVER => 0,
            LIGHTBOT_MEDAL_GOLD => 0,
        ]);
        $enroljoin = get_enrolled_with_capabilities_join(
            $context,
            'lbs_',
            'mod/lightbot:submit',
            0,
            true
        );
        if ($enroljoin->cannotmatchanyrows) {
            return $summary;
        }

        $params = $enroljoin->params;
        $params['summary_lightbotid'] = $lightbot->id;
        $params['summary_generation'] = (int)($lightbot->resetgeneration ?? 0);
        $rows = $DB->get_records_sql(
            "SELECT (lbs_p.level * 10 + lbs_p.medal) AS rowkey,
                    lbs_p.level, lbs_p.medal, COUNT(DISTINCT lbs_p.userid) AS usercount
               FROM {user} lbs_u
                    {$enroljoin->joins}
               JOIN {lightbot_progress} lbs_p
                 ON lbs_p.userid = lbs_u.id
                AND lbs_p.lightbotid = :summary_lightbotid
                AND lbs_p.generation = :summary_generation
              WHERE {$enroljoin->wheres}
                AND lbs_u.suspended = 0
           GROUP BY lbs_p.level, lbs_p.medal",
            $params
        );
        foreach ($rows as $row) {
            $level = (int)$row->level;
            $medal = (int)$row->medal;
            $count = (int)$row->usercount;
            if (!isset($summary[$level]) || !isset($summary[$level][$medal])) {
                continue;
            }
            $summary[$level][LIGHTBOT_MEDAL_NONE] += $count;
            if ($medal >= LIGHTBOT_MEDAL_BRONZE) {
                $summary[$level][LIGHTBOT_MEDAL_BRONZE] += $count;
            }
            if ($medal >= LIGHTBOT_MEDAL_SILVER) {
                $summary[$level][LIGHTBOT_MEDAL_SILVER] += $count;
            }
            if ($medal >= LIGHTBOT_MEDAL_GOLD) {
                $summary[$level][LIGHTBOT_MEDAL_GOLD] += $count;
            }
        }
        return $summary;
    }

    /**
     * Whether the report may link to this user's review surface.
     */
    public static function is_reviewable_user(
        \context_module $context,
        ?\stdClass $user
    ): bool {
        return $user !== null
            && empty($user->deleted)
            && empty($user->suspended)
            && is_enrolled($context, $user, 'mod/lightbot:submit', true);
    }
}
