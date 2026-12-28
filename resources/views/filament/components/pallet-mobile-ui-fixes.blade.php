{{--
    Pallet / receiving mobile polish.

    Header actions and cards on pallet screens. Dropdowns are left to
    Filament: repositioning them here pinned the whole field near the top of
    the screen on phones, with a dark box where the field had been.
--}}
<style>
@media (max-width: 768px) {
    /* Pallet/receiving header actions: compact 2-column grid with readable labels. */
    body.vx-pallet-screen .fi-header-actions,
    body.vx-pallet-screen .fi-header-actions-ctn {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 8px !important;
        width: 100% !important;
    }

    body.vx-pallet-screen .fi-header-actions > *,
    body.vx-pallet-screen .fi-header-actions-ctn > * {
        width: 100% !important;
        min-width: 0 !important;
    }

    body.vx-pallet-screen .fi-header-actions .fi-btn,
    body.vx-pallet-screen .fi-header-actions-ctn .fi-btn {
        width: 100% !important;
        min-height: 50px !important;
        padding: 10px 12px !important;
        border-radius: 10px !important;
        justify-content: center !important;
        gap: 7px !important;
        font-size: 14px !important;
        font-weight: 700 !important;
        line-height: 1.2 !important;
        text-align: center !important;
    }

    body.vx-pallet-screen .fi-btn.fi-color-primary,
    body.vx-pallet-screen .fi-btn.fi-color-success,
    body.vx-pallet-screen .fi-btn.fi-color-info,
    body.vx-pallet-screen .fi-btn-color-primary,
    body.vx-pallet-screen .fi-btn-color-success,
    body.vx-pallet-screen .fi-btn-color-info {
        color: #ffffff !important;
    }

    /* White text needs a solid colour behind it: the theme gives success and
       info buttons a pale tint, which left white labels unreadable. */
    body.vx-pallet-screen .fi-btn.fi-color-success:not(.fi-outlined),
    body.vx-pallet-screen .fi-btn.fi-color-info:not(.fi-outlined) {
        background: var(--color-600) !important;
    }

    body.vx-pallet-screen .fi-btn.fi-color-success:not(.fi-outlined) .fi-icon,
    body.vx-pallet-screen .fi-btn.fi-color-info:not(.fi-outlined) .fi-icon {
        color: #ffffff !important;
    }

    body.vx-pallet-screen .fi-btn.fi-color-gray,
    body.vx-pallet-screen .fi-btn-color-gray {
        color: #f1f5f9 !important;
        background: #182235 !important;
        border: 1px solid #334155 !important;
    }

    html:not(.dark) body.vx-pallet-screen .fi-btn.fi-color-gray,
    html:not(.dark) body.vx-pallet-screen .fi-btn-color-gray {
        color: #172033 !important;
        background: #ffffff !important;
        border-color: #cbd5e1 !important;
    }

    /* Cleaner pallet cards and less dead vertical space on phones. */
    html.dark body.vx-pallet-screen .fi-page .rounded-xl.border.bg-white,
    html.dark body.vx-pallet-screen .fi-page .rounded-xl.border.dark\:bg-gray-900 {
        border-color: #293548 !important;
        background: #111827 !important;
        box-shadow: 0 8px 24px rgba(0, 0, 0, .16) !important;
    }

    html:not(.dark) body.vx-pallet-screen .fi-page .rounded-xl.border.bg-white {
        border-color: #dbe3ee !important;
        background: #ffffff !important;
        box-shadow: 0 8px 24px rgba(15, 23, 42, .07) !important;
    }

    body.vx-pallet-screen .fi-page .px-6.py-4 {
        padding: 16px !important;
    }

    body.vx-pallet-screen .fi-page .gap-6 {
        gap: 14px !important;
    }

    html.dark body.vx-pallet-screen .fi-page .text-gray-400 {
        color: #aeb9ca !important;
    }

    html.dark body.vx-pallet-screen .fi-page .text-gray-500,
    html.dark body.vx-pallet-screen .fi-page .dark\:text-gray-400 {
        color: #c2cad7 !important;
    }

    html.dark body.vx-pallet-screen .fi-page h1,
    html.dark body.vx-pallet-screen .fi-page h2,
    html.dark body.vx-pallet-screen .fi-page .font-semibold {
        color: #f8fafc;
    }
}
</style>

<script>
(() => {
    const markPalletScreens = () => {
        const path = window.location.pathname.toLowerCase();
        const isPallet = /\/admin\/(pallets|receive-inventory)(\/|$)/.test(path)
            || path.includes('/admin/pallet')
            || document.querySelector('[wire\\:click*="confirmCase"], [wire\\:click*="linkLine"], input[placeholder*="Search or browse inventory" i]');

        document.body.classList.toggle('vx-pallet-screen', Boolean(isPallet));
    };

    const refresh = () => markPalletScreens();

    document.addEventListener('DOMContentLoaded', refresh);
    document.addEventListener('livewire:navigated', refresh);

    const observer = new MutationObserver(() => refresh());
    observer.observe(document.documentElement, { childList: true, subtree: true });

    refresh();
})();
</script>
