{{-- Targeted inventory / receiving UI fixes that survive Filament SPA navigation. --}}
<style>
/* Inventory catalog card layout lives with the page (list-inventory-items.blade.php). */
.vx-card-action.add-stock {
    color: #047857 !important;
    background: #ecfdf5 !important;
    border-color: #a7f3d0 !important;
}

.dark .vx-card-action.add-stock {
    color: #6ee7b7 !important;
    background: #052e2b !important;
    border-color: #065f46 !important;
}

/* View Pallet: prevent the header action row from ever overflowing. */
body.vx-pallet-view-screen .fi-page-header {
    width: 100% !important;
    max-width: 100% !important;
}

body.vx-pallet-view-screen .fi-header-actions,
body.vx-pallet-view-screen .fi-header-actions-ctn {
    display: grid !important;
    grid-template-columns: repeat(4, minmax(0, 1fr)) !important;
    grid-template-areas:
        "receive receive items scan"
        "add photos review more" !important;
    gap: 10px !important;
    width: 100% !important;
    max-width: 100% !important;
    margin: 0 !important;
    overflow: visible !important;
    align-items: stretch !important;
}

body.vx-pallet-view-screen .fi-header-actions > *,
body.vx-pallet-view-screen .fi-header-actions-ctn > * {
    min-width: 0 !important;
    width: 100% !important;
    margin: 0 !important;
}

body.vx-pallet-view-screen [data-vx-pallet-action="receive"] { grid-area: receive !important; }
body.vx-pallet-view-screen [data-vx-pallet-action="items"] { grid-area: items !important; }
body.vx-pallet-view-screen [data-vx-pallet-action="add"] { grid-area: add !important; }
body.vx-pallet-view-screen [data-vx-pallet-action="scan"] { grid-area: scan !important; }
body.vx-pallet-view-screen [data-vx-pallet-action="review"] { grid-area: review !important; }
body.vx-pallet-view-screen [data-vx-pallet-action="photos"] { grid-area: photos !important; }
body.vx-pallet-view-screen [data-vx-pallet-action="more"] { grid-area: more !important; }

body.vx-pallet-view-screen .fi-header-actions .fi-btn,
body.vx-pallet-view-screen .fi-header-actions-ctn .fi-btn,
body.vx-pallet-view-screen .fi-header-actions a,
body.vx-pallet-view-screen .fi-header-actions button,
body.vx-pallet-view-screen .fi-header-actions-ctn a,
body.vx-pallet-view-screen .fi-header-actions-ctn button {
    width: 100% !important;
    max-width: 100% !important;
    min-width: 0 !important;
    min-height: 50px !important;
    padding: 10px 12px !important;
    box-sizing: border-box !important;
    justify-content: center !important;
    gap: 7px !important;
    border-radius: 10px !important;
    overflow: hidden !important;
    white-space: normal !important;
    text-align: center !important;
    line-height: 1.15 !important;
    font-weight: 700 !important;
}

body.vx-pallet-view-screen [data-vx-pallet-action="receive"] .fi-btn,
body.vx-pallet-view-screen [data-vx-pallet-action="review"] .fi-btn,
body.vx-pallet-view-screen [data-vx-pallet-action="scan"] .fi-btn,
body.vx-pallet-view-screen [data-vx-pallet-action="receive"] a,
body.vx-pallet-view-screen [data-vx-pallet-action="review"] a,
body.vx-pallet-view-screen [data-vx-pallet-action="scan"] a,
body.vx-pallet-view-screen [data-vx-pallet-action="receive"] button,
body.vx-pallet-view-screen [data-vx-pallet-action="review"] button,
body.vx-pallet-view-screen [data-vx-pallet-action="scan"] button {
    color: #fff !important;
}

