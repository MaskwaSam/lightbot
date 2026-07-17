// Lightbot ↔ Moodle postMessage bridge: receives levelComplete events from the iframe
// and posts them to the record_progress webservice. Updates the sidebar in place.
import Ajax from 'core/ajax';
import Notification from 'core/notification';

let cmid = null;
let iframe = null;
let initialPayload = null;
let renderHook = null;
let expectedOrigin = null;
let storageOwner = null;
let pendingQueue = {};
let flushing = false;
let retryTimer = null;
let retryDelay = 1000;
const notifiedFailures = new Set();
const PENDING_PREFIX = 'mod_lightbot:pending:v1:';
const RETRYABLE_ERROR_CODES = new Set([
    'activitylocktimeout',
    'progresslocktimeout',
    'gradesyncfailed',
    'gradeupdatefailed',
    'dbconnectionfailed',
    'dmlreadexception',
    'dmlwriteexception',
    'locktimeout'
]);

function computeExpectedOrigin(el) {
    try {
        return new URL(el.src, window.location.href).origin;
    } catch (e) {
        return null;
    }
}

function postRestoreToFrame() {
    if (!iframe || !iframe.contentWindow || !initialPayload || !expectedOrigin) return;
    try {
        iframe.contentWindow.postMessage({
            source: 'lightbot-host',
            event: 'restore',
            medals: initialPayload.medals || {},
            reviewSolution: initialPayload.reviewSolution || null
        }, expectedOrigin);
    } catch (e) { /* iframe not ready yet — load handler / gameReady will retry */ }
}

function pendingStorageKey() {
    return PENDING_PREFIX + storageOwner + ':' + cmid;
}

function persistQueue() {
    try {
        if (Object.keys(pendingQueue).length) {
            sessionStorage.setItem(pendingStorageKey(), JSON.stringify(pendingQueue));
        } else {
            sessionStorage.removeItem(pendingStorageKey());
        }
    } catch (e) { /* in-memory queue remains available for this page */ }
}

function loadQueue() {
    pendingQueue = {};
    try {
        // A new opaque Moodle owner token means a new user/session. Remove
        // abandoned queues rather than ever replaying them under another user.
        // Same-owner queues for other activities remain durable until that
        // activity is opened again; this activity never reads or submits them.
        const keep = pendingStorageKey();
        const stale = [];
        for (let i = 0; i < sessionStorage.length; i++) {
            const key = sessionStorage.key(i);
            if (!key || key.indexOf(PENDING_PREFIX) !== 0) continue;
            const match = key.match(/^mod_lightbot:pending:v1:([a-f0-9]{64}):(\d+)$/);
            if (match && match[1] !== storageOwner) stale.push(key);
        }
        stale.forEach((key) => sessionStorage.removeItem(key));

        const raw = sessionStorage.getItem(keep);
        let parsed = {};
        try {
            parsed = raw ? JSON.parse(raw) : {};
        } catch (e) {
            // Only the corrupt current-activity payload is disposable. Never
            // let malformed storage remove a valid queue for another CMID.
            sessionStorage.removeItem(keep);
        }
        if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
            Object.keys(parsed).forEach((key) => {
                const item = parsed[key];
                if (item && item.id && item.args && parseInt(item.args.cmid, 10) === cmid) {
                    pendingQueue[key] = item;
                }
            });
        }
    } catch (e) {
        pendingQueue = {};
    }
}

function isRetryableFailure(error) {
    if (!error || typeof error !== 'object') return true;
    const code = String(error.errorcode || error.errorCode || '').toLowerCase();
    if (code) return RETRYABLE_ERROR_CODES.has(code);
    // Moodle application failures normally carry an errorcode. Missing codes,
    // status zero, and fetch/transport TypeErrors are connectivity failures.
    return !error.status || error.name === 'TypeError';
}

function postSaveState(eventName, level) {
    if (!iframe || !iframe.contentWindow || !expectedOrigin) return;
    try {
        iframe.contentWindow.postMessage({
            source: 'lightbot-host',
            event: eventName,
            level: level
        }, expectedOrigin);
    } catch (e) { /* iframe may be navigating */ }
}

function scheduleRetry() {
    if (retryTimer) return;
    retryTimer = window.setTimeout(() => {
        retryTimer = null;
        flushQueue();
    }, retryDelay);
    retryDelay = Math.min(retryDelay * 2, 15000);
}

