<?php
namespace mod_lightbot\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Strict parser and bounded interpreter for submitted Lightbot programs.
 *
 * @package    mod_lightbot
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class program_verifier {
    private const MAX_JSON_BYTES = 65535;
    private const MAX_AUTHORED_NODES = 1000;
    private const MAX_NESTING_DEPTH = 20;
    private const MAX_PRIMITIVES = 10000;
    private const MAX_OPERATIONS = 50000;
    private const MAX_CONSECUTIVE_DISPATCHES = 1000;

    /**
     * Parse, execute, and grade a program against one bundled level.
     *
     * @param int $level Zero-based level number.
     * @param string $json Canonical v1 program JSON.
     * @return array Canonical program, derived instruction count and medal.
     */
    public static function verify(int $level, string $json): array {
        $definition = level_catalog::get($level);
        [$program, $instructioncount] = self::decode_program($json);
        $execution = self::execute($definition, $program);

        if (!$execution['completed']) {
            throw new \invalid_parameter_exception('program does not solve the level');
        }

        $canonical = json_encode([
            'version' => 1,
            'program' => $program,
        ], JSON_UNESCAPED_SLASHES);
        if ($canonical === false) {
            throw new \invalid_parameter_exception('program could not be serialized');
        }

        return [
            'programjson' => $canonical,
            'instructions' => $instructioncount,
            'medal' => self::medal_for_count($definition['medals'], $instructioncount),
            'primitives' => $execution['primitives'],
            'operations' => $execution['operations'],
        ];
    }

    /**
     * Strictly decode and normalize a canonical v1 program.
     *
     * @param string $json
     * @return array Tuple of normalized program and authored-node count.
     */
    private static function decode_program(string $json): array {
        $json = trim($json);
        if ($json === '') {
            throw new \invalid_parameter_exception('program is required');
        }
        if (strlen($json) > self::MAX_JSON_BYTES) {
            throw new \invalid_parameter_exception('program is too large');
        }

        $decoded = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($decoded)) {
            throw new \invalid_parameter_exception('program must be valid canonical json');
        }
        self::require_exact_properties($decoded, ['program', 'version']);
        if (!isset($decoded->version) || $decoded->version !== 1 || !isset($decoded->program)
                || !is_array($decoded->program) || !$decoded->program) {
            throw new \invalid_parameter_exception('program payload is invalid');
        }

        $instructioncount = 0;
        $program = self::normalize_nodes($decoded->program, $instructioncount, 0);
        return [$program, $instructioncount];
    }

    /**
     * Normalize program nodes without accepting aliases or scalar coercions.
     *
     * @param array $nodes
     * @param int $instructioncount
     * @param int $depth
     * @return array
     */
    private static function normalize_nodes(array $nodes, int &$instructioncount, int $depth): array {
        if ($depth > self::MAX_NESTING_DEPTH) {
            throw new \invalid_parameter_exception('program nesting too deep');
        }

        $out = [];
        $primitive = ['walk', 'jump', 'light', 'turnLeft', 'turnRight'];
        foreach ($nodes as $node) {
            if (!is_object($node) || !isset($node->type) || !is_string($node->type)) {
                throw new \invalid_parameter_exception('program instruction must be an object with a type');
            }
            $instructioncount++;
            if ($instructioncount > self::MAX_AUTHORED_NODES) {
                throw new \invalid_parameter_exception('program has too many instructions');
            }

            if (in_array($node->type, $primitive, true)) {
                self::require_exact_properties($node, ['type']);
                $out[] = ['type' => $node->type];
                continue;
            }
            if ($node->type !== 'repeat') {
                throw new \invalid_parameter_exception('program instruction type is invalid');
            }

            self::require_exact_properties($node, ['body', 'count', 'type']);
            if (!isset($node->count) || !is_int($node->count)
                    || $node->count < 1 || $node->count > 99
                    || !isset($node->body) || !is_array($node->body)) {
                throw new \invalid_parameter_exception('repeat instruction is invalid');
            }
            $body = self::normalize_nodes($node->body, $instructioncount, $depth + 1);
            $out[] = [
                'type' => 'repeat',
                'count' => $node->count,
                'body' => $body,
            ];
        }
        return $out;
    }

    /**
     * Require exactly the declared JSON object properties.
     *
     * @param object $object
     * @param array $expected
     */
    private static function require_exact_properties(object $object, array $expected): void {
        $actual = array_keys(get_object_vars($object));
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new \invalid_parameter_exception('program object has invalid properties');
        }
    }

    /**
     * Execute a normalized program with bounded time and memory.
     *
     * @param array $level
     * @param array $program
     * @return array
     */
    private static function execute(array $level, array $program): array {
        $rows = $level['rows'];
        $height = count($rows);
        $width = strlen($rows[0]);
        [$x, $y] = $level['position'];
        $direction = $level['direction'];

        $lights = [];
        foreach ($level['lights'] as $position) {
            $lights[$position[0] . ':' . $position[1]] = false;
        }
        $remaininglights = count($lights);
        $primitives = 0;
        $operations = 0;
        $consecutivedispatches = 0;
        $stack = [[
            'nodes' => $program,
            'index' => 0,
            'remaining' => 1,
        ]];
        $deltas = [[0, -1], [1, 0], [0, 1], [-1, 0]];

        while ($stack) {
            $operations++;
            if ($operations > self::MAX_OPERATIONS) {
                throw new \invalid_parameter_exception('program execution limit exceeded');
            }

            $frameindex = count($stack) - 1;
            if ($stack[$frameindex]['index'] >= count($stack[$frameindex]['nodes'])) {
                if ($stack[$frameindex]['remaining'] > 1) {
                    $stack[$frameindex]['remaining']--;
                    $stack[$frameindex]['index'] = 0;
                    // The bundled client recursively dispatches the repeat
                    // again before returning to its animation loop.
                    $consecutivedispatches++;
                    if ($consecutivedispatches > self::MAX_CONSECUTIVE_DISPATCHES) {
                        throw new \invalid_parameter_exception('program execution limit exceeded');
                    }
                } else {
                    array_pop($stack);
                }
                continue;
            }

            $node = $stack[$frameindex]['nodes'][$stack[$frameindex]['index']];
            $stack[$frameindex]['index']++;
            if ($node['type'] === 'repeat') {
                $consecutivedispatches++;
                if ($consecutivedispatches > self::MAX_CONSECUTIVE_DISPATCHES) {
                    throw new \invalid_parameter_exception('program execution limit exceeded');
                }
                // Push empty bodies too. This mirrors the client's repeated
                // recursive dispatch cost while still accepting small no-op
                // repeats and repeats after an already completed solution.
                $stack[] = [
                    'nodes' => $node['body'],
                    'index' => 0,
                    'remaining' => $node['count'],
                ];
                continue;
            }

            $primitives++;
            $consecutivedispatches = 0;
            if ($primitives > self::MAX_PRIMITIVES) {
                throw new \invalid_parameter_exception('program primitive limit exceeded');
            }

            if ($node['type'] === 'turnLeft') {
                $direction = ($direction + 1) % 4;
            } else if ($node['type'] === 'turnRight') {
                $direction = ($direction + 3) % 4;
            } else if ($node['type'] === 'light') {
                $key = $x . ':' . $y;
                if (array_key_exists($key, $lights)) {
                    $lights[$key] = !$lights[$key];
                    $remaininglights += $lights[$key] ? -1 : 1;
                }
            } else {
                [$dx, $dy] = $deltas[$direction];
                $nextx = $x + $dx;
                $nexty = $y + $dy;
                if ($nextx >= 0 && $nextx < $width && $nexty >= 0 && $nexty < $height) {
                    $currentheight = self::tile_height($rows, $x, $y);
                    $nextheight = self::tile_height($rows, $nextx, $nexty);
                    $canmove = $node['type'] === 'walk'
                        ? $currentheight === $nextheight
                        : ($nextheight - $currentheight === 1 || $currentheight > $nextheight);
                    if ($canmove) {
                        $x = $nextx;
                        $y = $nexty;
                    }
                }
            }

            if ($remaininglights === 0) {
                return [
                    'completed' => true,
                    'primitives' => $primitives,
                    'operations' => $operations,
                ];
            }
        }

        return [
            'completed' => false,
            'primitives' => $primitives,
            'operations' => $operations,
        ];
    }

    /**
     * Return a tile's height at runtime coordinates.
     *
     * @param array $rows
     * @param int $x
     * @param int $y
     * @return int
     */
    private static function tile_height(array $rows, int $x, int $y): int {
        $sourceindex = count($rows) - 1 - $y;
        return (int)$rows[$sourceindex][$x];
    }

    /**
     * Derive the medal from authored nodes, matching the bundled game.
     *
     * @param array $thresholds
     * @param int $instructioncount
     * @return int
     */
    private static function medal_for_count(array $thresholds, int $instructioncount): int {
        if ($instructioncount <= $thresholds['gold']) {
            return LIGHTBOT_MEDAL_GOLD;
        }
        if ($instructioncount <= $thresholds['silver']) {
            return LIGHTBOT_MEDAL_SILVER;
        }
        if ($instructioncount <= $thresholds['bronze']) {
            return LIGHTBOT_MEDAL_BRONZE;
        }
        return LIGHTBOT_MEDAL_NONE;
    }
}
