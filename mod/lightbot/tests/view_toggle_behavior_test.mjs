import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const toggleBuild = fs.readFileSync(new URL('../amd/build/view_toggle.min.js', import.meta.url), 'utf8');

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((onResolve, onReject) => {
        resolve = onResolve;
        reject = onReject;
    });
    return {promise, resolve, reject};
}

function element() {
    return {
        textContent: '',
        disabled: false,
        dataset: {},
        attributes: {},
        listeners: {},
        addEventListener(type, listener) {
            this.listeners[type] = listener;
        },
        setAttribute(name, value) {
            this.attributes[name] = value;
        },
        removeAttribute(name) {
            delete this.attributes[name];
        },
    };
}

function setup() {
    const display = element();
    const detail = element();
    const toggle = element();
    const heading = element();
    const elements = new Map([
        ['.lightbot-progress-display', display],
        ['.lightbot-progress-detail', detail],
        ['.lightbot-toggle-view', toggle],
        ['.lightbot-progress-heading', heading],
    ]);
    const requests = [];
    const pending = [];
    const notifications = [];
    let moduleFactory;
    let progressListener;

    const context = {
        document: {querySelector: selector => elements.get(selector) || null},
        define: (name, dependencies, factory) => {
            assert.equal(name, 'mod_lightbot/view_toggle');
            assert.deepEqual(Array.from(dependencies), [
                'core/ajax',
                'core/notification',
                'mod_lightbot/bridge',
            ]);
            moduleFactory = factory;
        },
    };
    vm.runInNewContext(toggleBuild, context);

    const ajax = {
        call(calls) {
            requests.push(calls[0]);
            const request = deferred();
            pending.push(request);
            return [request.promise];
        },
    };
    const notification = {exception: error => notifications.push(error)};
    const bridge = {onProgressUpdate: listener => progressListener = listener};
    const module = moduleFactory(ajax, notification, bridge);
    module.init({
        completion: 2,
        mastery: 1,
        total: 16,
        view: 'completion',
        strings: {
            progressCompletion: 'Levels completed',
            progressMastery: 'Levels mastered',
            showCompletion: 'Show completion',
            showMastery: 'Show mastery',
            preferenceSaveFailed: 'Could not save the sidebar view.',
            levelsCompleted: '__DONE__ of __TOTAL__ levels',
        },
    });

    return {display, detail, toggle, heading, requests, pending, notifications, progressListener};
}

async function settle() {
    await Promise.resolve();
    await Promise.resolve();
}

test('successful preference save serializes clicks and keeps the selected view', async () => {
    const harness = setup();

    harness.toggle.listeners.click();
    harness.toggle.listeners.click();

    assert.equal(harness.requests.length, 1);
    assert.equal(harness.requests[0].args.preferences[0].value, 'mastery');
    assert.equal(harness.toggle.disabled, true);
    assert.equal(harness.toggle.attributes['aria-busy'], 'true');
    assert.equal(harness.display.dataset.view, 'mastery');
    assert.equal(harness.heading.textContent, 'Levels mastered');

    harness.pending[0].resolve(null);
    await settle();

    assert.equal(harness.toggle.disabled, false);
    assert.equal('aria-busy' in harness.toggle.attributes, false);
    assert.equal(harness.display.dataset.view, 'mastery');
    assert.equal(harness.notifications.length, 0);
});

test('failed preference save rolls the view back and reports the error', async () => {
    const harness = setup();
    const error = new Error('network failed');

    harness.toggle.listeners.click();
    harness.pending[0].reject(error);
    await settle();

    assert.equal(harness.toggle.disabled, false);
    assert.equal(harness.display.dataset.view, 'completion');
    assert.equal(harness.heading.textContent, 'Levels completed');
    assert.equal(harness.toggle.textContent, 'Show mastery');
    assert.deepEqual(harness.notifications, [error]);
});

test('missing Ajax error details use a readable fallback notification', async () => {
    const harness = setup();

    harness.toggle.listeners.click();
    harness.pending[0].reject();
    await settle();

    assert.equal(harness.display.dataset.view, 'completion');
    assert.equal(harness.notifications.length, 1);
    assert.equal(harness.notifications[0].message, 'Could not save the sidebar view.');
});
