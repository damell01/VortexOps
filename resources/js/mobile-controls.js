import '../css/mobile-controls.css';

// Enhance native controls without replacing their Livewire/form bindings.
const phone = window.matchMedia('(max-width: 767px)');
const controls = new Map();
const collections = new Map();
let dismiss = null;
function labelFor(select) {
    if (select.getAttribute('aria-label')) return select.getAttribute('aria-label');
    const label = select.labels?.[0];
    if (label) {
        const copy = label.cloneNode(true);
        copy.querySelectorAll('select,button,input').forEach(el => el.remove());
        if (copy.textContent.trim()) return copy.textContent.trim();
    }
    return 'Choose an option';
}
// Livewire removes injected triggers before morphing. Recover the same
// control on Escape, even if a polling/search update replaced the button.
let pendingPickerFocus = null;
function rememberPickerFocus(select, trigger) {
    if (!(select instanceof HTMLSelectElement)) return;
    pendingPickerFocus = {select, trigger, key: select.getAttribute('wire:key'), id: select.id, label: labelFor(select)};
    schedule();
}
function restorePickerFocus(select, trigger) {
    if (trigger.isConnected && trigger.getClientRects().length && !trigger.disabled) {
        trigger.focus({preventScroll: true});
    } else {
        rememberPickerFocus(select, trigger);
    }
}
function restorePendingPickerFocus() {
    const saved = pendingPickerFocus;
    pendingPickerFocus = null;
    if (!saved || (document.activeElement !== document.body && document.activeElement !== saved.trigger
        && document.activeElement !== saved.select && document.activeElement !== document.documentElement)) return;
    let current = saved.select.isConnected ? saved.select : null;
    if (!current) {
        const candidates = [...controls.keys()].filter(s => s.isConnected && (
            saved.key ? s.getAttribute('wire:key') === saved.key : saved.id ? s.id === saved.id : labelFor(s) === saved.label
        ));
        if (candidates.length === 1) current = candidates[0];
    }
    if (!current || current.disabled) return;
    const trigger = phone.matches ? controls.get(current) : current;
    if (trigger?.isConnected && trigger.getClientRects().length && !trigger.disabled) trigger.focus({preventScroll:true});
}
document.addEventListener('vx:before-morph', event => {
    const focused = document.activeElement;
    if (!focused?.matches('.vx-picker-trigger') || !event.detail?.root?.contains(focused)) return;
    rememberPickerFocus(focused.previousElementSibling, focused);
});
// Small, single-choice lists are non-modal anchored popovers.
function useCompactPicker(select) {
    return !select.multiple && [...select.options].filter(o => !o.hidden).length <= 12
        && !select.closest('[data-modal-picker]');
}
function openCompactPicker(select, trigger) {
    dismiss?.();
    const panel = document.createElement('div');
    panel.className = 'vx-compact-picker';
    panel.setAttribute('role', 'group');
    panel.setAttribute('aria-label', labelFor(select));
    const list = document.createElement('div');
    list.className = 'vx-picker-options';
    panel.append(list);
    const options = [...select.options].filter(o => !o.hidden);
    const buttons = options.map(option => {
        const button = document.createElement('button');
        button.type = 'button';
        button.disabled = option.disabled || Boolean(option.closest('optgroup')?.disabled);
        button.setAttribute('aria-pressed', String(option.selected));
        const text = document.createElement('span');
        text.textContent = option.label;
        const check = document.createElement('span');
        check.textContent = option.selected ? '✓' : '';
        check.setAttribute('aria-hidden', 'true');
        button.append(text, check);
        const value = option.value, label = option.label;
        button.onclick = () => {
            if (!select.isConnected || !trigger.isConnected || select.disabled || option.closest('select') !== select
                || option.value !== value || option.label !== label || option.disabled || option.closest('optgroup')?.disabled) return close(false);
            select.selectedIndex = option.index;
            select.dispatchEvent(new Event('input', { bubbles: true }));
            select.dispatchEvent(new Event('change', { bubbles: true }));
            syncControl(select, trigger);
            close(true);
        };
        list.append(button);
        return button;
    });
    const host = trigger.closest('.fi-modal-window, .vx-mobile-menu-sheet') || document.body;
    host.append(panel);
    const position = () => {
        if (!trigger.isConnected || !select.isConnected || !trigger.getClientRects().length) return close(panel.contains(document.activeElement));
        const rect = trigger.getBoundingClientRect();
        const viewport = window.visualViewport;
        const left = viewport?.offsetLeft || 0, top = viewport?.offsetTop || 0;
        const width = viewport?.width || window.innerWidth, height = viewport?.height || window.innerHeight;
        const gap = 6, margin = 8;
        const below = top + height - rect.bottom - gap - margin;
        const above = rect.top - top - gap - margin;
        const useAbove = below < Math.min(panel.scrollHeight, 280) && above > below;
        const maxHeight = Math.max(0, Math.min(360, useAbove ? above : below));
        if (maxHeight < 48) return close(false);
        const menuWidth = Math.min(Math.max(rect.width, 180), width - margin * 2);
        panel.style.width = menuWidth + 'px';
        panel.style.maxHeight = maxHeight + 'px';
        panel.style.left = Math.max(left + margin, Math.min(rect.left, left + width - menuWidth - margin)) + 'px';
        panel.style.top = (useAbove ? rect.top - gap - panel.offsetHeight : rect.bottom + gap) + 'px';
    };
    const close = (restoreFocus = false) => {
        panel.remove();
        trigger.setAttribute('aria-expanded', 'false');
        document.removeEventListener('pointerdown', outside, true);
        document.removeEventListener('keydown', keyboard, true);
        window.removeEventListener('resize', position);
        window.removeEventListener('scroll', position, true);
        window.visualViewport?.removeEventListener('resize', position);
        window.visualViewport?.removeEventListener('scroll', position);
        if (dismiss === close) dismiss = null;
        if (restoreFocus) restorePickerFocus(select, trigger);
    };
    const outside = event => {
        if (!panel.contains(event.target) && !trigger.contains(event.target)) close(false);
    };
    const keyboard = event => {
        if (event.key === 'Escape') {
            event.preventDefault(); event.stopImmediatePropagation(); close(true);
        } else if (event.key === 'Tab') {
            close(true); // leave normal tab navigation intact
        } else if (['ArrowDown','ArrowUp','Home','End'].includes(event.key)) {
            event.preventDefault(); event.stopImmediatePropagation();
            const enabled = buttons.filter(b => !b.disabled);
            if (!enabled.length) return;
            const i = enabled.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? enabled.length - 1
                : event.key === 'ArrowDown' ? Math.min(enabled.length - 1, i + 1) : Math.max(0, i - 1);
            enabled[next].focus();
        }
    };
    trigger.setAttribute('aria-haspopup', 'true');
    trigger.setAttribute('aria-expanded', 'true');
    dismiss = close;
    document.addEventListener('pointerdown', outside, true);
    document.addEventListener('keydown', keyboard, true);
    window.addEventListener('resize', position);
    window.addEventListener('scroll', position, true);
    window.visualViewport?.addEventListener('resize', position);
    window.visualViewport?.addEventListener('scroll', position);
    position();
    if (panel.isConnected) (buttons.find(b => !b.disabled && b.getAttribute('aria-pressed') === 'true')
        || buttons.find(b => !b.disabled))?.focus({ preventScroll: true });
}
function openPicker(select, trigger) {
    if (useCompactPicker(select)) {
        if (trigger.getAttribute('aria-expanded') === 'true') { dismiss?.(true); return; }
        return openCompactPicker(select, trigger);
    }
    trigger.setAttribute('aria-haspopup', 'dialog');
    dismiss?.();
    const overlay = document.createElement('div');
    overlay.className = 'vx-picker-overlay';
    const panel = document.createElement('section');
    panel.className = 'vx-mobile-picker-sheet';
    // Wider, with columns, as the list grows, so it fits without scrolling.
    const count = [...select.options].filter(o => !o.hidden).length;
    panel.classList.add(count > 24 ? 'is-xl' : count > 8 ? 'is-wide' : 'is-narrow');
    // Long show titles and similar descriptive choices need a full-width row.
    if ([...select.options].some(o => !o.hidden && o.text.length > 55)) panel.classList.add('is-long-labels');
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'true');
    panel.setAttribute('aria-label', labelFor(select));
    const header = document.createElement('header');
    const title = document.createElement('h2');
    title.textContent = labelFor(select);
    const done = document.createElement('button');
    done.type = 'button'; done.textContent = select.multiple ? 'Done' : 'Close';
    header.append(title, done);
    const search = document.createElement('input');
    search.type = 'search'; search.placeholder = 'Search options…';
    search.setAttribute('aria-label', 'Search options'); search.autocomplete = 'off';
    const list = document.createElement('div'); list.className = 'vx-picker-options';
    const chosen = new Set([...select.selectedOptions].map(o => o.value));
    const previousOverflow = document.body.style.overflow;
    const close = () => {
        overlay.remove(); document.body.style.overflow = previousOverflow;
        trigger.setAttribute('aria-expanded', 'false');
        restorePickerFocus(select, trigger);
        if (dismiss === close) dismiss = null;
        document.removeEventListener('keydown', keyboard, true);
    };
    const commit = () => {
        [...select.options].forEach(o => { o.selected = chosen.has(o.value); });
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
        syncControl(select, trigger);
        close();
    };
    const render = () => {
        list.replaceChildren();
        const options = [...select.options].filter(o => !o.hidden && o.text.toLowerCase().includes(search.value.toLowerCase()));
        for (const option of options) {
            const button = document.createElement('button');
            button.type = 'button'; button.disabled = option.disabled || option.parentElement?.disabled;
            button.setAttribute('aria-pressed', String(chosen.has(option.value)));
            const text = document.createElement('span'); text.textContent = option.text;
            const check = document.createElement('span'); check.textContent = chosen.has(option.value) ? '✓' : '';
            check.setAttribute('aria-hidden', 'true'); button.append(text, check);
            const value = option.value, label = option.label;
            button.onclick = () => {
                if (!select.isConnected || !trigger.isConnected || select.disabled || option.closest('select') !== select
                    || option.value !== value || option.label !== label || option.disabled || option.closest('optgroup')?.disabled) return close();
                if (select.multiple) {
                    chosen.has(option.value) ? chosen.delete(option.value) : chosen.add(option.value);
                    render();
                } else { chosen.clear(); chosen.add(option.value); commit(); }
            };
            list.append(button);
        }
        if (!options.length) { const empty = document.createElement('p'); empty.textContent = 'No matching options.'; list.append(empty); }
    };
    const keyboard = event => {
        if (event.key === 'Escape') { event.stopImmediatePropagation(); event.preventDefault(); close(); }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const items = [...list.querySelectorAll('button')].filter(el => !el.disabled);
            if (!items.length) return;
            event.preventDefault();
            const at = items.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown' ? (at < 0 ? 0 : Math.min(items.length - 1, at + 1)) : (at <= 0 ? (at < 0 ? 0 : (search.isConnected ? -1 : 0)) : at - 1);
            (next < 0 ? search : items[next]).focus();
        }
        if (event.key === 'Enter' && document.activeElement === search) {
            event.preventDefault();
            list.querySelector('button:not(:disabled)')?.click();
        }
        if (event.key === 'Tab') {
            const items = [...panel.querySelectorAll('button,input')].filter(el => !el.disabled);
            const first = items[0], last = items.at(-1);
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
    };
    done.onclick = () => select.multiple ? commit() : close();
    search.oninput = render;
    overlay.onclick = event => { if (event.target === overlay) close(); };
    // Short lists don't need a search box (or the keyboard it brings up).
    const long = select.options.length > 8;
    panel.append(...(long ? [header, search, list] : [header, list])); overlay.append(panel);
    (select.closest('.fi-modal-window, .vx-mobile-menu-sheet') || document.body).append(overlay);
    document.body.style.overflow = 'hidden';
    trigger.setAttribute('aria-expanded', 'true');
    document.addEventListener('keydown', keyboard, true);
    dismiss = close; render();
    // On touch devices keep the keyboard closed until search is requested.
    const initialFocus = long && !phone.matches ? search : (list.querySelector('[aria-pressed="true"]') || list.querySelector('button:not(:disabled)') || done);
    initialFocus?.focus({preventScroll: true});
}
function syncControl(select, trigger) {
    if (trigger === select) return;
    const text = [...select.selectedOptions].map(o => o.text).join(', ') || 'Choose…';
    if (trigger.textContent !== text) trigger.textContent = text;
    trigger.disabled = select.disabled;
    trigger.setAttribute('aria-haspopup', useCompactPicker(select) ? 'true' : 'dialog');
    trigger.setAttribute('aria-label', labelFor(select) + ': ' + text);
}
function decorateControls() {
    for (const [select, trigger] of controls) {
        if (!select.isConnected || !trigger.isConnected || select.closest('[data-native-select]')) { trigger.remove(); select.classList.remove('vx-native-picker'); controls.delete(select); }
    }
    document.querySelectorAll('.fi-main select, .vx-mobile-menu-sheet select, .fi-modal-window select').forEach(select => {
        // Filament's searchable choices already supply their own picker.
        if (select.closest('[wire\\:ignore], .ts-wrapper, .choices') || select.closest('[data-native-select]') || select.tomselect || select.hidden || select.style.display === 'none') return;
        let trigger = controls.get(select);
        if (!trigger) {
            trigger = document.createElement('button'); trigger.type = 'button';
            trigger.className = 'vx-picker-trigger'; trigger.setAttribute('aria-haspopup', 'dialog');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.onclick = () => openPicker(select, trigger);
            select.addEventListener('change', () => syncControl(select, trigger));
            select.addEventListener('invalid', event => {
                if (phone.matches) { event.preventDefault(); openPicker(select, trigger); }
            });
            trigger.setAttribute('data-vx-injected', '');
            select.after(trigger); select.classList.add('vx-native-picker');
            controls.set(select, trigger);
        }
        syncControl(select, trigger);
    });
}
function paginate() {
    document.querySelectorAll('[data-vx-mobile-page], .fi-main table:not(.fi-ta-table) > tbody').forEach(container => {
        // Accounting worksheets keep every row and total visible, at every zoom level.
        if (container.closest('[data-vx-no-pagination], .vx-accounting')) {
            const previous = collections.get(container);
            if (previous) {
                previous.nav.remove();
                previous.rows.forEach(row => row.classList.remove('vx-mobile-page-hidden'));
                collections.delete(container);
            }
            return;
        }
        const rows = [...container.children].filter(el => !el.classList.contains('vx-mobile-pages'));
        // Leave empty-state/total rows and Filament's server pagination alone.
        if (container.tagName === 'TBODY' && rows.some(r => r.querySelector('[colspan],[rowspan],input,select,textarea,button,[contenteditable]'))) return;
        if (rows.length <= 5) return;
        let state = collections.get(container);
        if (!state || state.rows.length !== rows.length || state.rows.some((r,i) => r !== rows[i]) || !state.nav.isConnected) {
            state?.nav.remove();
            const nav = document.createElement('nav'); nav.className = 'vx-mobile-pages'; nav.setAttribute('data-vx-injected', '');
            nav.setAttribute('aria-label', 'List pages');
            const prev = document.createElement('button'), next = document.createElement('button'), status = document.createElement('span');
            prev.type = next.type = 'button'; prev.textContent = 'Previous'; next.textContent = 'Next';
            status.setAttribute('aria-live', 'polite'); nav.append(prev,status,next);
            const anchor = container.tagName === 'TBODY' ? container.closest('table').parentElement : container;
            anchor.after(nav);
            state = {rows,nav,prev,next,status,page:0};
            prev.onclick = () => { state.page--; draw(state); };
            next.onclick = () => { state.page++; draw(state); };
            collections.set(container,state);
        }
        draw(state);
    });
    for (const [container,state] of collections) if (!container.isConnected) { state.nav.remove(); collections.delete(container); }
}
function draw(state) {
    const pages = Math.ceil(state.rows.length / 5);
    state.page = Math.max(0, Math.min(state.page,pages-1));
    state.rows.forEach((row,i) => row.classList.toggle('vx-mobile-page-hidden', phone.matches && Math.floor(i/5) !== state.page));
    state.prev.disabled = state.page === 0; state.next.disabled = state.page === pages-1;
    const text = 'Page ' + (state.page+1) + ' of ' + pages + ' · ' + state.rows.length + ' items';
    if (state.status.textContent !== text) state.status.textContent = text;
}
// ── Larger screens: the same pop-up picker instead of the browser's list ──
// A native <select> opens a list the page cannot style. A click (or Enter /
// Space / Alt+Down) opens the centered picker instead; choosing writes back to
// the real <select> and fires input/change, so Livewire and forms keep working.
function pickable(select) {
    return select instanceof HTMLSelectElement && !select.disabled && !phone.matches
        && !select.closest('[wire\\:ignore], .ts-wrapper, .choices, [data-native-select]') && !select.tomselect
        && select.getAttribute('size') === null;
}
document.addEventListener('mousedown', e => {
    const select = e.target.closest?.('select');
    if (!select || e.button !== 0 || !pickable(select)) return;
    e.preventDefault(); select.focus();
    openPicker(select, select);
}, true);
document.addEventListener('keydown', e => {
    const select = e.target;
    if (!(select instanceof HTMLSelectElement) || !pickable(select) || select.getAttribute('aria-expanded') === 'true') return;
    if (e.key === ' ' || e.key === 'Enter' || (e.altKey && e.key === 'ArrowDown') || e.key === 'F4') { e.preventDefault(); openPicker(select, select); }
}, true);