@media (max-width: 768px) {
    /* Exact phone hierarchy for receiving controls. */
    body.vx-pallet-view-screen .fi-page-header {
        display: flex !important;
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 12px !important;
    }

    body.vx-pallet-view-screen .fi-page-header-main-ctn,
    body.vx-pallet-view-screen .fi-page-header-main,
    body.vx-pallet-view-screen .fi-page-header > div {
        width: 100% !important;
        min-width: 0 !important;
    }

    body.vx-pallet-view-screen .fi-header-actions,
    body.vx-pallet-view-screen .fi-header-actions-ctn {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        grid-template-areas:
            "receive receive"
            "items scan"
            "add photos"
            "review review"
            "more more" !important;
        gap: 8px !important;
    }

    body.vx-pallet-view-screen .fi-header-actions .fi-btn,
    body.vx-pallet-view-screen .fi-header-actions-ctn .fi-btn,
    body.vx-pallet-view-screen .fi-header-actions a,
    body.vx-pallet-view-screen .fi-header-actions button,
    body.vx-pallet-view-screen .fi-header-actions-ctn a,
    body.vx-pallet-view-screen .fi-header-actions-ctn button {
        min-height: 52px !important;
        padding: 10px 8px !important;
        font-size: 13px !important;
    }

    /* Tighten pallet information cards and improve dark-mode contrast. */
    body.vx-pallet-view-screen .fi-page-content > .space-y-6 > * + * {
        margin-top: 12px !important;
    }

    body.vx-pallet-view-screen .fi-page-content .rounded-xl.border {
        border-radius: 14px !important;
    }

    body.vx-pallet-view-screen .fi-page-content .px-6.py-4 {
        padding: 14px !important;
    }

    body.vx-pallet-view-screen .fi-page-content .grid.grid-cols-1.md\:grid-cols-2 {
        grid-template-columns: repeat(2, minmax(0,1fr)) !important;
        gap: 12px !important;
    }

    body.vx-pallet-view-screen .fi-page-content .text-xs.text-gray-400.uppercase {
        color: #94a3b8 !important;
        font-size: 10px !important;
        letter-spacing: .06em !important;
    }

    html.dark body.vx-pallet-view-screen .fi-page-content .rounded-xl.border {
        background: #101827 !important;
        border-color: #263248 !important;
        box-shadow: 0 8px 24px rgba(0,0,0,.16) !important;
    }

    html.dark body.vx-pallet-view-screen .fi-page-content .text-gray-900,
    html.dark body.vx-pallet-view-screen .fi-page-content .dark\:text-gray-100 {
        color: #f8fafc !important;
    }

}
</style>

<script>
(() => {
    const markPage = () => {
        const path = location.pathname.toLowerCase();
        const onPallet = path.includes('/admin/pallet') || path.includes('/admin/receive-inventory') || !!document.querySelector('input[placeholder*="Search or browse inventory" i]');
        const onPalletView = /^\/admin\/pallets\/\d+\/?$/.test(path);
        document.body.classList.toggle('vx-pallet-screen', onPallet);
        document.body.classList.toggle('vx-pallet-view-screen', onPalletView);
        return { onPallet, onPalletView };
    };

    const injectAddStockButtons = () => {
        document.querySelectorAll('.vx-product-card .vx-card-actions').forEach(actions => {
            if (actions.querySelector('.vx-card-action.add-stock')) return;

            const card = actions.closest('.vx-product-card');
            const viewLink = card?.querySelector('a[href*="/admin/inventory-items/"]');
            const match = viewLink?.getAttribute('href')?.match(/\/admin\/inventory-items\/(\d+)(?:$|[/?#])/);
            if (!match) return;
            const recordId = Number(match[1]);

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'vx-card-action add-stock';
            btn.title = 'Add stock';
            btn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg><span>Add Stock</span>';
            btn.addEventListener('click', async (event) => {
                event.preventDefault();
                event.stopPropagation();
                const root = card.closest('[wire\\:id]');
                const id = root?.getAttribute('wire:id');
                if (!id || !window.Livewire) return;
                const component = window.Livewire.find(id);
                if (!component) return;
                await component.call('mountAction', 'quickAddStock', { product: recordId });
            });

            actions.prepend(btn);
        });
    };

    const markPalletHeaderActions = () => {
        const { onPalletView } = markPage();
        if (!onPalletView) return;

        const containers = document.querySelectorAll('.fi-header-actions, .fi-header-actions-ctn');
        containers.forEach(container => {
            [...container.children].forEach(child => {
                const text = (child.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
                let area = null;
                if (/start receiving|continue receiving/.test(text)) area = 'receive';
                else if (/items from this pallet/.test(text)) area = 'items';
                else if (/add lines/.test(text)) area = 'add';
                else if (/scan item/.test(text)) area = 'scan';
                else if (/review.*receive/.test(text)) area = 'review';
                else if (/photos|documents/.test(text)) area = 'photos';
                else if (/\bmore\b/.test(text)) area = 'more';

                if (area) child.dataset.vxPalletAction = area;
            });
        });
    };

    const refresh = () => {
        markPage();
        injectAddStockButtons();
        markPalletHeaderActions();
    };

    document.addEventListener('DOMContentLoaded', refresh);
    document.addEventListener('livewire:navigated', refresh);

    new MutationObserver(() => requestAnimationFrame(refresh)).observe(document.documentElement, { childList: true, subtree: true });
    refresh();
})();
</script>
