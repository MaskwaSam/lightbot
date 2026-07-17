import assert from "node:assert/strict";
import fs from "node:fs";
import test from "node:test";

const sourceUrl = new URL("../amd/src/bridge.js", import.meta.url);
const source = fs.readFileSync(sourceUrl, "utf8");
const OWNER_A = "a".repeat(64);
const OWNER_B = "b".repeat(64);
const PREFIX = "mod_lightbot:pending:v1:";

function storage(initial = {}) {
    const values = new Map(Object.entries(initial));
    return {
        get length() { return values.size; },
        key(index) { return Array.from(values.keys())[index] ?? null; },
        getItem(key) { return values.has(key) ? values.get(key) : null; },
        setItem(key, value) { values.set(key, String(value)); },
        removeItem(key) { values.delete(key); },
        has(key) { return values.has(key); },
        value(key) { return values.get(key); },
    };
}

function queueItem(cmid, level, id = `item-${level}`) {
    return {
        id,
        args: {cmid, level, medal: 4, instructions: 3, programjson: "{}"},
    };
}

function queueJson(cmid, levels) {
    return JSON.stringify(Object.fromEntries(levels.map((level) => [
        String(level),
        queueItem(cmid, level),
    ])));
}

function saveStates(messages) {
    return messages
        .map(({message}) => message)
        .filter(({event}) => ["progressPending", "progressFailed", "progressSaved"].includes(event))
        .map(({event, level}) => [event, level]);
}

function loadBridge({store, ajaxImpl}) {
    const messages = [];
    const notifications = [];
    const listeners = {};
    const timers = [];
    const frameListeners = {};
    const iframe = {
        src: "https://moodle.test/mod/lightbot/game/index.html",
        contentWindow: {
            postMessage(message, origin) { messages.push({message, origin}); },
        },
        addEventListener(name, handler) { frameListeners[name] = handler; },
    };
    const windowObject = {
        location: {href: "https://moodle.test/mod/lightbot/view.php", origin: "https://moodle.test"},
        addEventListener(name, handler) { listeners[name] = handler; },
        setTimeout(handler) {
            timers.push(handler);
            return timers.length;
        },
    };
    const documentObject = {
        hidden: false,
        getElementById(id) { return id === "lightbot-iframe" ? iframe : null; },
        addEventListener(name, handler) { listeners[name] = handler; },
    };
    const Ajax = {
        call(requests) { return [ajaxImpl(requests[0])]; },
    };
    const Notification = {
        exception(error) { notifications.push(error); },
    };

    const executable = source
        .replace(/^import .*;\s*$/gm, "")
        .replace(/export const ([A-Za-z0-9_]+)\s*=/g, "const $1 =")
        + "\nreturn {init, onProgressUpdate};";
    const module = new Function(
        "Ajax",
        "Notification",
        "window",
        "document",
        "sessionStorage",
        "URL",
        executable
    )(Ajax, Notification, windowObject, documentObject, store, URL);

    return {module, messages, notifications, listeners, timers};
}

async function settle(turns = 8) {
    for (let i = 0; i < turns; i++) await Promise.resolve();
}

test("same-owner queues survive activity switches and replay only in their own activity", async () => {
    const keyA = `${PREFIX}${OWNER_A}:11`;
    const keyB = `${PREFIX}${OWNER_A}:22`;
    const store = storage({[keyA]: queueJson(11, [0])});

    const activityB = loadBridge({store, ajaxImpl: () => Promise.resolve({})});
    activityB.module.init({cmid: 22, storageOwner: OWNER_A});
    await settle();
    assert.equal(store.has(keyA), true);
    assert.equal(store.has(keyB), false);

    const submitted = [];
    const activityA = loadBridge({
        store,
        ajaxImpl: (request) => {
            submitted.push(request.args);
            return Promise.resolve({completion: 1});
        },
    });
    activityA.module.init({cmid: 11, storageOwner: OWNER_A});
    await settle();
    assert.deepEqual(submitted.map((args) => [args.cmid, args.level]), [[11, 0]]);
    assert.equal(store.has(keyA), false);
});