// The visual viewport shrinks when a phone keyboard opens, unlike many
// layout viewports. Only apply the measurements on mobile, at normal zoom.
let viewportFrame = 0;
function syncMobileViewport() {
    if (viewportFrame) return;
    viewportFrame = requestAnimationFrame(() => {
        viewportFrame = 0;
        const root = document.documentElement;
        const viewport = window.visualViewport;
        if (!phone.matches || !viewport || Math.abs(viewport.scale - 1) > .05) {
            root.style.removeProperty('--vx-visible-height');
            root.style.removeProperty('--vx-visible-top');
            root.classList.remove('vx-keyboard-open');
            return;
        }
        root.style.setProperty('--vx-visible-height', Math.round(viewport.height) + 'px');
        root.style.setProperty('--vx-visible-top', Math.max(0, Math.round(viewport.offsetTop)) + 'px');
        root.classList.toggle('vx-keyboard-open', window.innerHeight - viewport.height > 120);
    });
}
window.visualViewport?.addEventListener('resize', syncMobileViewport, {passive: true});
window.visualViewport?.addEventListener('scroll', syncMobileViewport, {passive: true});
window.addEventListener('resize', syncMobileViewport, {passive: true});
document.addEventListener('livewire:navigated', syncMobileViewport);
syncMobileViewport();

let scheduled = false;
function schedule() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => { scheduled = false; decorateControls(); paginate(); restorePendingPickerFocus(); });
}
// Livewire navigation can replace the observed panel root. Rebind its
// observer on navigation so subsequent morphs also regenerate injected controls.
const controlsObserver = new MutationObserver(schedule);
let observedRoot = null;
function observeControls() {
    const root = document.querySelector('.fi-body') || document.body;
    if (root === observedRoot) return;
    controlsObserver.disconnect();
    controlsObserver.observe(root, {childList:true,subtree:true});
    observedRoot = root;
}
function boot() {
    decorateControls(); paginate(); observeControls();
}
phone.addEventListener('change', () => { dismiss?.(); for(const state of collections.values()) draw(state); });
document.addEventListener('livewire:navigating', () => dismiss?.());
document.addEventListener('livewire:navigated', () => { observeControls(); schedule(); });
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',boot,{once:true}); else boot();

