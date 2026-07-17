import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import fs from 'node:fs';
import test from 'node:test';
import {fileURLToPath} from 'node:url';
import vm from 'node:vm';

function extractBundledLevels(source) {
    const matches = [
        ...source.matchAll(
            /\[\{direction:\d+,position:\{x:\d+,y:\d+\},map:\[\[/g,
        ),
    ];
    assert.equal(matches.length, 1, 'expected exactly one bundled level array');

    const start = matches[0].index;
    let depth = 0;
    let quote = '';
    let escaped = false;
    let end = -1;

    for (let index = start; index < source.length; index++) {
        const character = source[index];
        if (quote) {
            if (escaped) {
                escaped = false;
            } else if (character === '\\') {
                escaped = true;
            } else if (character === quote) {
                quote = '';
            }
            continue;
        }
        if (character === '"' || character === "'" || character === '`') {
            quote = character;
        } else if (character === '[') {
            depth++;
        } else if (character === ']' && --depth === 0) {
            end = index + 1;
            break;
        }
    }

    assert.notEqual(end, -1, 'unterminated bundled level array');
    const literal = source.slice(start, end);
    const levels = vm.runInNewContext(
        `(${literal})`,
        Object.create(null),
        {timeout: 1000},
    );
    assert.equal(Array.isArray(levels), true);
    assert.equal(levels.length, 16);
    return levels;
}

function canonicalizeRawLevels(levels) {
    return levels.map(level => ({
        direction: Number(level.direction),
        position: {
            x: Number(level.position.x),
            y: Number(level.position.y),
        },
        map: level.map.map(row => row.map(tile => ({
            h: Number(tile.h),
            t: String(tile.t),
        }))),
        medals: {
            gold: Number(level.medals.gold),
            silver: Number(level.medals.silver),
            bronze: Number(level.medals.bronze),
        },
    }));
}

function convertToServerCatalog(levels) {
    return levels.map(level => ({
        direction: level.direction,
        position: [level.position.x, level.position.y],
        rows: level.map.map(row => row.map(tile => String(tile.h)).join('')),
        lights: level.map.flatMap((row, sourceRow) =>
            row.flatMap((tile, x) => tile.t === 'l'
                ? [[x, level.map.length - 1 - sourceRow]]
                : [])),
        medals: level.medals,
    }));
}

test('server catalog exactly matches bundled levels', () => {
    const bundlePath = fileURLToPath(
        new URL('../game/index.html', import.meta.url),
    );
    const catalogPath = fileURLToPath(
        new URL('../classes/local/level_catalog.php', import.meta.url),
    );

    const bundle = fs.readFileSync(bundlePath, 'utf8');
    const catalogPhp = fs.readFileSync(catalogPath, 'utf8');
    const canonicalLevels = canonicalizeRawLevels(extractBundledLevels(bundle));
    const fingerprint = createHash('sha256')
        .update(JSON.stringify(canonicalLevels), 'utf8')
        .digest('hex');

    const declared = catalogPhp.match(
        /SOURCE_FINGERPRINT\s*=\s*'([a-f0-9]{64})'/,
    );
    assert.ok(declared, 'SOURCE_FINGERPRINT must be declared');
    assert.equal(fingerprint, declared[1]);

    const phpCode = [
        'define("MOODLE_INTERNAL", true);',
        `require ${JSON.stringify(catalogPath)};`,
        String.raw`echo json_encode(\mod_lightbot\local\level_catalog::all(), JSON_UNESCAPED_SLASHES);`,
    ].join(' ');
    const serverCatalog = JSON.parse(
        execFileSync('php', ['-r', phpCode], {encoding: 'utf8'}),
    );
    const bundledCatalog = JSON.parse(JSON.stringify(
        convertToServerCatalog(canonicalLevels),
    ));

    assert.deepEqual(serverCatalog, bundledCatalog);
});
