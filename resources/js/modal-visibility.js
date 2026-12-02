// Bring a modal into view when it opens.
//
// Row actions open their modal wherever the page happens to be scrolled, and
// when the row is low on a long table the dialog lands with its heading above
// the viewport. Body scroll is locked while a modal is open, so there is no way
// to scroll up to the part you cannot see — the buttons are reachable and the
// question they answer is not, which is the worst possible half.
//
// Filament renders modals through Livewire, so they appear in the DOM after the
// click rather than being present and hidden. That makes this a job for an
// observer rather than a click handler.

const MODAL = '.fi-modal-window';

function bringIntoView(modal) {
    // Two frames: one for Filament's open transition to set its final size, one
    // for layout to settle at that size. Measuring earlier scrolls to where the
    // dialog was mid-animation.
    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            if (!modal.isConnected || !modal.getClientRects().length || modal.closest('[aria-hidden="true"]')) return;
            const rect = modal.getBoundingClientRect();
            const viewport = window.visualViewport;
            const top = viewport?.offsetTop ?? 0;
            const bottom = top + (viewport?.height ?? window.innerHeight);

            if (rect.top >= top && rect.bottom <= bottom) return;

            // Scroll only a dialog-owned overflow container, never the page.
            // Fixed dialogs are sized by CSS; scrolling their ancestors can
            // shift the user's inventory/report position beneath the backdrop.
            const boundary = modal.closest('.fi-modal');
            for (let parent = modal.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
                if (!boundary || !boundary.contains(parent)) break;
                const style = getComputedStyle(parent);
                if (/(auto|scroll)/.test(style.overflowY) && parent.scrollHeight > parent.clientHeight + 1) {
                    const box = parent.getBoundingClientRect();
                    const visibleTop = Math.max(top, box.top);
                    const visibleBottom = Math.min(bottom, box.bottom);
                    const delta = rect.top < visibleTop ? rect.top - visibleTop : rect.bottom > visibleBottom ? rect.bottom - visibleBottom : 0;
                    if (delta) parent.scrollBy({top: delta, behavior: 'auto'});
                    break;
                }
            }
        });
    });
}

const visibleModals = new WeakSet();
let queued = false;
function check() {
    document.querySelectorAll(MODAL).forEach(modal => {
        const visible = modal.getClientRects().length > 0 && !modal.closest('[aria-hidden="true"]');
        if (!visible) { visibleModals.delete(modal); return; }
        if (visibleModals.has(modal)) return;
        visibleModals.add(modal);
        bringIntoView(modal);
    });
}
const observer = new MutationObserver(records => {
    if (queued || !records.some(record => record.target.closest?.('.fi-modal') ||
        [...record.addedNodes, ...record.removedNodes].some(node => node.nodeType === 1 &&
            (node.matches?.('.fi-modal, .fi-modal-window') || node.querySelector?.(MODAL))))) return;
    queued = true;
    requestAnimationFrame(() => { queued = false; check(); });
});
observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'aria-hidden', 'hidden'] });

// Catch any modal already present when this module finishes loading.
check();
