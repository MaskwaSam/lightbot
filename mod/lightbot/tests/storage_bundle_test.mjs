import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const bundlePath = new URL('../game/index.html', import.meta.url);
const bundle = fs.readFileSync(bundlePath, 'utf8');
const bridgeSource = fs.readFileSync(new URL('../amd/src/bridge.js', import.meta.url), 'utf8');
const bridgeBuild = fs.readFileSync(new URL('../amd/build/bridge.min.js', import.meta.url), 'utf8');
const toggleBuild = fs.readFileSync(new URL('../amd/build/view_toggle.min.js', import.meta.url), 'utf8');

test('gameplay state is scoped in sessionStorage and legacy localStorage is purged', () => {
    assert.match(bundle, /mod_lightbot:v2:/);
    assert.match(bundle, /mod_lightbot_probe/);
    assert.match(bundle, /sessionStorage/);
    assert.match(bundle, /lightbot_program_level_/);
    assert.match(bundle, /lightbot_achievement_/);
    assert.match(bundle, /lightbot_level_/);
    assert.match(bundle, /owner/);
    assert.match(bundle, /scope/);
});

test('missing opaque tokens fails closed and iframe messaging is pinned', () => {
    assert.match(bundle, /\[a-f0-9\]\{64\}/);
    assert.match(bundle,
        /[A-Za-z_$][\w$]*\.source!==window\.parent\|\|[A-Za-z_$][\w$]*\.origin!==window\.location\.origin/);
    assert.match(bundle, /event:"gameReady"[^;]+window\.location\.origin/);
    assert.match(bundle, /event:"levelComplete"[^;]+window\.location\.origin/);
    assert.doesNotMatch(bundle, /postMessage\([^;]+,"\*"\)/);
    assert.doesNotMatch(bundle,
        /localStorage\.(?:setItem|getItem)\("lightbot_(?:program_level_|level_|achievement_)/);
    assert.doesNotMatch(bundle, /__LIGHTBOT_NS/);
});

test('keyboard users have native controls for the complete editor workflow', () => {
    assert.equal((bundle.match(/class="lb-instruction-add/g) || []).length, 6);
    assert.match(bundle, /data-action="up"|program\.moveUp/);
    assert.match(bundle, /program\.moveDown/);
    assert.match(bundle, /program\.moveIntoRepeat/);
    assert.match(bundle, /program\.moveOutOfRepeat/);
    assert.match(bundle, /program\.remove/);
    assert.match(bundle, /createElement\("button"\)/);
});

test('Moodle completion bridge persists, retries, and acknowledges pending submissions', () => {
    assert.match(bridgeSource, /sessionStorage\.setItem\(pendingStorageKey\(\), JSON\.stringify\(pendingQueue\)\)/);
    assert.match(bridgeSource, /window\.addEventListener\('online', flushQueue\)/);
    assert.match(bridgeSource, /visibilitychange/);
    assert.match(bridgeSource, /progressPending/);
    assert.match(bridgeSource, /progressSaved/);
    assert.match(bridgeSource, /delete pendingQueue\[key\]/);
    assert.match(bridgeBuild, /mod_lightbot:pending:v1:/);
});

test('progress toggle rebuild updates the metric heading', () => {
    assert.match(toggleBuild, /lightbot-progress-heading/);
    assert.match(toggleBuild, /progressMastery/);
    assert.match(toggleBuild, /progressCompletion/);
});
