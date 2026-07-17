<?php
namespace mod_lightbot\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Authoritative server representation of the bundled Lightbot levels.
 *
 * Rows are stored in the same top-to-bottom order as the game source. Runtime
 * coordinates use a bottom-left origin, so row lookup is height - 1 - y.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class level_catalog {
    /** SHA-256 of the canonical 16-level literal extracted from the bundled game. */
    public const SOURCE_FINGERPRINT = '446e492e30545811de9d4909169a94b66327015dbe2bcb147f3193bf6ee8391d';

    /**
     * Return every level definition.
     *
     * @return array
     */
    public static function all(): array {
        return [
            [
                'direction' => 0, 'position' => [4, 5],
                'rows' => ['211111112', '211111112', '211111112', '211111112', '211111112', '211111112', '211111112', '211111112'],
                'lights' => [[4, 3]],
                'medals' => ['gold' => 3, 'silver' => 4, 'bronze' => 5],
            ],
            [
                'direction' => 0, 'position' => [2, 5],
                'rows' => ['211111112', '211111112', '211111112', '211111112', '211111112', '211111112', '211111112', '211111112'],
                'lights' => [[6, 5], [2, 1], [6, 1]],
                'medals' => ['gold' => 5, 'silver' => 7, 'bronze' => 11],
            ],
            [
                'direction' => 0, 'position' => [4, 6],
                'rows' => ['411111114', '311111113', '211111112', '211111112', '211141112', '211111112', '311111113', '411111114'],
                'lights' => [[4, 1]],
                'medals' => ['gold' => 6, 'silver' => 8, 'bronze' => 11],
            ],
            [
                'direction' => 0, 'position' => [4, 7],
                'rows' => ['111111111', '111111111', '222222222', '111111111', '111111111', '111111111', '111111111', '111111111'],
                'lights' => [[4, 3]],
                'medals' => ['gold' => 4, 'silver' => 5, 'bronze' => 6],
            ],
            [
                'direction' => 1, 'position' => [1, 5],
                'rows' => ['1111111', '1112331', '1111131', '1111131', '1111131', '1111131', '1111131'],
                'lights' => [[5, 0]],
                'medals' => ['gold' => 7, 'silver' => 8, 'bronze' => 11],
            ],
            [
                'direction' => 0, 'position' => [2, 4],
                'rows' => ['11111111', '11111111', '11111111', '11111161', '11211151', '11311141', '11333331', '11111111'],
                'lights' => [[6, 4]],
                'medals' => ['gold' => 7, 'silver' => 10, 'bronze' => 13],
            ],
            [
                'direction' => 1, 'position' => [1, 5],
                'rows' => ['111111111', '111111111', '111231111', '111141111', '111151111', '133333331', '111111111', '111111111'],
                'lights' => [[4, 3], [1, 2], [7, 2]],
                'medals' => ['gold' => 10, 'silver' => 17, 'bronze' => 22],
            ],
            [
                'direction' => 1, 'position' => [1, 3],
                'rows' => ['1113111', '1113111', '1113111', '1115511', '1123411', '1114511', '1113311', '1111311'],
                'lights' => [[3, 7], [4, 0]],
                'medals' => ['gold' => 16, 'silver' => 25, 'bronze' => 26],
            ],
            [
                'direction' => 0, 'position' => [4, 7],
                'rows' => ['332111233', '311111113', '211111112', '211111112', '211111112', '211111112', '211111112', '211111112'],
                'lights' => [[4, 6], [4, 5], [4, 4], [4, 3], [4, 2], [4, 1], [4, 0]],
                'medals' => ['gold' => 3, 'silver' => 14, 'bronze' => 15],
            ],
            [
                'direction' => 0, 'position' => [4, 7],
                'rows' => ['332111233', '311121113', '211131112', '211141112', '211111112', '211121112', '211131112', '211141112'],
                'lights' => [[4, 6], [4, 5], [4, 4], [4, 2], [4, 1], [4, 0]],
                'medals' => ['gold' => 3, 'silver' => 7, 'bronze' => 13],
            ],
            [
                'direction' => 0, 'position' => [4, 7],
                'rows' => ['21111112', '11111111', '21111112', '11111111', '21111112', '11111111', '21111112', '11111111'],
                'lights' => [[3, 6], [4, 6], [3, 5], [4, 5], [3, 4], [4, 4], [3, 3], [4, 3], [3, 2], [4, 2], [3, 1], [4, 1], [3, 0], [4, 0]],
                'medals' => ['gold' => 7, 'silver' => 9, 'bronze' => 11],
            ],
            [
                'direction' => 0, 'position' => [1, 7],
                'rows' => ['11212123', '11212123', '11212123', '11212123', '11212123', '11212123', '11212123', '11212123'],
                'lights' => [[2, 7], [3, 7], [4, 7], [5, 7], [6, 7], [1, 6], [2, 6], [3, 6], [4, 6], [5, 6], [6, 6], [1, 5], [2, 5], [3, 5], [4, 5], [5, 5], [6, 5], [1, 4], [2, 4], [3, 4], [4, 4], [5, 4], [6, 4], [1, 3], [2, 3], [3, 3], [4, 3], [5, 3], [6, 3], [1, 2], [2, 2], [3, 2], [4, 2], [5, 2], [6, 2], [1, 1], [2, 1], [3, 1], [4, 1], [5, 1], [6, 1], [1, 0], [2, 0], [3, 0], [4, 0], [5, 0], [6, 0]],
                'medals' => ['gold' => 13, 'silver' => 33, 'bronze' => 104],
            ],
            [
                'direction' => 0, 'position' => [1, 6],
                'rows' => ['11111111', '11211211', '12322321', '11211211', '11211211', '12322321', '11211211', '11111111'],
                'lights' => [[2, 5], [3, 5], [4, 5], [5, 5], [2, 4], [5, 4], [2, 3], [5, 3], [2, 2], [3, 2], [4, 2], [5, 2]],
                'medals' => ['gold' => 11, 'silver' => 29, 'bronze' => 29],
            ],
            [
                'direction' => 1, 'position' => [1, 5],
                'rows' => ['1111111', '1122221', '1112121', '1222221', '1212121', '1222221', '1111111'],
                'lights' => [[3, 5], [5, 5], [1, 3], [3, 3], [5, 3], [1, 1], [3, 1], [5, 1]],
                'medals' => ['gold' => 7, 'silver' => 24, 'bronze' => 28],
            ],
            [
                'direction' => 1, 'position' => [1, 4],
                'rows' => ['111111111', '111543211', '111411311', '111311411', '111234511', '111311411', '111411311', '111543211', '111111111'],
                'lights' => [[3, 7], [4, 7], [5, 7], [6, 7], [3, 6], [6, 6], [3, 5], [6, 5], [3, 4], [4, 4], [5, 4], [6, 4], [3, 3], [6, 3], [3, 2], [6, 2], [3, 1], [4, 1], [5, 1], [6, 1]],
                'medals' => ['gold' => 13, 'silver' => 16, 'bronze' => 26],
            ],
            [
                'direction' => 1, 'position' => [1, 3],
                'rows' => ['1111111', '1222221', '1233321', '1234321', '1233321', '1222221', '1111111'],
                'lights' => [[1, 5], [5, 5], [2, 4], [4, 4], [3, 3], [2, 2], [4, 2], [1, 1], [5, 1]],
                'medals' => ['gold' => 10, 'silver' => 32, 'bronze' => 43],
            ],
        ];
    }

    /**
     * Return a single level.
     *
     * @param int $level Zero-based level number.
     * @return array
     */
    public static function get(int $level): array {
        $levels = self::all();
        if (!isset($levels[$level])) {
            throw new \invalid_parameter_exception('level out of range');
        }
        return $levels[$level];
    }

    /**
     * Return the number of bundled levels.
     *
     * @return int
     */
    public static function count(): int {
        return count(self::all());
    }
}
