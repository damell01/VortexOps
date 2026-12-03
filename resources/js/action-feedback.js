import '../css/action-feedback.css';
let installed = false;
let pending = 0;
let navigationGeneration = 0;
let notice = null;
let noticeOwner = null;
let requestSequence = 0;
function renderFeedback(text, error = false, owner = null) {
    noticeOwner = owner;
    notice?.remove();
    notice = document.createElement('div');
    notice.className = 'vx-action-feedback' + (error ? ' is-error' : '');
    notice.setAttribute('role', error ? 'alert' : 'status');
    const message = document.createElement('span');
    message.textContent = text;
    notice.append(message);
    if (error) {
        const close = document.createElement('button');
        close.type = 'button'; close.textContent = 'Dismiss';
        close.addEventListener('click', () => { notice?.remove(); notice = null; });
        notice.append(close);
    }
    document.body.append(notice);
}
// Open whatever collapsed section holds the first error, and bring it into view.
function revealFirstError(generation = navigationGeneration) {
    const selector = '.fi-fo-field-wrp-error-message, [data-validation-error]';
    const errors = [...document.querySelectorAll(selector)];
    const visible = el => el.getClientRects().length > 0;
    const error = errors.find(el => visible(el) && el.closest('.fi-modal-open, .vx-quick-stock-modal, [role="dialog"]')) || errors.find(visible) || errors.find(el => el.closest('.fi-section.fi-collapsed'));

    if (!error) return;
    for (let el = error.parentElement; el; el = el.parentElement) {
        if (el.matches?.('.fi-section.fi-collapsed, .fi-collapsed')) el.querySelector('.fi-section-header')?.click();
    }
    setTimeout(() => {
        if (!error.isConnected || generation !== navigationGeneration) return;
        const field = error.closest('.fi-fo-field-wrp, .fi-fo-field, label') || error;
        const described = error.id ? [...document.querySelectorAll('[aria-describedby]')].find(el => el.getAttribute('aria-describedby').split(/\s+/).includes(error.id)) : null;
        field.scrollIntoView({ behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
        (described || field.querySelector('input:not([type=hidden]):not(:disabled), select:not(:disabled), textarea:not(:disabled)'))?.focus({ preventScroll: true });
    }, 120);
}

// Tell the server, so a failure on someone's phone can be read in Log Viewer.
function report(what, detail = '') {
    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) return;
        fetch('/admin/client-diagnostic', {
            method: 'POST', keepalive: true, credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
            body: JSON.stringify({ what: String(what).slice(0, 200), detail: String(detail).slice(0, 2000), page: location.pathname }),
        }).catch(() => {});
    } catch (_) {}
}

// A press that never reaches the server: the browser's own form checks blocked
// it, or a script error swallowed it. Either way the button looked dead.
let awaiting = null;
let lastScriptError = '';
window.addEventListener('error', (event) => { lastScriptError = String(event.message || event.error || '').slice(0, 300); });
function expectRequest(label) {
    const mine = { label, at: Date.now() };
    awaiting = mine;
    lastScriptError = '';
    setTimeout(() => {
        if (awaiting !== mine) return;
        awaiting = null;
        renderFeedback(`\u201c${label}\u201d could not be confirmed. Check the record before retrying.`, true);
        report('Action request not observed', `${label}${lastScriptError ? ' | script error: ' + lastScriptError : ''}`);
    }, 4000);
}
document.addEventListener('submit', (event) => {
    if (event.target.matches?.('form[wire\\:submit], form[wire\\:submit\\.prevent]')) {
        expectRequest(event.submitter?.innerText?.trim() || 'Save');
    }
}, true);
document.addEventListener('click', (event) => {
    const button = event.target.closest?.('button[type="submit"]');
    const form = button?.form;
    if (form?.matches?.('form[wire\\:submit]')) expectRequest(button.innerText.trim() || 'Save');
}, true);
// The browser's own check failing on a field, which blocks the submit outright.
document.addEventListener('invalid', (event) => {
    const field = event.target;
    const label = field.closest('.fi-fo-field')?.querySelector('label')?.innerText?.replace(/\*/g, '').trim() || field.name || field.id;
    awaiting = null;
    renderFeedback(`Not saved \u2014 ${label}: ${field.validationMessage}`, true);
    report('Browser blocked a form', `${label}: ${field.validationMessage}`);
    field.closest('.fi-fo-field')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}, true);