function flushQueue() {
    if (flushing) return;
    const keys = Object.keys(pendingQueue);
    if (!keys.length) {
        retryDelay = 1000;
        return;
    }

    const key = keys[0];
    const item = pendingQueue[key];
    flushing = true;
    Ajax.call([{
        methodname: 'mod_lightbot_record_progress',
        args: item.args
    }])[0].then((res) => {
        // A better result for this level may have replaced the in-flight item.
        const savedCurrent = pendingQueue[key] && pendingQueue[key].id === item.id;
        if (savedCurrent) {
            delete pendingQueue[key];
            persistQueue();
        }
        notifiedFailures.delete(item.id);
        retryDelay = 1000;
        if (renderHook) renderHook(res);
        postSaveState(savedCurrent ? 'progressSaved' : 'progressPending', item.args.level);
        flushing = false;
        flushQueue();
        return res;
    }).catch((error) => {
        flushing = false;
        if (!notifiedFailures.has(item.id)) {
            notifiedFailures.add(item.id);
            Notification.exception(error);
        }
        if (isRetryableFailure(error)) {
            postSaveState('progressPending', item.args.level);
            scheduleRetry();
            return;
        }

        // A validation, capability, enrolment, or authentication failure will
        // not improve through blind retry. Remove only the rejected revision,
        // report the permanent state once, and allow later levels to flush.
        // Replaying the level after the underlying issue is corrected creates
        // a fresh queue entry and attempts it again.
        if (pendingQueue[key] && pendingQueue[key].id === item.id) {
            delete pendingQueue[key];
            persistQueue();
        }
        notifiedFailures.delete(item.id);
        retryDelay = 1000;
        postSaveState('progressFailed', item.args.level);
        flushQueue();
    });
}

function queueProgress(args) {
    const key = String(args.level);
    const id = Date.now() + '-' + Math.random().toString(16).slice(2);
    pendingQueue[key] = {id: id, args: args};
    persistQueue();
    flushQueue();
}

function handleLevelComplete(data) {
    if (initialPayload && initialPayload.reviewMode) {
        return;
    }
    const args = {
        cmid: cmid,
        level: parseInt(data.level, 10),
        medal: parseInt(data.medal, 10),
        instructions: parseInt(data.instructions, 10) || 0,
        programjson: ''
    };
    if (isNaN(args.level) || isNaN(args.medal)) return;
    if (data.program) {
        try {
            args.programjson = JSON.stringify(data.program);
        } catch (e) {
            args.programjson = '';
        }
    }

    queueProgress(args);
}

function onMessage(e) {
    // Pin both source AND origin: if the iframe is ever navigated away from the
    // bundled game (e.g. an in-frame link), the new page must NOT be able to
    // forge a levelComplete or receive the restore payload.
    if (!iframe || e.source !== iframe.contentWindow) return;
    if (!expectedOrigin || e.origin !== expectedOrigin) return;
    const d = e.data;
    if (!d || d.source !== 'lightbot') return;
    if (d.event === 'gameReady') {
        postRestoreToFrame();
    } else if (d.event === 'levelComplete') {
        handleLevelComplete(d);
    }
}

export const init = (payload) => {
    initialPayload = payload;
    cmid = payload.cmid;
    storageOwner = payload.storageOwner;
    iframe = document.getElementById('lightbot-iframe');
    if (!iframe || !/^[a-f0-9]{64}$/.test(storageOwner || '')) return;
    expectedOrigin = computeExpectedOrigin(iframe);
    loadQueue();
    window.addEventListener('message', onMessage);
    window.addEventListener('online', flushQueue);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) flushQueue();
    });
    // Three converging triggers so we can't lose the race with the iframe boot:
    //   1. immediate (iframe may already be loaded if AMD landed late)
    //   2. iframe 'load' event (handles the normal case)
    //   3. inbound 'gameReady' postMessage (handles the case where iframe boots
    //      before the load handler runs in this context)
    postRestoreToFrame();
    iframe.addEventListener('load', postRestoreToFrame);
    flushQueue();
};

// Allow view_toggle module to register itself for refresh after each level.
export const onProgressUpdate = (fn) => {
    renderHook = fn;
};