test("owner changes purge old valid queues without treating malformed keys as authority", async () => {
    const oldA = `${PREFIX}${OWNER_A}:11`;
    const oldB = `${PREFIX}${OWNER_A}:22`;
    const currentOtherActivity = `${PREFIX}${OWNER_B}:33`;
    const malformedKey = `${PREFIX}not-an-owner:44`;
    const store = storage({
        [oldA]: queueJson(11, [0]),
        [oldB]: queueJson(22, [1]),
        [currentOtherActivity]: queueJson(33, [2]),
        [malformedKey]: "malformed-but-unrelated",
    });

    const bridge = loadBridge({store, ajaxImpl: () => Promise.resolve({})});
    bridge.module.init({cmid: 44, storageOwner: OWNER_B});
    await settle();
    assert.equal(store.has(oldA), false);
    assert.equal(store.has(oldB), false);
    assert.equal(store.has(currentOtherActivity), true);
    assert.equal(store.has(malformedKey), true);
});

test("corrupt current JSON is removed without deleting another same-owner queue", async () => {
    const current = `${PREFIX}${OWNER_A}:11`;
    const other = `${PREFIX}${OWNER_A}:22`;
    const store = storage({[current]: "{broken", [other]: queueJson(22, [1])});
    const bridge = loadBridge({store, ajaxImpl: () => Promise.resolve({})});
    bridge.module.init({cmid: 11, storageOwner: OWNER_A});
    await settle();
    assert.equal(store.has(current), false);
    assert.equal(store.has(other), true);
});

test("terminal entry is removed and does not starve the next completion", async () => {
    const key = `${PREFIX}${OWNER_A}:11`;
    const store = storage({[key]: queueJson(11, [0, 1])});
    const submitted = [];
    const bridge = loadBridge({
        store,
        ajaxImpl: (request) => {
            submitted.push(request.args.level);
            if (request.args.level === 0) {
                return Promise.reject({errorcode: "invalidparameter", message: "invalid"});
            }
            return Promise.resolve({completion: 1});
        },
    });
    bridge.module.init({cmid: 11, storageOwner: OWNER_A});
    await settle(12);
    assert.deepEqual(submitted, [0, 1]);
    assert.equal(store.has(key), false);
    assert.equal(bridge.notifications.length, 1);
    assert.deepEqual(saveStates(bridge.messages), [
        ["progressFailed", 0],
        ["progressSaved", 1],
    ]);
});

test("network failure remains queued, uses one retry timer, and later succeeds", async () => {
    const key = `${PREFIX}${OWNER_A}:11`;
    const store = storage({[key]: queueJson(11, [0])});
    let attempts = 0;
    let resolveFirst;
    const bridge = loadBridge({
        store,
        ajaxImpl: () => {
            attempts++;
            if (attempts === 1) {
                return new Promise((resolve, reject) => {
                    resolveFirst = () => reject(new TypeError("offline"));
                });
            }
            return Promise.resolve({completion: 1});
        },
    });
    bridge.module.init({cmid: 11, storageOwner: OWNER_A});
    bridge.listeners.online();
    assert.equal(attempts, 1);
    resolveFirst();
    await settle();
    assert.equal(store.has(key), true);
    assert.equal(bridge.timers.length, 1);
    assert.equal(bridge.notifications.length, 1);
    assert.deepEqual(saveStates(bridge.messages), [["progressPending", 0]]);
    bridge.timers.shift()();
    await settle();
    assert.equal(attempts, 2);
    assert.equal(store.has(key), false);
    assert.equal(bridge.notifications.length, 1);
    assert.deepEqual(saveStates(bridge.messages), [
        ["progressPending", 0],
        ["progressSaved", 0],
    ]);
});
