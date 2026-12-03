// Optional touchscreen fallback for explicitly marked numeric fields.
// Never intercept hardware scanner keystrokes or submit a form.
import '../css/numeric-keypad.css';

const selector = 'input[data-vx-keypad]';
let active = null;
let launcher = null;
let dialog = null;
let restoreTarget = null;

function eligible(input) {
    return input instanceof HTMLInputElement && input.matches(selector)
        && !input.disabled && !input.readOnly && input.isConnected;
}

function removeLauncher() {
    launcher?.remove();
    launcher = null;
    active = null;
}

function positionLauncher() {
    if (!launcher || !launcher.isConnected || !eligible(active) || !active.getClientRects().length) {
        removeLauncher();
        return;
    }
    const rect = active.getBoundingClientRect();
    const viewport = window.visualViewport;
    const top = viewport?.offsetTop || 0;
    const height = viewport?.height || window.innerHeight;
    if (rect.bottom < top || rect.top > top + height) {
        launcher.hidden = true;
        return;
    }
    launcher.hidden = false;
    launcher.style.bottom = 'max(env(safe-area-inset-bottom, 0px), ' + Math.max(12, window.innerHeight - top - height + 12) + 'px)';
}

function closePad() {
    if (!dialog) return;
    const current = dialog;
    dialog = null;
    current.close();
    current.remove();
    const target = restoreTarget;
    restoreTarget = null;
    if (eligible(target)) target.focus({ preventScroll: true });
}

function openPad(input) {
    if (!eligible(input) || dialog) return;
    const mode = input.dataset.vxKeypad;
    const decimal = mode === 'decimal' || mode === 'signed';
    const signed = mode === 'signed';
    const original = input.value;
    let draft = original;
    let fresh = true;
    const panel = document.createElement('dialog');
    panel.className = 'vx-number-pad';
    panel.setAttribute('aria-label', 'On-screen number pad');
    panel.setAttribute('data-vx-dialog', '');
    panel.innerHTML = '<header><strong>Number pad</strong><button type="button" data-cancel aria-label="Close number pad">×</button></header><output aria-live="polite"></output><div class="vx-number-pad-keys"></div><p role="alert" class="vx-number-pad-error"></p><footer><button type="button" data-clear>Clear</button><button type="button" data-apply>Use value</button></footer>';
    const output = panel.querySelector('output');
    const error = panel.querySelector('.vx-number-pad-error');
    const draw = () => { output.textContent = draft || '—'; error.textContent = ''; };
    const keys = ['1','2','3','4','5','6','7','8','9',decimal ? '.' : 'Clear','0','⌫'];
    if (signed) keys.push('±');
    for (const key of keys) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = key;
        if (key === '⌫') button.setAttribute('aria-label', 'Delete last digit');
        if (key === '±') button.setAttribute('aria-label', 'Change sign');
        button.onclick = () => {
            if (key === 'Clear') draft = '';
            else if (key === '⌫') draft = draft.slice(0,-1);
            else if (key === '±') draft = draft.startsWith('-') ? draft.slice(1) : '-' + draft;
            else {
                if (fresh) draft = '';
                if (key === '.' && draft.includes('.')) return;
                if (draft.length >= 24) return;
                draft += key === '.' && (draft === '' || draft === '-') ? '0.' : key;
            }
            fresh = false;
            draw();
        };
        panel.querySelector('.vx-number-pad-keys').append(button);
    }
    panel.querySelector('[data-clear]').onclick = () => { draft = ''; fresh = false; draw(); };
    panel.querySelector('[data-cancel]').onclick = closePad;
    panel.querySelector('[data-apply]').onclick = () => {
        if (!eligible(input) || input.value !== original) {
            error.textContent = 'The field changed. Close and reopen the number pad.';
            return;
        }
        // Validate on a detached copy: preserve the existing HTML constraints
        // and avoid sending any intermediate values to Livewire.
        const probe = input.cloneNode(false);
        probe.value = draft;
        if ((draft !== '' && probe.value === '') || !probe.checkValidity()) {
            error.textContent = probe.validationMessage || 'Enter a valid number.';
            return;
        }
        const value = probe.value;
        if (value !== original) {
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            if (input.isConnected) input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        closePad();
    };
    panel.addEventListener('cancel', event => { event.preventDefault(); closePad(); });
    // Keep the keypad within an existing modal's focus boundary.
    (input.closest('[role="dialog"], .fi-modal-window, [data-vx-dialog]') || document.body).append(panel);
    if (typeof panel.showModal !== 'function') { panel.remove(); return; }
    dialog = panel;
    restoreTarget = input;
    draw();
    try { panel.showModal(); } catch { dialog = null; restoreTarget = null; panel.remove(); }
}

function offerPad(event) {
    if (dialog) return;
    if (event.target === launcher || (event.target === active && launcher?.isConnected)) return;
    removeLauncher();
    if (!eligible(event.target) || !matchMedia('(max-width: 1023px), (pointer: coarse)').matches) return;
    active = event.target;
    const input = active;
    launcher = document.createElement('button');
    launcher.type = 'button';
    launcher.className = 'vx-number-pad-launch';
    launcher.textContent = 'Number pad';
    launcher.setAttribute('aria-haspopup', 'dialog');
    launcher.addEventListener('pointerdown', e => e.preventDefault());
    launcher.onclick = () => openPad(input);
    (input.closest('[role="dialog"], .fi-modal-window, [data-vx-dialog]') || document.body).append(launcher);
    positionLauncher();
}
document.addEventListener('focusin', offerPad);
document.addEventListener('click', event => {
    if (eligible(event.target)) offerPad(event);
});
window.addEventListener('resize', positionLauncher, { passive: true });
window.addEventListener('scroll', positionLauncher, { passive: true, capture: true });
window.visualViewport?.addEventListener('resize', positionLauncher, { passive: true });
window.visualViewport?.addEventListener('scroll', positionLauncher, { passive: true });
document.addEventListener('livewire:navigating', () => { restoreTarget = null; closePad(); removeLauncher(); });
document.addEventListener('livewire:navigated', removeLauncher);
