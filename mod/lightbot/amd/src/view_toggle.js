// Renders the sidebar progress widget; toggles between completion and mastery views.
// Persists the user's choice to user_preferences via the standard core_user webservice.
import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {onProgressUpdate} from 'mod_lightbot/bridge';

let state = null;
let displayEl = null;
let detailEl = null;
let toggleBtn = null;
let headingEl = null;
let saveInFlight = false;

function fmtLevels(template, done, total) {
    return template.replace('__DONE__', done).replace('__TOTAL__', total);
}

function render() {
    if (!displayEl) return;
    const isMastery = state.view === 'mastery';
    const count = isMastery ? state.mastery : state.completion;
    const pct = state.total ? Math.round((count / state.total) * 100) : 0;
    displayEl.textContent = pct + '%';
    headingEl.textContent = isMastery ? state.strings.progressMastery : state.strings.progressCompletion;
    detailEl.textContent = fmtLevels(state.strings.levelsCompleted, count, state.total);
    toggleBtn.textContent = isMastery ? state.strings.showCompletion : state.strings.showMastery;
    displayEl.dataset.view = state.view;
}

function persistView(view) {
    return Ajax.call([{
        methodname: 'core_user_update_user_preferences',
        args: {
            preferences: [{type: 'mod_lightbot_view', value: view}]
        }
    }])[0];
}

function setSaveBusy(busy) {
    toggleBtn.disabled = busy;
    if (busy) {
        toggleBtn.setAttribute('aria-busy', 'true');
    } else {
        toggleBtn.removeAttribute('aria-busy');
    }
}

function finishSave() {
    saveInFlight = false;
    setSaveBusy(false);
}

function onToggle() {
    if (saveInFlight) return;

    const previousView = state.view;
    state.view = previousView === 'mastery' ? 'completion' : 'mastery';
    saveInFlight = true;
    setSaveBusy(true);
    render();
    persistView(state.view)
        .then(finishSave)
        .catch((error) => {
            state.view = previousView;
            render();
            finishSave();
            Notification.exception(error || new Error(state.strings.preferenceSaveFailed));
        });
}

export const init = (payload) => {
    state = Object.assign({}, payload);
    displayEl = document.querySelector('.lightbot-progress-display');
    detailEl = document.querySelector('.lightbot-progress-detail');
    toggleBtn = document.querySelector('.lightbot-toggle-view');
    headingEl = document.querySelector('.lightbot-progress-heading');
    if (!displayEl || !detailEl || !toggleBtn || !headingEl) return;
    toggleBtn.addEventListener('click', onToggle);
    render();

    // Refresh whenever the bridge records a new level result.
    onProgressUpdate((res) => {
        state.completion = res.completion;
        state.mastery = res.mastery;
        state.total = res.total;
        render();
    });
};
