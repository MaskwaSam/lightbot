// Lightbot ↔ Moodle postMessage bridge: receives levelComplete events from the iframe
// and posts them to the record_progress webservice. Updates the sidebar in place.
import Ajax from 'core/ajax';
import Notification from 'core/notification';

let cmid = null;
let iframe = null;
let initialPayload = null;
let renderHook = null;
let expectedOrigin = null;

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

    const request = Ajax.call([{
        methodname: 'mod_lightbot_record_progress',
        args: args
    }])[0];

    request.then((res) => {
        if (renderHook) renderHook(res);
        return res;
    }).catch(Notification.exception);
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
    iframe = document.getElementById('lightbot-iframe');
    if (!iframe) return;
    expectedOrigin = computeExpectedOrigin(iframe);
    window.addEventListener('message', onMessage);
    // Three converging triggers so we can't lose the race with the iframe boot:
    //   1. immediate (iframe may already be loaded if AMD landed late)
    //   2. iframe 'load' event (handles the normal case)
    //   3. inbound 'gameReady' postMessage (handles the case where iframe boots
    //      before the load handler runs in this context)
    postRestoreToFrame();
    iframe.addEventListener('load', postRestoreToFrame);
};

// Allow view_toggle module to register itself for refresh after each level.
export const onProgressUpdate = (fn) => {
    renderHook = fn;
};