function installFeedback() {
    if (installed || !window.Livewire) return;
    installed = true;
    window.Livewire.hook('request', ({ payload, respond, succeed, fail }) => {
        // Livewire 4 hands over the request body as a JSON string, not an object;
        // reading it as an object found no calls, so none of this ever ran.
        let body = payload;
        if (typeof body === 'string') { try { body = JSON.parse(body); } catch (_) { body = null; } }
        const actionKeys = (body?.components || []).flatMap(component => {
            let id = '';
            try { id = JSON.parse(component.snapshot || '{}')?.memo?.id || ''; } catch (_) {}
            return (component.calls || []).filter(call => !['$refresh', '$set', '$dispatch', '__dispatch'].includes(call.method)).map(call => `${id}:${call.method}`);
        });
        const actions = actionKeys.length > 0;
        const owner = { keys: actionKeys, sequence: ++requestSequence };
        if (!actions) {
            // Polling and field-only requests can discover expiration first.
            // Inform the user without forcing a refresh or retrying any request.
            const generation = navigationGeneration;
            const expired = ({ status }) => {
                if (generation === navigationGeneration && (status === 419 || status === 401)) {
                    renderFeedback('Your session expired. Keep a note of unsaved changes before refreshing and signing in again.', true);
                }
            };
            respond(expired);
            fail(expired);
            return;
        }
        awaiting = null;
        pending++;
        const generation = navigationGeneration;
        let finished = false;
        // Only for something slow: a quick save flashing "Working…" is just noise.
        const slow = setTimeout(() => { if (generation === navigationGeneration && !finished && !notice?.classList.contains('is-error')) renderFeedback('Working…'); }, 700);
        const finish = () => {
            if (finished) return;
            finished = true;
            clearTimeout(slow);
            if (generation !== navigationGeneration) return;
            pending = Math.max(0, pending - 1);
            if (pending === 0 && !notice?.classList.contains('is-error')) { notice?.remove(); notice = null; }
        };
        succeed(({ json }) => {
            finish();
            if (generation !== navigationGeneration) return;
            // A form that didn't pass validation answers with a normal 200 and
            // marks the fields — often far up a long form, out of sight of the
            // Save button, so the button looked dead. Say so, and go there.
            const errors = {};
            for (const component of json?.components || []) {
                try { Object.assign(errors, JSON.parse(component.snapshot)?.memo?.errors || {}); } catch (_) {}
            }
            const messages = Object.values(errors).flat().filter(Boolean);
            if (!messages.length) {
                if (notice?.classList.contains('is-error') && noticeOwner && noticeOwner.sequence < owner.sequence && noticeOwner.keys.every(key => owner.keys.includes(key))) {
                    notice.remove(); notice = null; noticeOwner = null;
                }
                return;
            }
            const count = Object.keys(errors).length;
            renderFeedback(`Not saved \u2014 ${count === 1 ? '1 field needs' : count + ' fields need'} fixing: ${messages[0]}`, true, owner);
            report('Form did not pass validation', Object.entries(errors).map(([k, v]) => `${k}: ${[].concat(v)[0]}`).join(' | '));
            setTimeout(() => { if (generation === navigationGeneration) revealFirstError(generation); }, 60);
        });
        // Livewire 4 only calls fail() when the network drops. A server error
        // (500) still "responds", so a save that blew up on the server showed
        // nothing at all and looked like a dead button.
        let reported = false;
        respond(({ status }) => {
            if (generation !== navigationGeneration || status < 400) return;
            reported = true;
            finish();
            if (status >= 500) report('Server error on an action', `HTTP ${status}`);
            renderFeedback((status === 419 || status === 401) ? 'Your session expired. Keep a note of unsaved changes before refreshing and signing in again.'
                : (status === 403 ? 'You don\u2019t have permission to do that.' : 'The action could not be confirmed. Check the record before retrying, and tell us if it keeps happening.'), true, owner);
        });
        fail(({ status }) => {
            if (generation !== navigationGeneration || reported) return; // the server's own answer above says it better
            finish();
            renderFeedback((status === 419 || status === 401) ? 'Your session expired. Keep a note of unsaved changes before refreshing and signing in again.' : 'The action could not be confirmed. Check the record before retrying.', true, owner);
        });
    });
}
document.addEventListener('livewire:init', installFeedback);
installFeedback();
document.addEventListener('livewire:navigating', () => { navigationGeneration++; awaiting = null; pending = 0; notice?.remove(); notice = null; });
