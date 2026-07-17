<?php
namespace mod_lightbot;

use invalid_parameter_exception;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lightbot/lib.php');

use mod_lightbot\local\level_catalog;
use mod_lightbot\local\program_verifier;

/**
 * Tests for server-side Lightbot program verification.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class program_verifier_test extends \advanced_testcase {

    public function test_catalog_matches_bundled_level_fingerprint(): void {
        $this->assertSame(16, level_catalog::count());
        $this->assertSame(
            '446e492e30545811de9d4909169a94b66327015dbe2bcb147f3193bf6ee8391d',
            level_catalog::SOURCE_FINGERPRINT
        );

        foreach (level_catalog::all() as $level) {
            $this->assertContains($level['direction'], [0, 1, 2, 3]);
            $this->assertNotEmpty($level['rows']);
            $height = count($level['rows']);
            $width = strlen($level['rows'][0]);
            foreach ($level['rows'] as $row) {
                $this->assertSame($width, strlen($row));
                $this->assertMatchesRegularExpression('/^[1-9]+$/', $row);
            }
            $this->assertGreaterThanOrEqual(0, $level['position'][0]);
            $this->assertLessThan($width, $level['position'][0]);
            $this->assertGreaterThanOrEqual(0, $level['position'][1]);
            $this->assertLessThan($height, $level['position'][1]);
            $this->assertNotEmpty($level['lights']);
            $this->assertLessThanOrEqual($level['medals']['bronze'], $level['medals']['silver']);
            $this->assertLessThanOrEqual($level['medals']['silver'], $level['medals']['gold']);
        }
    }

    public function test_level_zero_gold_program(): void {
        $result = program_verifier::verify(0, $this->json([
            ['type' => 'walk'],
            ['type' => 'walk'],
            ['type' => 'light'],
        ]));

        $this->assertSame(3, $result['instructions']);
        $this->assertSame(3, $result['primitives']);
        $this->assertSame(LIGHTBOT_MEDAL_GOLD, $result['medal']);
    }

    public function test_level_one_nested_repeat_gold_program(): void {
        $result = program_verifier::verify(1, $this->json([[
            'type' => 'repeat',
            'count' => 3,
            'body' => [
                [
                    'type' => 'repeat',
                    'count' => 4,
                    'body' => [['type' => 'walk']],
                ],
                ['type' => 'light'],
                ['type' => 'turnLeft'],
            ],
        ]]));

        $this->assertSame(5, $result['instructions']);
        $this->assertSame(17, $result['primitives']);
        $this->assertSame(LIGHTBOT_MEDAL_GOLD, $result['medal']);
    }

    public function test_level_nine_jump_program(): void {
        $result = program_verifier::verify(9, $this->json([[
            'type' => 'repeat',
            'count' => 7,
            'body' => [['type' => 'jump'], ['type' => 'light']],
        ]]));

        $this->assertSame(3, $result['instructions']);
        $this->assertSame(14, $result['primitives']);
        $this->assertSame(LIGHTBOT_MEDAL_GOLD, $result['medal']);
    }

    public function test_authored_nodes_determine_medal_even_when_execution_stops_early(): void {
        $result = program_verifier::verify(0, $this->json([[
            'type' => 'repeat',
            'count' => 99,
            'body' => [
                ['type' => 'walk'],
                ['type' => 'walk'],
                ['type' => 'light'],
            ],
        ]]));

        $this->assertSame(4, $result['instructions']);
        $this->assertSame(3, $result['primitives']);
        $this->assertSame(LIGHTBOT_MEDAL_SILVER, $result['medal']);
    }

    public function test_solving_program_can_earn_no_medal(): void {
        $result = program_verifier::verify(0, $this->json([
            ['type' => 'turnLeft'],
            ['type' => 'turnRight'],
            ['type' => 'turnLeft'],
            ['type' => 'turnRight'],
            ['type' => 'walk'],
            ['type' => 'walk'],
            ['type' => 'light'],
        ]));

        $this->assertSame(7, $result['instructions']);
        $this->assertSame(LIGHTBOT_MEDAL_NONE, $result['medal']);
    }

    public function test_non_solving_program_is_rejected(): void {
        $this->expectException(invalid_parameter_exception::class);
        program_verifier::verify(0, $this->json([['type' => 'light']]));
    }

    public function test_empty_program_is_rejected(): void {
        $this->expectException(invalid_parameter_exception::class);
        program_verifier::verify(0, '{"version":1,"program":[]}');
    }

    public function test_client_aliases_are_rejected(): void {
        $this->expectException(invalid_parameter_exception::class);
        program_verifier::verify(0, '{"version":1,"program":[{"name":"walk"}]}');
    }

    public function test_repeat_count_must_be_an_integer(): void {
        $this->expectException(invalid_parameter_exception::class);
        program_verifier::verify(0,
            '{"version":1,"program":[{"type":"repeat","count":"2","body":[]}]}');
    }

    public function test_reachable_small_empty_repeat_matches_client_noop_semantics(): void {
        $result = program_verifier::verify(0, $this->json([
            ['type' => 'repeat', 'count' => 2, 'body' => []],
            ['type' => 'walk'],
            ['type' => 'walk'],
            ['type' => 'light'],
        ]));

        $this->assertSame(4, $result['instructions']);
        $this->assertSame(3, $result['primitives']);
        $this->assertSame(LIGHTBOT_MEDAL_SILVER, $result['medal']);
    }

    public function test_unreachable_empty_repeat_after_solution_is_accepted(): void {
        $result = program_verifier::verify(0, $this->json([
            ['type' => 'walk'],
            ['type' => 'walk'],
            ['type' => 'light'],
            ['type' => 'repeat', 'count' => 99, 'body' => []],
        ]));

        $this->assertSame(4, $result['instructions']);
        $this->assertSame(3, $result['primitives']);
        $this->assertSame(LIGHTBOT_MEDAL_SILVER, $result['medal']);
    }

    public function test_empty_repeat_dispatch_bomb_is_rejected_before_client_replay(): void {
        $program = [];
        for ($index = 0; $index < 997; $index++) {
            $program[] = ['type' => 'repeat', 'count' => 99, 'body' => []];
        }
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'light'];

        $this->expectException(invalid_parameter_exception::class);
        $this->expectExceptionMessage('execution limit');
        program_verifier::verify(0, $this->json($program));
    }

    public function test_semantically_empty_nested_repeat_hits_dispatch_bound(): void {
        $this->expectException(invalid_parameter_exception::class);
        $this->expectExceptionMessage('execution limit');
        program_verifier::verify(0, $this->json([[
            'type' => 'repeat',
            'count' => 99,
            'body' => [[
                'type' => 'repeat',
                'count' => 99,
                'body' => [],
            ]],
        ]]));
    }

    public function test_exact_consecutive_dispatch_limit_is_accepted(): void {
        $program = [];
        for ($index = 0; $index < 10; $index++) {
            $program[] = ['type' => 'repeat', 'count' => 99, 'body' => []];
        }
        $program[] = ['type' => 'repeat', 'count' => 10, 'body' => []];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'light'];

        $result = program_verifier::verify(0, $this->json($program));
        $this->assertSame(14, $result['instructions']);
        $this->assertSame(3, $result['primitives']);
    }

    public function test_one_over_consecutive_dispatch_limit_is_rejected(): void {
        $program = [];
        for ($index = 0; $index < 10; $index++) {
            $program[] = ['type' => 'repeat', 'count' => 99, 'body' => []];
        }
        $program[] = ['type' => 'repeat', 'count' => 11, 'body' => []];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'light'];

        $this->expectException(invalid_parameter_exception::class);
        $this->expectExceptionMessage('execution limit');
        program_verifier::verify(0, $this->json($program));
    }

    public function test_primitive_resets_consecutive_dispatch_limit(): void {
        $program = [];
        for ($index = 0; $index < 10; $index++) {
            $program[] = ['type' => 'repeat', 'count' => 99, 'body' => []];
        }
        $program[] = ['type' => 'turnLeft'];
        for ($index = 0; $index < 10; $index++) {
            $program[] = ['type' => 'repeat', 'count' => 99, 'body' => []];
        }
        $program[] = ['type' => 'turnRight'];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'walk'];
        $program[] = ['type' => 'light'];

        $result = program_verifier::verify(0, $this->json($program));
        $this->assertSame(25, $result['instructions']);
        $this->assertSame(5, $result['primitives']);
    }

    public function test_repeat_bomb_hits_resource_bound(): void {
        $node = ['type' => 'turnLeft'];
        for ($depth = 0; $depth < 20; $depth++) {
            $node = ['type' => 'repeat', 'count' => 99, 'body' => [$node]];
        }

        $this->expectException(invalid_parameter_exception::class);
        // The primitive or operation guard may reject first; either proves the
        // exponentially expanded program is bounded before completion.
        $this->expectExceptionMessage('limit exceeded');
        program_verifier::verify(0, $this->json([$node]));
    }

    /**
     * Encode a canonical v1 program.
     *
     * @param array $program
     * @return string
     */
    private function json(array $program): string {
        return json_encode(['version' => 1, 'program' => $program], JSON_UNESCAPED_SLASHES);
    }
}
