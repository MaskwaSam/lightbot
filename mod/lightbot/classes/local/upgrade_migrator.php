<?php
namespace mod_lightbot\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Bounded, idempotent data repair used by the 0.2.0 upgrade.
 *
 * Kept outside db/upgrade.php so the destructive migration has a durable
 * PHPUnit regression test without invoking Moodle upgrade savepoints.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upgrade_migrator {
    public const BATCH_SIZE = 500;

    /**
     * Revalidate legacy progress, repair configuration, and rebuild grades.
     */
    public static function run(): void {
        global $DB;

        self::revalidate_progress();
        $DB->set_field_select('lightbot', 'grademax', 100, 'grademax <= :zero', ['zero' => 0]);
        self::regrade_all();
    }

    /**
     * Revalidate saved programs in deletion-safe keyset batches.
     */
    private static function revalidate_progress(): void {
        global $DB;

        $lastprogressid = 0;
        do {
            self::extend_upgrade_timeout();
            $progressrows = $DB->get_records_select(
                'lightbot_progress',
                'id > :lastid',
                ['lastid' => $lastprogressid],
                'id ASC',
                'id, lightbotid, userid, level, medal, instructions, programjson, timecompleted',
                0,
                self::BATCH_SIZE
            );
            foreach ($progressrows as $progress) {
                $lastprogressid = (int)$progress->id;
                try {
                    $verified = program_verifier::verify(
                        (int)$progress->level,
                        (string)$progress->programjson
                    );
                    $progress->medal = $verified['medal'];
                    $progress->instructions = $verified['instructions'];
                    $progress->programjson = $verified['programjson'];
                    $DB->update_record('lightbot_progress', $progress);
                } catch (\invalid_parameter_exception $e) {
                    $DB->delete_records('lightbot_progress', ['id' => $progress->id]);
                }
            }
        } while ($progressrows);
    }

    /**
     * Rebuild all grade items in bounded keyset batches.
     */
    private static function regrade_all(): void {
        global $DB;

        $lastlightbotid = 0;
        do {
            self::extend_upgrade_timeout();
            $lightbots = $DB->get_records_select(
                'lightbot',
                'id > :lastid',
                ['lastid' => $lastlightbotid],
                'id ASC',
                'id, course, name, gradingmetric, grademax, resetgeneration',
                0,
                self::BATCH_SIZE
            );
            foreach ($lightbots as $lightbot) {
                $lastlightbotid = (int)$lightbot->id;
                // Ordinary grade updates accept teacher locks. Migration must
                // instead replace every legacy value from repaired progress,
                // then restore lock metadata around the authoritative result.
                lightbot_replace_upgrade_grades($lightbot);
            }
        } while ($lightbots);
    }

    /**
     * Keep a large-site upgrade alive while remaining callable from PHPUnit.
     */
    private static function extend_upgrade_timeout(): void {
        if (function_exists('upgrade_set_timeout')) {
            upgrade_set_timeout(600);
        }
    }
}
