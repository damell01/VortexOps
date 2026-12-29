<x-filament-panels::page>
    @php
        ['rows' => $rows, 'totals' => $totals, 'matched' => $matched, 'size' => $size, 'page' => $page, 'last' => $last, 'all' => $allCount] = $this->dashboardData();
        $recentShows = $this->recentShows();
        $channels = $this->channelCounts();
        $selectedShipment = $this->selectedShipment();
        $buckets = \App\Filament\Pages\ShipmentOverview::BUCKETS;
        $tabs = ['all' => 'All'] + array_diff_key($buckets, ['cancelled' => true]);
        $tabIcons = ['all' => 'heroicon-m-squares-2x2', 'created' => 'heroicon-m-clock', 'label' => 'heroicon-m-tag', 'in_transit' => 'heroicon-m-truck',
            'shipped' => 'heroicon-m-paper-airplane', 'delivered' => 'heroicon-m-check-circle', 'failed' => 'heroicon-m-exclamation-triangle', 'cancelled' => 'heroicon-m-x-circle'];
        $filtered = $this->search !== '' || $this->status !== 'all' || $this->showId !== 'all' || $this->channel !== 'all' || $this->days !== 30;
        $selectedShow = $this->showId !== 'all' ? $recentShows->firstWhere('id', (int) $this->showId) : null;
    @endphp
    <style>
        .vxs{--vxs-accent:#6d28d9;--vxs-line:#e7e5ef;--vxs-soft:#faf8ff;--vxs-ink:#1e1533;--vxs-muted:#64748b;display:grid;gap:14px;color:#1e293b}
        .vxs *{box-sizing:border-box}
        .vxs-panel{background:#fff;border:1px solid var(--vxs-line);border-radius:16px;box-shadow:0 1px 3px rgba(31,16,55,.04)}
        .vxs-head{display:flex;flex-wrap:wrap;align-items:center;margin-top:-8px;justify-content:space-between;gap:10px}
        .vxs-head h1{margin:0;font-size:22px;font-weight:850;letter-spacing:-.02em;color:var(--vxs-ink)}
        .vxs-head p{margin:2px 0 0;font-size:13px;color:var(--vxs-muted)}
        .vxs-live{display:inline-flex;align-items:center;gap:6px;font-size:12px;color:var(--vxs-muted)}
        .vxs-live i{width:8px;height:8px;border-radius:99px;background:#22c55e;box-shadow:0 0 0 3px rgba(34,197,94,.18)}
        .vxs-filters{padding:14px;display:grid;gap:12px}
        .vxs-chips{display:flex;gap:8px;overflow-x:auto;padding-bottom:2px;scrollbar-width:thin}
        .vxs-chip{flex:none;display:inline-flex;align-items:center;gap:7px;min-height:36px;padding:0 14px;border:1px solid #ddd6fe;border-radius:999px;background:#fff;color:#4c1d95;font-size:13px;font-weight:700;cursor:pointer;white-space:nowrap}
        .vxs-chip small{font-size:11px;font-weight:700;color:#7c3aed;background:#f3e8ff;border-radius:99px;padding:1px 7px}
        .vxs-chip:hover{border-color:#a78bfa}
        .vxs-chip[aria-pressed=true]{background:var(--vxs-accent);border-color:var(--vxs-accent);color:#fff}
        .vxs-chip[aria-pressed=true] small{background:rgba(255,255,255,.2);color:#fff}
        .vxs-label{font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--vxs-muted);margin:0 0 6px}
        .vxs-row{display:grid;grid-template-columns:minmax(200px,1.4fr) minmax(200px,1fr) auto;gap:10px;align-items:end}
        .vxs-field{width:100%;height:42px;border:1px solid #dcd7e7;border-radius:10px;background:#fff;padding:0 12px;font-size:13px;color:#1e293b}
        .vxs-search{position:relative}.vxs-search svg{position:absolute;left:12px;top:50%;width:17px;height:17px;transform:translateY(-50%);color:#94a3b8;pointer-events:none}
        .vxs-search .vxs-field{padding-left:38px!important}.vxs-search>svg,.vxs-search>span{position:absolute;left:12px;top:50%;width:17px;height:17px;transform:translateY(-50%);color:#94a3b8;pointer-events:none;z-index:1}
        .vxs-seg{display:inline-flex;padding:3px;border:1px solid #e5e0ee;border-radius:11px;background:#f8f7fb;height:42px}
        .vxs-seg button{padding:0 12px;border-radius:8px;font-size:12px;font-weight:700;color:#475569;white-space:nowrap}
        .vxs-seg button[aria-pressed=true]{background:#fff;color:var(--vxs-accent);box-shadow:0 1px 3px rgba(31,16,55,.12)}
        .vxs-active{display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:12px;color:var(--vxs-muted)}
        .vxs-tag{display:inline-flex;align-items:center;gap:6px;padding:4px 6px 4px 10px;border-radius:99px;background:#f3e8ff;color:#5b21b6;font-weight:700}
        .vxs-tag button{display:inline-flex;width:18px;height:18px;align-items:center;justify-content:center;border-radius:99px;color:#6d28d9}
        .vxs-tag button:hover{background:#e9d5ff}
        .vxs-link{color:var(--vxs-accent);font-weight:700;text-decoration:underline;text-underline-offset:2px}
        .vxs-tabs{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:8px}
        .vxs-tab{display:flex;flex-direction:column;gap:6px;padding:12px;border:1px solid var(--vxs-line);border-top:3px solid var(--t,#a78bfa);border-radius:14px;background:#fff;text-align:left;cursor:pointer}
        .vxs-tab:hover{background:var(--vxs-soft)}
        .vxs-tab[aria-pressed=true]{background:var(--tb,#f5f3ff);border-color:var(--t);box-shadow:0 0 0 1px var(--t)}
        .vxs-tab span{display:flex;align-items:center;gap:6px;font-size:12px;font-weight:700;color:#475569}
        .vxs-tab span svg{width:16px;height:16px;color:var(--t)}
        .vxs-tab strong{font-size:22px;font-weight:850;color:var(--vxs-ink);font-variant-numeric:tabular-nums;line-height:1}
        .t-all{--t:#6d28d9;--tb:#f5f3ff}.t-created{--t:#64748b;--tb:#f8fafc}.t-label{--t:#7c3aed;--tb:#f5f3ff}.t-in_transit{--t:#2563eb;--tb:#eff6ff}
        .t-shipped{--t:#0891b2;--tb:#ecfeff}.t-delivered{--t:#16a34a;--tb:#f0fdf4}.t-failed{--t:#dc2626;--tb:#fef2f2}.t-cancelled{--t:#9ca3af;--tb:#f9fafb}
        .vxs-list-head{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;padding:14px 16px;border-bottom:1px solid #eeeaf3}
        .vxs-list-head h2{margin:0;font-size:15px;font-weight:850;color:var(--vxs-ink)}
        .vxs-list-head span{font-size:12px;color:var(--vxs-muted)}
        .vxs-items{display:grid}
        .vxs-item{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1.3fr) minmax(0,1.3fr) 130px 86px;gap:14px;align-items:center;padding:12px 16px;border-top:1px solid #f1edf5;cursor:pointer}
        .vxs-item:first-child{border-top:0}
        .vxs-item:hover{background:var(--vxs-soft)}
        .vxs-item.is-open{background:#f5f3ff;box-shadow:inset 3px 0 var(--vxs-accent)}
        .vxs-buyer{display:flex;align-items:center;gap:10px;min-width:0}
        .vxs-avatar{flex:none;display:flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:99px;background:#ede9fe;color:#5b21b6;font-size:13px;font-weight:850;text-transform:uppercase}
        .vxs-strong{display:block;font-size:13px;font-weight:800;color:var(--vxs-ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .vxs-small{display:block;font-size:11.5px;color:var(--vxs-muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .vxs-chan{display:inline-block;margin-right:4px;padding:1px 7px;border-radius:99px;background:#f1f5f9;color:#334155;font-size:10.5px;font-weight:700}
        .vxs-track{display:flex;align-items:center;gap:6px;min-width:0}
        .vxs-track code{font-size:11.5px;color:#334155;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .vxs-icon-btn{flex:none;display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;border:1px solid #e5e0ee;background:#fff;color:#6d28d9}
        .vxs-icon-btn:hover{border-color:#a78bfa;background:#faf5ff}
        .vxs-icon-btn svg{width:15px;height:15px}
        .vxs-status{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:99px;background:var(--tb);color:var(--t);font-size:11.5px;font-weight:800;white-space:nowrap}
        .vxs-status i{width:7px;height:7px;border-radius:99px;background:var(--t)}
        .vxs-label-pill{display:inline-flex;align-items:center;gap:4px;margin-top:3px;font-size:10.5px;font-weight:700}
        .vxs-label-pill.ok{color:#15803d}.vxs-label-pill.no{color:#b45309}
        .vxs-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:36px;padding:0 13px;border-radius:10px;font-size:12.5px;font-weight:800;border:1px solid #ddd6fe;color:#5b21b6;background:#fff;text-decoration:none;cursor:pointer;white-space:nowrap}
        .vxs-btn svg{width:16px;height:16px}
        .vxs-btn:hover{border-color:#a78bfa}
        .vxs-btn-primary{background:var(--vxs-accent);border-color:var(--vxs-accent);color:#fff}
        .vxs-btn:disabled{opacity:.5;cursor:not-allowed}
        .vxs-empty{padding:40px 16px;text-align:center;color:var(--vxs-muted);font-size:13px}
        .vxs-empty svg{width:34px;height:34px;margin:0 auto 8px;color:#c4b5fd}
        .vxs-more{display:flex;justify-content:center;padding:14px;border-top:1px solid #f1edf5}
        .vxs-showbar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;padding:12px 16px;background:linear-gradient(135deg,#f5f3ff,#faf5ff);border-bottom:1px solid #ede9fe}
        .vxs-showbar strong{font-size:14px;color:var(--vxs-ink)}
        .vxs-backdrop{position:fixed;inset:0;z-index:90;background:rgba(17,12,35,.35)}
        .vxs-drawer{position:fixed;top:0;right:0;bottom:0;z-index:100;width:min(520px,100vw);background:#fff;box-shadow:-12px 0 48px rgba(20,10,38,.22);display:flex;flex-direction:column}
        .vxs-drawer-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:18px 20px;border-bottom:1px solid #eeeaf3}
        .vxs-drawer-head h2{margin:0;font-size:18px;font-weight:850;color:var(--vxs-ink)}
        .vxs-drawer-body{flex:1;overflow-y:auto;padding:18px 20px;display:grid;gap:16px;align-content:start}
        .vxs-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0}
        .vxs-facts div{padding:10px 12px;border:1px solid #eeeaf3;border-radius:12px;background:#fcfbfe}
        .vxs-facts dt{font-size:11px;color:var(--vxs-muted)}
        .vxs-facts dd{margin:2px 0 0;font-size:13px;font-weight:750;color:var(--vxs-ink);overflow-wrap:anywhere}
        .vxs-section-title{margin:0 0 8px;font-size:13px;font-weight:850;color:var(--vxs-ink)}
        .vxs-timeline{display:grid;gap:0;margin:0;padding:0;list-style:none}
        .vxs-timeline li{position:relative;display:grid;grid-template-columns:16px 1fr;gap:10px;padding-bottom:12px}
        .vxs-timeline li:not(:last-child)::before{content:"";position:absolute;left:7px;top:16px;bottom:0;width:2px;background:#ede9fe}
        .vxs-timeline li i{width:12px;height:12px;margin:3px 0 0 2px;border-radius:99px;background:var(--t);box-shadow:0 0 0 3px var(--tb)}
        .vxs-timeline b{display:block;font-size:13px;color:var(--vxs-ink)}
        .vxs-timeline small{font-size:11.5px;color:var(--vxs-muted)}
        .vxs-verify{padding:14px;border:1px solid #ddd6fe;border-radius:14px;background:var(--vxs-soft)}
        .vxs{min-width:0;max-width:100%}.vxs-track{flex-wrap:wrap}
        .vxs-acts{display:flex;flex-wrap:wrap;gap:6px}
        .vxs-mini{display:inline-flex;align-items:center;gap:5px;min-height:30px;padding:0 10px;border-radius:8px;border:1px solid #e5e0ee;background:#fff;color:#6d28d9;font-size:12px;font-weight:750;white-space:nowrap;text-decoration:none;cursor:pointer}
        .vxs-mini:hover{border-color:#a78bfa;background:#faf5ff}.vxs-mini svg{width:14px;height:14px}.vxs-mini-go{display:none}
        @media(max-width:1100px){.vxs-tabs{grid-template-columns:repeat(4,minmax(0,1fr))}
            .vxs-item{grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"buyer status" "show show" "track track";gap:8px 12px;padding:14px 16px}
            .vxs-item .c-buyer{grid-area:buyer}.vxs-item .c-status{grid-area:status;text-align:right}.vxs-item .c-show{grid-area:show;padding-left:44px}.vxs-item .c-track{grid-area:track;padding-left:44px}.vxs-item .c-go{display:none}
            .vxs-item .c-show .vxs-strong{white-space:normal;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow-wrap:anywhere}
            .vxs-track>div:first-child{flex:1 1 100%}.vxs-mini-go{display:inline-flex}.vxs-mini{min-height:36px;padding:0 12px;font-size:13px}}
        @media(max-width:760px){.vxs-row{grid-template-columns:1fr}.vxs-seg{display:flex;width:100%}.vxs-seg button{flex:1;padding:0 6px}
            .vxs-chips{flex-wrap:wrap;overflow:visible}
            .vxs-tabs{gap:6px;grid-template-columns:repeat(3,minmax(0,1fr))}.vxs-tab{padding:8px;gap:4px;border-radius:12px}.vxs-tab span{font-size:11px;gap:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.vxs-tab span svg{width:13px;height:13px;flex:none}.vxs-tab strong{font-size:17px}
            .vxs-filters{padding:12px}.vxs-list-head{padding:12px 14px}.vxs-item{padding:12px 14px}
            .vxs-item .c-show,.vxs-item .c-track{padding-left:0}
            .vxs-field,.vxs-pick-search input,.vxs input[type=search]{font-size:16px!important}
            .vxs-drawer-head,.vxs-drawer-body{padding-left:16px;padding-right:16px}}
        .dark .vxs{--vxs-line:#3b3448;--vxs-soft:#231d30;--vxs-ink:#f5f3ff;--vxs-muted:#a8a3b8;color:#e5e7eb}
        .vxs-pick{position:relative}.vxs-pick-btn{display:flex;align-items:center;gap:8px;text-align:left;cursor:pointer}.vxs-pick-val{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.vxs-pick-caret{width:16px;height:16px;color:#94a3b8;flex:none}
        .vxs-pick-panel{position:absolute;z-index:40;left:0;top:calc(100% + 6px);width:max(100%,380px);max-width:calc(100vw - 32px);background:#fff;border:1px solid #dcd7e7;border-radius:12px;box-shadow:0 12px 32px rgba(15,23,42,.16);overflow:hidden}
        .vxs-pick-search{position:relative;padding:8px;border-bottom:1px solid #eee9f4}.vxs-pick-search svg{position:absolute;z-index:1;pointer-events:none;left:20px;top:50%;width:16px;height:16px;transform:translateY(-50%);color:#94a3b8}.vxs-pick-search input{width:100%;height:36px;border:1px solid #dcd7e7;border-radius:8px;padding:0 10px 0 34px!important;font-size:13px;background:transparent;color:inherit}@media(max-width:640px){.vxs-pick-panel{width:100%;max-width:none}}
        .vxs-pick-list{max-height:340px;overflow-y:auto;padding:4px}.vxs-pick-opt{display:flex;width:100%;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;text-align:left;background:none;border:0;cursor:pointer;color:inherit}
        .vxs-pick-opt[data-hi=true]{background:#f5f3ff}.vxs-pick-opt[aria-selected=true]{background:#ede9fe}.vxs-pick-opt[aria-selected=true] .vxs-pick-title{color:#6d28d9}
        .vxs-pick-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}.vxs-pick-title{font-size:13px;font-weight:600;line-height:1.35;overflow-wrap:anywhere;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}.vxs-pick-meta{font-size:12px;color:#64748b}
        .vxs-pick-count{flex:none;font-size:12px;font-weight:600;color:#475569;background:#f1f5f9;border-radius:999px;padding:2px 8px}.vxs-pick-all{border-bottom:1px solid #eee9f4;border-radius:8px 8px 0 0;margin-bottom:4px}.vxs-pick-empty{padding:16px;text-align:center;font-size:13px;color:#64748b}
        .dark .vxs-pick-panel{background:#1c1727;border-color:#3b3448}.dark .vxs-pick-search,.dark .vxs-pick-all{border-color:#3b3448}.dark .vxs-pick-search input{border-color:#3b3448}.dark .vxs-pick-opt[data-hi=true]{background:#2a2338}.dark .vxs-pick-opt[aria-selected=true]{background:#33284a}.dark .vxs-pick-opt[aria-selected=true] .vxs-pick-title{color:#c4b5fd}.dark .vxs-pick-count{background:#2a2338;color:#cbd5e1}.dark .vxs-pick-meta{color:#94a3b8}
        .dark .vxs-panel,.dark .vxs-tab,.dark .vxs-chip,.dark .vxs-field,.dark .vxs-btn,.dark .vxs-icon-btn,.dark .vxs-mini,.dark .vxs-drawer,.dark .vxs-facts div{background:#1c1727;border-color:#3b3448;color:#e5e7eb}
        .dark .vxs-chip[aria-pressed=true],.dark .vxs-btn-primary{background:var(--vxs-accent);color:#fff}
        .dark .vxs-seg{background:#15111e;border-color:#3b3448}.dark .vxs-seg button[aria-pressed=true]{background:#2a2338}
        .dark .vxs-showbar{background:#211a30;border-color:#3b3448}.dark .vxs-item.is-open{background:#271f37}
        .dark .vxs-tab[aria-pressed=true]{background:#271f37}.dark .vxs-status{background:rgba(255,255,255,.06)}
        .dark .vxs-chan{background:#2a2338;color:#d4d4d8}.dark .vxs-track code{color:#d4d4d8}.dark .vxs-avatar{background:#2e2542;color:#c4b5fd}
        .vxs{gap:10px;grid-template-columns:minmax(0,1fr)}
        .vxs-head{justify-content:flex-end;margin:0}
        .vxs-tabs{display:flex;overflow-x:auto;gap:3px;padding:4px;border:1px solid var(--vxs-line);border-radius:9px;background:var(--vxs-soft)}
        .vxs .vxs-tab{flex:1 0 auto;flex-direction:row;align-items:center;justify-content:center;padding:9px 10px;border:0;border-radius:6px;gap:8px}
        .vxs .vxs-tab strong{font-size:13px}
        .vxs .vxs-tab[aria-pressed=true]{background:#6d28d9;box-shadow:none}
        .vxs .vxs-tab[aria-pressed=true] :is(span,strong,svg){color:white}
        .vxs .vxs-panel{border-radius:9px}
        .vxs-filters{padding:10px;gap:8px;grid-template-columns:minmax(0,1fr)}
        .vxs-filters .vxs-label,.vxs-avatar,.vxs-columns{display:none}
        .vxs-chips{flex-wrap:nowrap;overflow:auto}
        .vxs .vxs-field,.vxs .vxs-seg{height:36px}
        .vxs-more{align-items:center;flex-wrap:wrap;gap:5px;font-size:12px;padding:10px}
        .vxs-more span{margin-right:auto}
        .vxs-more select{background:var(--vxs-soft);border:1px solid var(--vxs-line);border-radius:6px;padding:6px}
        .vxs .vxs-chip{flex-wrap:nowrap;white-space:nowrap}
        .vxs-item .vxs-link{font-size:12px;white-space:nowrap}
        .vxs .vxs-status{padding:3px 7px}
        .vxs-acts{justify-content:flex-end;align-items:center}
        .vxs-acts .vxs-btn,.vxs-more .vxs-btn{min-height:30px;padding:0 10px;border-radius:6px}
        .vxs .vxs-track{flex-wrap:nowrap}
        .vxs-track code{display:block}
        .vxs .vxs-item .c-show{padding-left:0}
        @media(min-width:1101px){
            .vxs-columns,.vxs .vxs-item{display:grid;grid-template-columns:1fr 1.55fr 1.25fr 85px 105px 125px 115px;align-items:center;gap:9px;padding:5px 12px}
            .vxs-columns{font-size:12px;font-weight:700;background:var(--vxs-soft);padding-block:10px}
            .vxs-columns button{text-align:left}
            .vxs-columns span:last-child{text-align:right}
        }
        @media(max-width:1100px){
            .vxs .vxs-item{grid-template-areas:"buyer status" "show show" "track label" "updated actions";padding:10px 12px}
            .vxs-item .c-label{grid-area:label;text-align:right}
            .vxs-item .c-update{grid-area:updated}
            .vxs-item .vxs-acts{grid-area:actions}
            .vxs-track>div:first-child{flex:1 1 auto}
        }
    </style>

    <div class="vxs" wire:poll.visible.30s x-data="{ copied: null, copy(text, id) { navigator.clipboard?.writeText(text); this.copied = id; setTimeout(() => this.copied = null, 1400); } }">
        <div class="vxs-head">
            <span class="vxs-live"><i></i> Live · updates every 30s</span>
            <button class="vxs-btn" wire:click="$refresh" wire:loading.attr="disabled"><x-filament::icon icon="heroicon-o-arrow-path"/> Refresh</button>
        </div>

        {{-- Status tabs --}}
        <section class="vxs-tabs" aria-label="Shipment status">
            @foreach($tabs as $key => $label)
                @php $count = $key === 'all' ? $allCount : ($totals[$key] ?? 0); @endphp
                <button type="button" class="vxs-tab t-{{ $key }}" wire:click="$set('status', '{{ $key }}')" aria-pressed="{{ $this->status === $key ? 'true' : 'false' }}">
                    <span><x-filament::icon :icon="$tabIcons[$key]" /> {{ $label === 'Failed' ? 'Problems' : $label }}</span>
                    <strong>{{ number_format($count) }}</strong>
                </button>
            @endforeach
        </section>

        {{-- Filters --}}
        <section class="vxs-panel vxs-filters" aria-label="Filters">
            @if(count($channels) > 0 || $this->channel !== 'all')
                <div>
                    <p class="vxs-label">Channel</p>
                    <div class="vxs-chips" role="group" aria-label="Channel">
                        <button type="button" class="vxs-chip" wire:click="$set('channel', 'all')" aria-pressed="{{ $this->channel === 'all' ? 'true' : 'false' }}">All channels <small>{{ number_format(array_sum(array_column($channels, 'count'))) }}</small></button>
                        @foreach($channels as $c)
                            <button type="button" class="vxs-chip" wire:key="chan-{{ $c['id'] }}" wire:click="$set('channel', '{{ $c['id'] }}')" aria-pressed="{{ $this->channel === (string) $c['id'] ? 'true' : 'false' }}">{{ $c['name'] }} <small>{{ number_format($c['count']) }}</small></button>
                        @endforeach
                    </div>
                </div>
            @endif
            <div class="vxs-row">
                <div>
                    <p class="vxs-label">Search</p>
                    <div class="vxs-search">
                        <x-filament::icon icon="heroicon-m-magnifying-glass" />
                        <input class="vxs-field" type="search" wire:model.live.debounce.400ms="search" placeholder="Buyer, tracking #, order or show" aria-label="Search shipments">
                    </div>
                </div>
                <div>
                    <p class="vxs-label">Show</p>
                    @php
                        $channelNames = collect($channels)->pluck('name', 'id');
                        $showOptions = $recentShows->map(fn ($r) => [
                            'id' => (string) $r->id,
                            'date' => $r->show_date?->format('D, M j') ?? '',
                            'title' => $r->title ?: 'Untitled show',
                            'channel' => $this->channel === 'all' ? ($channelNames[$r->whatnot_channel_id] ?? '') : '',
                            'count' => (int) $r->shipments_count,
                        ])->values();
                    @endphp
                    <div class="vxs-pick" data-native-select wire:key="show-pick-{{ md5($showOptions->toJson()) }}"
                        x-data="{
                            open: false, q: '', hi: 0,
                            shows: @js($showOptions),
                            get current() { return this.shows.find(s => s.id === String($wire.showId)) },
                            get list() { const q = this.q.trim().toLowerCase(); return q ? this.shows.filter(s => (s.title + ' ' + s.date + ' ' + s.channel).toLowerCase().includes(q)) : this.shows },
                            toggle() { this.open = !this.open; if (this.open) { this.q = ''; this.hi = 0; this.$nextTick(() => this.$refs.q.focus()) } },
                            pick(id) { this.open = false; $wire.set('showId', id) },
                            move(d) { const n = this.list.length; if (!n) return; this.hi = (this.hi + d + n) % n; this.$nextTick(() => this.$refs.opts.querySelector('[data-hi=true]')?.scrollIntoView({ block: 'nearest' })) },
                        }"
                        @click.outside="open = false" @keydown.escape.stop="open = false">
                        <button type="button" class="vxs-field vxs-pick-btn" @click="toggle()" :aria-expanded="open" aria-haspopup="listbox" aria-label="Show">
                            <span class="vxs-pick-val" x-text="current ? current.date + ' · ' + current.title : 'All shows ({{ $recentShows->count() }})'">All shows ({{ $recentShows->count() }})</span>
                            <x-filament::icon icon="heroicon-m-chevron-up-down" class="vxs-pick-caret" />
                        </button>
                        <div class="vxs-pick-panel" x-show="open" x-transition.opacity.duration.100ms x-cloak role="listbox">
                            <div class="vxs-pick-search">
                                <x-filament::icon icon="heroicon-m-magnifying-glass" />
                                <input x-ref="q" type="search" x-model="q" @input="hi = 0" placeholder="Search shows…" aria-label="Search shows"
                                    @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" @keydown.enter.prevent="list[hi] && pick(list[hi].id)">
                            </div>
                            <div class="vxs-pick-list" x-ref="opts">
                                <button type="button" class="vxs-pick-opt vxs-pick-all" x-show="!q" @click="pick('all')" :aria-selected="!current">
                                    <span class="vxs-pick-main"><span class="vxs-pick-title">All shows</span><span class="vxs-pick-meta">Every show in this date range</span></span>
                                    <span class="vxs-pick-count">{{ number_format($recentShows->sum('shipments_count')) }}</span>
                                </button>
                                <template x-for="(s, i) in list" :key="s.id">
                                    <button type="button" class="vxs-pick-opt" @click="pick(s.id)" @mouseenter="hi = i" :data-hi="hi === i" :aria-selected="current && current.id === s.id">
                                        <span class="vxs-pick-main">
                                            <span class="vxs-pick-title" x-text="s.title"></span>
                                            <span class="vxs-pick-meta"><span x-text="s.date"></span><template x-if="s.channel"><span x-text="' · ' + s.channel"></span></template></span>
                                        </span>
                                        <span class="vxs-pick-count" x-text="s.count.toLocaleString()"></span>
                                    </button>
                                </template>
                                <p class="vxs-pick-empty" x-show="list.length === 0">No shows match “<span x-text="q"></span>”.</p>
                            </div>
                        </div>
                    </div>
                </div>
                <div>
                    <p class="vxs-label">Shows from</p>
                    <div class="vxs-seg" role="group" aria-label="Date range">
                        @foreach([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'] as $d => $label)
                            <button type="button" wire:click="$set('days', {{ $d }})" aria-pressed="{{ $this->days === $d ? 'true' : 'false' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            </div>
            @if($filtered)
                <div class="vxs-active">
                    <span>Filtered by</span>
                    @if($this->channel !== 'all')<span class="vxs-tag">{{ collect($channels)->firstWhere('id', (int) $this->channel)['name'] ?? 'Channel' }}<button type="button" wire:click="$set('channel', 'all')" aria-label="Clear channel">×</button></span>@endif
                    @if($selectedShow)<span class="vxs-tag">{{ \Illuminate\Support\Str::limit($selectedShow->title, 40) }}<button type="button" wire:click="$set('showId', 'all')" aria-label="Clear show">×</button></span>@endif
                    @if($this->status !== 'all')<span class="vxs-tag">{{ $buckets[$this->status] ?? $this->status }}<button type="button" wire:click="$set('status', 'all')" aria-label="Clear status">×</button></span>@endif
                    @if($this->search !== '')<span class="vxs-tag">“{{ \Illuminate\Support\Str::limit($this->search, 30) }}”<button type="button" wire:click="$set('search', '')" aria-label="Clear search">×</button></span>@endif
                    @if($this->days !== 30)<span class="vxs-tag">Last {{ $this->days === 365 ? 'year' : $this->days.' days' }}<button type="button" wire:click="$set('days', 30)" aria-label="Back to 30 days">×</button></span>@endif
                    <button type="button" class="vxs-link" wire:click="clearFilters">Clear all</button>
                </div>
            @endif
        </section>



        {{-- List --}}
        <section class="vxs-panel" style="overflow:hidden">
            @if($selectedShow)
                <div class="vxs-showbar">
                    <div><strong>{{ $selectedShow->title }}</strong><div class="vxs-small">{{ $selectedShow->show_date?->format('D, M j, Y') }} · {{ number_format($selectedShow->shipments_count) }} shipments</div></div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap">
                        <button type="button" class="vxs-btn" wire:click="refreshSelectedShow" wire:loading.attr="disabled" wire:target="refreshSelectedShow">
                            <x-filament::icon icon="heroicon-m-arrow-path" /> <span wire:loading.remove wire:target="refreshSelectedShow">Refresh from Whatnot</span><span wire:loading wire:target="refreshSelectedShow">Refreshing…</span>
                        </button>
                        @if($this->canOpenShippingDesk((int) $this->showId))
                            <a class="vxs-btn vxs-btn-primary" href="{{ \App\Filament\Resources\FulfillmentResource::getUrl('shipping', ['record' => (int) $this->showId]) }}"><x-filament::icon icon="heroicon-m-printer" /> Shipping &amp; Labels</a>
                        @endif
                    </div>
                </div>
            @endif
            <div class="vxs-columns">
                @foreach(['buyer_username'=>'Buyer / order', 'show'=>'Show / channel', 'tracking_number'=>'Carrier / tracking #', 'label'=>'Label', 'status'=>'Status', 'updated_at'=>'Last update', 'actions'=>'Actions'] as $key=>$heading)
                    @if(in_array($key,['show','label','actions']))
                        <span>{{ $heading }}</span>
                    @else
                        <button wire:click="sortShipments('{{ $key }}')">{{ $heading }} {{ $this->sortField === $key ? ($this->descending ? '↓' : '↑') : '↕' }}</button>
                    @endif
                @endforeach
            </div>
            <div class="vxs-items" role="list">
                @forelse($rows as $shipment)
                    @php
                        $bucket = \App\Filament\Pages\ShipmentOverview::bucket($shipment->status);
                        $payload = is_array($shipment->raw_payload) ? $shipment->raw_payload : [];
                        $docs = is_array($payload['documents'] ?? null) ? $payload['documents'] : [];
                        $hasLabel = (bool) \App\Filament\Resources\FulfillmentResource\Pages\ShippingDesk::safeDocumentUrl($docs['label_url'] ?? null);
                        $trackUrl = \App\Filament\Pages\ShipmentOverview::trackingUrl($shipment->carrier, $shipment->tracking_number);
                        $buyer = $shipment->buyer_username ?: 'Unknown buyer';
                    @endphp
                    <div role="listitem" wire:key="shipment-{{ $shipment->id }}" @class(['vxs-item', 'is-open' => $selectedShipment?->id === $shipment->id]) wire:click="selectShipment({{ $shipment->id }})">
                        <div class="vxs-buyer c-buyer">
                            <span class="vxs-avatar" aria-hidden="true">{{ mb_substr($buyer, 0, 1) }}</span>
                            <div style="min-width:0">
                                <span class="vxs-strong">{{ $buyer }}</span>
                                <span class="vxs-small">{{ $shipment->item_count ? $shipment->item_count.' '.\Illuminate\Support\Str::plural('item', $shipment->item_count) : 'Items unknown' }}{{ $shipment->whatnot_order_id ? ' · #'.$shipment->whatnot_order_id : '' }}</span>
                            </div>
                        </div>
                        <div class="c-show" style="min-width:0">
                            <span class="vxs-strong" style="font-weight:700">{{ $shipment->show?->title ?? 'Unknown show' }}</span>
                            <span class="vxs-small">@if($shipment->show?->channel)<span class="vxs-chan">{{ $shipment->show->channel->name }}</span>@endif{{ $shipment->show?->show_date?->format('M j, Y') }}</span>
                        </div>
                        <div class="c-track vxs-track">
                            @if($shipment->tracking_number)
                                <div style="min-width:0">
                                    <code title="{{ $shipment->tracking_number }}">{{ $shipment->tracking_number }}</code>
                                    <span class="vxs-small">{{ strtoupper($shipment->carrier ?: 'Carrier pending') }}</span>
                                </div>
                                <button class="vxs-mini" @click.stop="copy(@js($shipment->tracking_number), {{ $shipment->id }})" aria-label="Copy tracking number">
                                    <x-filament::icon icon="heroicon-m-clipboard-document" x-show="copied !== {{ $shipment->id }}" />
                                    <x-filament::icon icon="heroicon-m-check" x-show="copied === {{ $shipment->id }}" />
                                </button>
                            @else
                                <span class="vxs-small">Awaiting tracking</span>
                            @endif
                        </div>
                        <div class="c-label">
                            @if($hasLabel)
                                <button class="vxs-link" wire:click.stop="selectShipment({{ $shipment->id }})">Verify label</button>
                            @else
                                <span class="vxs-small">No label</span>
                            @endif
                        </div>
                        <div class="c-status">
                            <span class="vxs-status t-{{ $bucket }}"><i></i>{{ $bucket === 'failed' ? 'Problem' : $buckets[$bucket] }}</span>
                        </div>
                        <time class="vxs-small c-update" datetime="{{ $shipment->updated_at?->toIso8601String() }}">{{ $shipment->updated_at?->format('M j, Y g:i A') }}</time>
                        <div class="vxs-acts">
                            @if($trackUrl)
                                <a class="vxs-link" @click.stop href="{{ $trackUrl }}" target="_blank" rel="noopener noreferrer">Track ↗</a>
                            @endif
                            <button class="vxs-btn" wire:click.stop="selectShipment({{ $shipment->id }})" aria-label="View shipment for {{ $buyer }}">View</button>
                        </div>
                    </div>
                @empty
                    <div class="vxs-empty">
                        <x-filament::icon icon="heroicon-o-truck" />
                        <div>No shipments match.</div>
                        @if($filtered)<button type="button" class="vxs-link" style="margin-top:6px" wire:click="clearFilters">Clear filters</button>@endif
                    </div>
                @endforelse
            </div>
            <nav class="vxs-more" aria-label="Shipment pages" data-native-select>
                <span>{{ $matched ? ($page - 1) * $size + 1 : 0 }}–{{ ($page - 1) * $size + $rows->count() }} of {{ number_format($matched) }}</span>
                <button class="vxs-btn" wire:click="$set('shipmentPage', {{ $page - 1 }})" @disabled($page === 1) aria-label="Previous page">‹</button>
                @foreach(collect([1, $page-1, $page, $page+1, $last])->filter(fn($n) => $n > 0 && $n <= $last)->unique() as $number)
                    <button @class(['vxs-btn','vxs-btn-primary'=>$number === $page]) wire:click="$set('shipmentPage', {{ $number }})" @if($number === $page) aria-current="page" @endif>{{ $number }}</button>
                @endforeach
                <button class="vxs-btn" wire:click="$set('shipmentPage', {{ $page + 1 }})" @disabled($page === $last) aria-label="Next page">›</button>
                <select wire:model.live="perPage" aria-label="Shipments per page">
                    @foreach([10,25,50,100] as $n)<option value="{{ $n }}">{{ $n }} per page</option>@endforeach
                </select>
            </nav>
        </section>

        {{-- Details drawer --}}
        @if($selectedShipment)
            @php
                $sBucket = \App\Filament\Pages\ShipmentOverview::bucket($selectedShipment->status);
                $labelPayload = is_array($selectedShipment->raw_payload) ? $selectedShipment->raw_payload : [];
                $labelDocs = is_array($labelPayload['documents'] ?? null) ? $labelPayload['documents'] : [];
                $labelAvailable = (bool) \App\Filament\Resources\FulfillmentResource\Pages\ShippingDesk::safeDocumentUrl($labelDocs['label_url'] ?? null);
                $labelPreviewUrl = $labelAvailable ? route('fulfillment.shipment-label', ['shipment' => $selectedShipment->id]) : null;
                $sTrackUrl = \App\Filament\Pages\ShipmentOverview::trackingUrl($selectedShipment->carrier, $selectedShipment->tracking_number);
                $events = $this->shipmentHistory($selectedShipment->id);
            @endphp
            <div class="vxs-backdrop" wire:click="$set('selectedShipmentId', null)" aria-hidden="true"></div>
            <aside class="vxs-drawer" role="dialog" aria-modal="true" aria-label="Shipment details" x-on:keydown.escape.window="$wire.set('selectedShipmentId', null)" wire:key="drawer-{{ $selectedShipment->id }}">
                <div class="vxs-drawer-head">
                    <div style="min-width:0">
                        <span class="vxs-status t-{{ $sBucket }}"><i></i>{{ $sBucket === 'failed' ? 'Problem' : $buckets[$sBucket] }}</span>
                        <h2 style="margin-top:8px">{{ $selectedShipment->buyer_username ?: 'Unknown buyer' }}</h2>
                        <span class="vxs-small" style="white-space:normal">{{ $selectedShipment->show?->title }} · {{ $selectedShipment->show?->show_date?->format('M j, Y') }}{{ $selectedShipment->show?->channel ? ' · '.$selectedShipment->show->channel->name : '' }}</span>
                    </div>
                    <button type="button" class="vxs-mini" style="min-height:34px" wire:click="$set('selectedShipmentId', null)"><x-filament::icon icon="heroicon-m-x-mark" /> Close</button>
                </div>
                <div class="vxs-drawer-body">
                    <dl class="vxs-facts">
                        <div style="grid-column:1/-1"><dt>Tracking number</dt><dd style="display:flex;align-items:center;gap:6px;justify-content:space-between">
                            <span style="font-family:ui-monospace,monospace">{{ $selectedShipment->tracking_number ?: 'Not available yet' }}</span>
                            @if($selectedShipment->tracking_number)
                                <span style="display:flex;gap:6px">
                                    <button type="button" class="vxs-mini" x-on:click="copy(@js($selectedShipment->tracking_number), 'd')"><x-filament::icon icon="heroicon-m-clipboard-document" x-show="copied !== 'd'" /><x-filament::icon icon="heroicon-m-check" x-show="copied === 'd'" x-cloak /> <span x-text="copied === 'd' ? 'Copied' : 'Copy'">Copy</span></button>
                                    @if($sTrackUrl)<a class="vxs-btn" style="min-height:28px" href="{{ $sTrackUrl }}" target="_blank" rel="noopener noreferrer">Track <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" /></a>@endif
                                </span>
                            @endif
                        </dd></div>
                        <div><dt>Carrier</dt><dd>{{ $selectedShipment->carrier ? strtoupper($selectedShipment->carrier) : 'Not available' }}</dd></div>
                        <div><dt>Items</dt><dd>{{ $selectedShipment->item_count ?? 'Unknown' }}</dd></div>
                        <div><dt>Order</dt><dd>{{ $selectedShipment->whatnot_order_id ? '#'.$selectedShipment->whatnot_order_id : '—' }}</dd></div>
                        <div><dt>Shipping cost</dt><dd>{{ $selectedShipment->shipping_cost !== null ? '$'.number_format((float) $selectedShipment->shipping_cost, 2) : '—' }}</dd></div>
                        <div><dt>Created on Whatnot</dt><dd>{{ $selectedShipment->created_at_whatnot?->format('M j, g:i A') ?? '—' }}</dd></div>
                        <div><dt>Last update</dt><dd>{{ $selectedShipment->updated_at?->format('M j, g:i A') }}</dd></div>
                    </dl>

                    <div>
                        <h3 class="vxs-section-title">Status history</h3>
                        @if($events->isEmpty())
                            <p class="vxs-small" style="white-space:normal">No status changes recorded yet. Current status: {{ $selectedShipment->status ?: 'pending' }}.</p>
                        @else
                            <ol class="vxs-timeline">
                                @foreach($events as $e)
                                    @php $eb = \App\Filament\Pages\ShipmentOverview::bucket($e->status); @endphp
                                    <li class="t-{{ $eb }}"><i></i><div><b>{{ $eb === 'failed' ? 'Problem' : $buckets[$eb] }}</b><small>{{ \Illuminate\Support\Carbon::parse($e->observed_at)->format('M j, g:i A') }} · {{ $e->status }}</small></div></li>
                                @endforeach
                            </ol>
                        @endif
                    </div>

                    <div class="vxs-verify" x-data="{ verified: false, open: false, url: @js($labelPreviewUrl) }" wire:key="shipment-label-{{ $selectedShipment->id }}">
                        <h3 class="vxs-section-title">Verify buyer &amp; label</h3>
                        <p class="vxs-small" style="white-space:normal;margin-bottom:10px">Confirm the buyer and tracking number match the package before printing.</p>
                        <label style="display:flex;gap:9px;align-items:center;font-size:13px;font-weight:700"><input type="checkbox" x-model="verified" style="width:17px;height:17px"> Buyer {{ $selectedShipment->buyer_username ?: 'Unknown' }} and tracking verified</label>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px">
                            @if($labelAvailable)
                                <button type="button" class="vxs-btn vxs-btn-primary" :disabled="!verified" @click="open=true"><x-filament::icon icon="heroicon-m-printer" /> Preview &amp; print label</button>
                            @else
                                <span class="vxs-small" style="white-space:normal">No printable Whatnot label for this shipment yet. Refresh the show from Whatnot or check Shipping &amp; Labels.</span>
                            @endif
                            @if($this->canOpenShippingDesk((int) $selectedShipment->show_id))
                                <a class="vxs-btn" href="{{ \App\Filament\Resources\FulfillmentResource::getUrl('shipping', ['record' => $selectedShipment->show_id]) }}">Show shipping workspace</a>
                            @endif
                        </div>
                        <template x-if="open && url">
                            <div role="dialog" aria-modal="true" aria-label="Shipping label preview" @keydown.escape.window.stop="open=false" style="position:fixed;inset:0;z-index:99999;background:rgba(17,12,35,.75);display:flex;align-items:center;justify-content:center;padding:16px" @click.self="open=false">
                                <div style="background:#fff;border-radius:15px;width:min(900px,100%);height:min(92vh,900px);display:flex;flex-direction:column;overflow:hidden">
                                    <div style="padding:12px 16px;display:flex;justify-content:space-between;align-items:center;gap:12px">
                                        <strong>Label · {{ $selectedShipment->buyer_username ?: 'Unknown buyer' }}</strong>
                                        <div style="display:flex;gap:8px"><a class="vxs-btn" :href="url" target="_blank" rel="noopener noreferrer">Open / print in browser</a><button type="button" class="vxs-btn" @click="open=false">Close</button></div>
                                    </div>
                                    <iframe :src="url" title="Whatnot shipping label PDF or image" style="width:100%;flex:1;border:0;background:#f8fafc"></iframe>
                                </div>
                            </div>
                        </template>
                    </div>
                    <p class="vxs-small" style="white-space:normal">Tracking and Whatnot labels show here even before a show reaches the packing queue. Shipping &amp; Labels appears only for packing-ready shows.</p>
                </div>
            </aside>
        @endif
    </div>
</x-filament-panels::page>
