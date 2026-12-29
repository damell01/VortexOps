<x-filament-panels::page>
@php
    $payload = $this->calendarPayload();
    $stats = $this->monthStats;
    // Show management (add, assign, unassigned queue): admins and show supervisors.
    $isAdmin = auth()->user()?->canManageShows();
    $canAddShow = $this->canAddShow();
    $todayIso = today()->toDateString();
    $hourPx = 52;
@endphp
{{--
    One data set, four renderings. Desktop (≥768px) renders Month / Week / List /
    Day server-side; the phone layout and the show drawer render from the same
    presented shows as JSON, so opening a show or swiping days is instant.
    wire:key carries a hash of that JSON: when the data changes, Alpine starts
    over from the new payload rather than holding stale shows.
--}}
<div class="vx-cal"
     wire:key="vx-cal-{{ $viewMode }}-{{ md5(json_encode($payload)) }}"
     x-data="{
        d: @js($payload),
        by: {}, sel: null, openId: null, full: false, filters: false, slide: '', packingDrag: null, packingTarget: null,
        async dropPacking(id) { const worker = this.packingDrag; this.packingDrag = null; this.packingTarget = null; if (worker === null || !this.d.shows[id]?.canReservePacking) return; await $wire.dropPackingAssignment(id, worker === 0 ? null : worker) },
        mview: window.__vxShowsMview || 'cards', tx: 0, ty: 0, sy: 0,
        init() {
            const by = {};
            Object.values(this.d.shows).forEach(s => (by[s.date] ||= []).push(s));
            Object.values(by).forEach(a => a.sort((x, y) => x.sort - y.sort));
            this.by = by;
            this.sel = this.d.anchor;
            this.$watch('mview', v => window.__vxShowsMview = v);
        },
        get show() { return this.openId ? this.d.shows[this.openId] : null },
        open(id) { this.openId = id; this.full = false },
        close() { this.openId = null; this.full = false },
        day(s) { return this.by[s] || [] },
        pick(s) { this.sel = s },
        dayLine(s) { const n = this.day(s).length; const live = this.day(s).filter(p => p.state === 'live').length; return n + (n === 1 ? ' show' : ' shows') + (live ? ' · ' + live + ' live now' : '') },
        dt(s) { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d) },
        iso(x) { return x.getFullYear() + '-' + String(x.getMonth() + 1).padStart(2, '0') + '-' + String(x.getDate()).padStart(2, '0') },
        add(s, n) { const x = this.dt(s); x.setDate(x.getDate() + n); return this.iso(x) },
        fmt(s, o) { return this.dt(s).toLocaleDateString('en-US', o) },
        select(s, dir = 0) {
            if (s < this.d.from || s > this.d.to) { $wire.goToDate(s); return }
            this.slide = dir > 0 ? 'vx-in-right' : (dir < 0 ? 'vx-in-left' : '');
            this.sel = s;
            $wire.anchor = s;
        },
        weekDays() {
            const start = this.add(this.sel, -this.dt(this.sel).getDay());
            return [0, 1, 2, 3, 4, 5, 6].map(i => { const s = this.add(start, i); return { s, wd: this.fmt(s, { weekday: 'short' }), n: this.dt(s).getDate(), count: this.day(s).length } });
        },
        monthCells() {
            const x = this.dt(this.sel), first = new Date(x.getFullYear(), x.getMonth(), 1), last = new Date(x.getFullYear(), x.getMonth() + 1, 0);
            const start = this.add(this.iso(first), -first.getDay()), total = Math.ceil((first.getDay() + last.getDate()) / 7) * 7;
            return Array.from({ length: total }, (_, i) => { const s = this.add(start, i); return { s, n: this.dt(s).getDate(), out: this.dt(s).getMonth() !== x.getMonth(), count: this.day(s).length } });
        },
        step(n) {
            if (this.mview === 'month') { const x = this.dt(this.sel); this.select(this.iso(new Date(x.getFullYear(), x.getMonth() + n, 1)), n) }
            else this.select(this.add(this.sel, 7 * n), n);
        },
        ts(e) { this.tx = e.touches[0].clientX; this.ty = e.touches[0].clientY },
        te(e, fn) { const dx = e.changedTouches[0].clientX - this.tx, dy = e.changedTouches[0].clientY - this.ty; if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) fn(dx < 0 ? 1 : -1) },
        addOn(date, time = null) { if (this.d.canAdd) $wire.mountAction('addShow', time ? { date, time } : { date }) },
        addAt(date, e, first) {
            const m = first * 60 + Math.floor(e.offsetY / {{ $hourPx }} * 2) * 30;
            this.addOn(date, String(Math.floor(m / 60) % 24).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'));
        },
        ds(e) { this.sy = e.touches[0].clientY },
        de(e) { const dy = e.changedTouches[0].clientY - this.sy; if (dy < -50) this.full = true; else if (dy > 70) { if (this.full) this.full = false; else this.close() } },
     }"
     x-on:keydown.escape.window="close()">

<style>
/* Shows Overview: compact operational gallery, preserving the light app theme. */
.vx-packing-tray{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 16px;border-bottom:1px solid var(--vx-line);font-size:.75rem}.vx-packing-chip{cursor:grab;border:1px solid var(--vx-line);border-radius:8px;padding:5px 9px;background:var(--vx-soft);color:var(--vx-text);font-weight:650}.vx-packing-chip:active{cursor:grabbing}.vx-packing-target{outline:2px solid var(--vx-p)!important;outline-offset:-2px}.vx-packing-name{font-size:.67rem;font-weight:650;color:var(--vx-muted)}
.vx-ops-sync-panel{margin:10px 16px 0;border:1px solid #e9e2f4;border-radius:12px;background:#faf7ff}
.vx-ops-sync-toggle{display:flex;align-items:center;gap:8px;width:100%;padding:10px 12px;text-align:left;color:#5b21b6;font-size:.75rem;font-weight:750}
.vx-ops-sync-toggle>svg:last-child{margin-left:auto}
.vx-ops-sync-details{padding:0 12px 12px}
.vx-ops-sync-details pre{white-space:pre-wrap;max-height:240px;overflow:auto;background:#fff;border:1px solid #ede9fe;border-radius:8px;padding:10px;font-size:.7rem;color:#334155}
.vx-d .vx-cards-wrap{max-height:none;overflow:visible;padding:8px 16px 20px}
.vx-d .vx-cards-grid{grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.vx-d .vx-scard-cover{aspect-ratio:16/8}
.vx-d .vx-scard-body{padding:11px 13px 13px;gap:7px}
.vx-d .vx-scard-title{font-size:.85rem;min-height:2.1em}
.vx-d .vx-scard-nums{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:4px}
.vx-d .vx-scard-nums>span{display:flex;flex-direction:column;gap:2px}
.vx-d .vx-scard-nums b{font-size:.86rem;font-variant-numeric:tabular-nums}
.vx-ops-sync-pending{font-size:.72rem;color:#a16207;font-weight:750;padding-top:8px;border-top:1px solid #f1eaf9}
.vx-d .vx-scard-footer{display:flex;align-items:center;justify-content:space-between;border-top:1px solid #f1eaf9;padding-top:9px;margin-top:2px;color:#6d28d9;font-size:.72rem;font-weight:800}
.vx-d .vx-scard-footer svg{width:15px;height:15px}
@media(max-width:1200px){.vx-d .vx-cards-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:950px){.vx-d .vx-cards-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}

.vx-cal{--vx-bg:#fff;--vx-soft:#f8fafc;--vx-line:#e5e7eb;--vx-line2:#f1f5f9;--vx-text:#0f172a;--vx-muted:#64748b;--vx-faint:#94a3b8;--vx-p:var(--primary-600,#6d28d9);--vx-p-soft:color-mix(in srgb,var(--vx-p) 9%,transparent);min-width:0;color:var(--vx-text)}
.dark .vx-cal{--vx-bg:#0f172a;--vx-soft:#111c2f;--vx-line:#253247;--vx-line2:#1b2638;--vx-text:#e5e7eb;--vx-muted:#94a3b8;--vx-faint:#64748b}
.vx-mcards{display:flex;flex-direction:column;gap:6px}
.vx-mcards-day{scroll-margin-top:120px}
.vx-mcards-row{display:flex;gap:12px;overflow-x:auto;scroll-snap-type:x mandatory;padding:2px 2px 12px;-webkit-overflow-scrolling:touch;scrollbar-width:none;overscroll-behavior-x:contain}
.vx-mcards-row::-webkit-scrollbar{display:none}
.vx-mcards-row .vx-scard{flex:0 0 78%;max-width:300px;scroll-snap-align:start}
.vx-mcards-row .vx-scard:first-of-type:last-of-type{flex-basis:100%;max-width:none}
.vx-cards-wrap{padding:6px 16px 18px;max-height:calc(100vh - 220px);overflow-y:auto;scroll-padding-top:4px}
.vx-cards-day{padding-top:12px}
.vx-cards-h{display:flex;align-items:baseline;justify-content:space-between;gap:8px;margin:0 0 10px;font-size:.82rem;font-weight:800;position:sticky;top:0;z-index:2;background:var(--vx-bg);padding:6px 0}
.vx-cards-h span{font-size:.72rem;font-weight:600;color:var(--vx-muted)}
.vx-cards-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px}
.vx-scard{display:flex;flex-direction:column;text-align:left;border:1px solid var(--vx-line);border-radius:16px;overflow:hidden;background:var(--vx-bg);transition:transform .15s,box-shadow .15s,border-color .15s;min-width:0}
.vx-scard:hover{transform:translateY(-2px);border-color:color-mix(in srgb,var(--c) 45%,var(--vx-line));box-shadow:0 14px 30px -18px color-mix(in srgb,var(--c) 70%,transparent)}
.vx-scard:focus-visible{outline:2px solid var(--vx-p);outline-offset:2px}
.vx-scard.cancelled{opacity:.6}
.vx-scard-cover{position:relative;display:block;aspect-ratio:16/10;background:linear-gradient(135deg,color-mix(in srgb,var(--c) 35%,#0f172a),color-mix(in srgb,var(--c) 75%,#fff 10%));overflow:hidden}
.vx-scard-cover img{width:100%;height:100%;object-fit:cover;display:block}
.vx-scard-ph{position:absolute;inset:0;display:grid;place-items:center;font-size:2.6rem;font-weight:900;color:rgba(255,255,255,.85)}
.vx-scard-cover .vx-pill{position:absolute;top:8px;left:8px;box-shadow:0 2px 8px rgba(0,0,0,.25)}
.vx-scard-time{position:absolute;right:8px;bottom:8px;padding:3px 8px;border-radius:999px;background:rgba(15,23,42,.72);color:#fff;font-size:.7rem;font-weight:700}
.vx-scard-body{display:flex;flex-direction:column;gap:5px;padding:10px 12px 12px;min-width:0}
.vx-scard-title{font-weight:800;font-size:.86rem;line-height:1.25;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.vx-scard-meta{display:flex;align-items:center;gap:6px;font-size:.72rem;color:var(--vx-muted);min-width:0}
.vx-scard-meta .vx-cdot{flex:none}
.vx-scard-meta .vx-av{width:18px;height:18px;font-size:.6rem;flex:none}
.vx-scard-nums{display:flex;flex-wrap:wrap;gap:4px 10px;margin-top:2px;padding-top:7px;border-top:1px solid var(--vx-line2);font-size:.7rem;color:var(--vx-muted)}
.vx-scard-nums b{color:var(--vx-text)}
@media (prefers-reduced-motion: reduce){.vx-scard{transition:none}.vx-scard:hover{transform:none}}
.vx-cal [x-cloak]{display:none!important}
.vx-cal .vx-card{background:var(--vx-bg);border:1px solid var(--vx-line);border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.vx-cal button{cursor:pointer;touch-action:manipulation}
.vx-cal button:focus-visible,.vx-cal a:focus-visible{outline:3px solid #8b5cf6;outline-offset:2px}
.vx-cal button:disabled{opacity:.55;cursor:not-allowed}
@media(prefers-reduced-motion:reduce){.vx-drawer{transition:none!important}.vx-cal *{scroll-behavior:auto!important}}
.vx-d{display:block}.vx-m{display:none}
@media(max-width:767px){.vx-d{display:none}.vx-m{display:block}}
/* KPI strip */
.vx-kstrip{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));margin-bottom:14px;background:var(--vx-bg);border:1px solid var(--vx-line);border-radius:14px;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.vx-kcell{display:flex;flex-direction:column;gap:2px;padding:12px 18px;min-width:0;border-left:1px solid var(--vx-line2)}
.vx-kcell:first-child{border-left:0}
.vx-kcell .l{font-size:.74rem;font-weight:600;color:var(--vx-muted)}
.vx-kcell .v{font-size:1.3rem;font-weight:800;line-height:1.2;white-space:nowrap}
.vx-kcell .v small{font-size:.78rem;font-weight:600;color:var(--vx-muted)}
.vx-kcell .s{font-size:.72rem;color:var(--vx-faint)}
.vx-kbar{display:block;height:6px;margin-top:7px;border-radius:999px;background:var(--vx-line2);overflow:hidden}
.vx-kbar i{display:block;height:100%;border-radius:999px;background:#16a34a}
.vx-unassigned-bar{display:none;align-items:center;gap:10px;width:100%;margin-bottom:12px;padding:10px 12px;border-radius:12px;border:1px solid #fed7aa;background:#fff7ed;color:#9a3412;font-size:.82rem;font-weight:700;text-align:left}
.vx-unassigned-bar .n{display:inline-grid;place-items:center;min-width:22px;height:20px;padding:0 7px;border-radius:999px;background:#ea580c;color:#fff;font-size:.72rem}
.vx-unassigned-bar .go{margin-left:auto}
.dark .vx-unassigned-bar{background:#2a1606;border-color:#7c2d12;color:#fdba74}
@media(max-width:767px){
 .vx-unassigned-bar.vx-m-flex{display:flex}
 .vx-kstrip{background:transparent;border:0;box-shadow:none;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
 .vx-kcell{border:1px solid var(--vx-line);border-radius:12px;background:var(--vx-bg);padding:10px 12px}
 .vx-kcell .v{font-size:1.15rem}
}
/* Toolbar */
.vx-bar{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:14px 16px;border-bottom:1px solid var(--vx-line)}
.vx-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:0 12px;border:1px solid var(--vx-line);border-radius:10px;background:var(--vx-bg);font-size:.8rem;font-weight:600;color:var(--vx-text)}
.vx-btn:hover{background:var(--vx-soft)}.vx-btn.ic{width:36px;padding:0}
.vx-btn.on{border-color:var(--vx-p);color:var(--vx-p);background:var(--vx-p-soft)}
.vx-btn.primary{background:var(--vx-p);border-color:var(--vx-p);color:#fff}
.vx-title{font-size:1.35rem;font-weight:800;letter-spacing:-.01em;margin:0 6px}
.vx-seg{display:inline-flex;border:1px solid var(--vx-line);border-radius:10px;overflow:hidden;background:var(--vx-bg)}
.vx-seg button{min-height:34px;padding:0 16px;font-size:.8rem;font-weight:600;color:var(--vx-muted);border-left:1px solid var(--vx-line)}
.vx-seg button:first-child{border-left:0}.vx-seg button.on{background:var(--vx-p);color:#fff}
.vx-badge{display:inline-grid;place-items:center;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:var(--vx-p);color:#fff;font-size:.65rem;font-weight:800}
.vx-legend{display:flex;flex-wrap:wrap;gap:6px 14px;padding:10px 16px;border-bottom:1px solid var(--vx-line);font-size:.72rem;color:var(--vx-muted)}
.vx-dot{display:inline-block;width:8px;height:8px;border-radius:999px;flex:none}
.vx-chan{display:inline-flex;align-items:center;flex:none;max-width:10rem;padding:2px 8px;border-radius:999px;font-size:.68rem;font-weight:700;line-height:1.35;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;background:color-mix(in srgb,var(--c) 14%,transparent);color:color-mix(in srgb,var(--c) 58%,#000);border:1px solid color-mix(in srgb,var(--c) 30%,transparent)}
.dark .vx-chan{color:color-mix(in srgb,var(--c) 55%,#fff);background:color-mix(in srgb,var(--c) 22%,transparent)}
.vx-chan.none{--c:#94a3b8}
.vx-acard .tm{white-space:nowrap}.vx-acard .vx-chan{flex:0 1 auto;min-width:0}
/* Channel toggles: click a pill to hide or show that channel. */
.vx-legend{align-items:center}
.vx-ctog{display:inline-flex;align-items:center;gap:2px}
button.vx-chan{cursor:pointer;gap:5px;min-height:26px;padding:3px 10px;max-width:14rem;font-size:.72rem}
button.vx-chan:focus-visible,.vx-only:focus-visible,.vx-showall:focus-visible{outline:2px solid var(--vx-p);outline-offset:2px}
button.vx-chan .n{font-weight:600;opacity:.75}
button.vx-chan.off{background:transparent;color:var(--vx-faint);border-style:dashed;text-decoration:line-through}
.vx-only{font-size:.66rem;font-weight:600;color:var(--vx-muted);padding:2px 5px;border-radius:6px;min-height:24px}.vx-only:hover{background:var(--vx-line2);color:var(--vx-text)}
.vx-showall{font-size:.72rem;font-weight:700;color:var(--vx-p);padding:2px 8px;border-radius:6px;min-height:26px}.vx-showall:hover{background:var(--vx-p-soft)}
.vx-legend-hint{margin-left:auto;font-size:.68rem;color:var(--vx-faint)}
/* Month: every show in the day, scrolling inside its box. */
.vx-cell-list{flex:1;min-height:0;overflow-y:auto;display:flex;flex-direction:column;gap:3px;padding-right:2px;scrollbar-width:thin;overscroll-behavior:contain}
.vx-cell-count{font-size:.62rem;font-weight:600;color:var(--vx-faint)}
/* By channel: a row per channel, a column per day. */
.vx-board{overflow-x:auto}
.vx-board-grid{display:grid;grid-template-columns:150px repeat(7,minmax(150px,1fr));min-width:1200px}
.vx-board-grid>.h{position:sticky;top:0;z-index:1;padding:8px 6px;text-align:center;font-size:.7rem;font-weight:700;color:var(--vx-muted);background:var(--vx-bg);border-bottom:1px solid var(--vx-line)}
.vx-board-grid>.h b{display:block;font-size:1.05rem;color:var(--vx-text)}
.vx-board-grid>.h.is-today{background:var(--vx-p-soft);color:var(--vx-p)}.vx-board-grid>.h.is-today b{color:var(--vx-p)}
.vx-board-ch{position:sticky;left:0;z-index:1;display:flex;flex-direction:column;justify-content:flex-start;gap:4px;padding:10px;background:var(--vx-bg);border-right:1px solid var(--vx-line);border-bottom:1px solid var(--vx-line)}
.vx-board-ch small{font-size:.66rem;color:var(--vx-muted)}
.vx-board-cell{min-width:0;padding:6px;display:flex;flex-direction:column;gap:5px;border-right:1px solid var(--vx-line2);border-bottom:1px solid var(--vx-line)}
.vx-board-cell.is-today{background:var(--vx-p-soft)}
.vx-bcard{display:block;width:100%;text-align:left;padding:6px 8px;border-radius:8px;border:1px solid color-mix(in srgb,var(--c) 25%,var(--vx-line));border-left:3px solid var(--c);background:color-mix(in srgb,var(--c) 6%,var(--vx-bg))}
.vx-bcard:hover{background:color-mix(in srgb,var(--c) 12%,var(--vx-bg))}
.vx-bcard .tm{display:block;font-size:.64rem;font-weight:600;color:var(--vx-muted)}
.vx-bcard .tt{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;font-size:.76rem;font-weight:700;line-height:1.3;color:var(--vx-text);overflow-wrap:anywhere}
.vx-bcard .who{display:block;margin-top:2px;font-size:.66rem;color:var(--vx-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.vx-m .vx-legend{flex-wrap:nowrap;overflow-x:auto;padding:10px 0 2px;border:0;scrollbar-width:none}.vx-m .vx-legend-hint{display:none}.vx-m .vx-ctog{flex:none}
.vx-board-empty{font-size:.66rem;color:var(--vx-faint);padding:4px 2px}
.vx-filters{display:grid;grid-template-columns:minmax(0,2fr) repeat(3,minmax(0,1fr)) auto;gap:10px;align-items:end;padding:14px 16px;border-bottom:1px solid var(--vx-line);background:var(--vx-soft)}
.vx-filters label{font-size:.7rem;font-weight:600;color:var(--vx-muted);min-width:0}
.vx-filters input,.vx-filters select{margin-top:4px;width:100%;border-radius:10px;border:1px solid var(--vx-line);background:var(--vx-bg);font-size:.82rem;color:var(--vx-text)}
@media(max-width:1100px){.vx-filters{grid-template-columns:1fr 1fr}}
/* Shared show bits */
.vx-av{flex:none;display:grid;place-items:center;width:22px;height:22px;border-radius:999px;background:var(--vx-line2);color:var(--vx-muted);font-size:.62rem;font-weight:800;border:1px solid var(--vx-line)}
.vx-pill{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;font-size:.66rem;font-weight:700;white-space:nowrap}
.vx-pill.live{background:#fee2e2;color:#dc2626}.vx-pill.upcoming{background:#eef2ff;color:#4f46e5}.vx-pill.done{background:#dcfce7;color:#15803d}.vx-pill.cancelled{background:#f1f5f9;color:#64748b}
.dark .vx-pill.live{background:#451a1a;color:#fca5a5}.dark .vx-pill.upcoming{background:#1e1b4b;color:#a5b4fc}.dark .vx-pill.done{background:#052e1a;color:#86efac}.dark .vx-pill.cancelled{background:#1e293b;color:#94a3b8}
.vx-pill.live:before{content:"";width:6px;height:6px;border-radius:999px;background:currentColor;animation:vxPulse 1.4s infinite}
@keyframes vxPulse{50%{opacity:.3}}
/* Month */
.vx-dows{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));border-bottom:1px solid var(--vx-line)}
.vx-dows div{padding:9px 0;text-align:center;font-size:.7rem;font-weight:700;letter-spacing:.06em;color:var(--vx-muted)}
.vx-month{display:grid;grid-template-columns:repeat(7,minmax(0,1fr))}
.vx-cell{position:relative;min-width:0;height:196px;padding:6px 6px 4px;border-right:1px solid var(--vx-line);border-bottom:1px solid var(--vx-line);overflow:hidden;display:flex;flex-direction:column;gap:3px}
.vx-cell:nth-child(7n){border-right:0}
.vx-cell.out{background:var(--vx-soft)}.vx-cell.out .vx-num{color:var(--vx-faint)}
.vx-cell.add{cursor:copy}.vx-cell.add:hover{background:color-mix(in srgb,var(--vx-p) 4%,transparent)}
.vx-cell.today{box-shadow:inset 0 0 0 2px var(--vx-p);border-radius:10px;background:var(--vx-p-soft)}
.vx-cell-h{display:flex;align-items:center;justify-content:space-between;min-height:22px}
.vx-num{font-size:.78rem;font-weight:700;padding:2px 6px;border-radius:7px;color:var(--vx-text)}
.vx-num:hover{background:var(--vx-line2);color:var(--vx-p)}
.vx-today-tag{font-size:.62rem;font-weight:800;color:#fff;background:var(--vx-p);border-radius:999px;padding:2px 8px}
.vx-chip{display:flex;align-items:center;gap:6px;width:100%;min-width:0;padding:4px 6px;border:1px solid var(--vx-line);border-left:3px solid var(--c);border-radius:8px;background:var(--vx-bg);text-align:left}
.vx-chip:hover{border-color:var(--c);box-shadow:0 2px 8px rgba(15,23,42,.08)}
.vx-chip .tm{font-size:.62rem;color:var(--vx-muted);line-height:1.2}.vx-chip .tt{font-size:.74rem;font-weight:600;line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-chip .tx{min-width:0;flex:1}
.vx-chip.cancelled{opacity:.55}.vx-chip.cancelled .tt{text-decoration:line-through}
.vx-more{align-self:flex-start;font-size:.7rem;font-weight:700;color:var(--vx-p);padding:1px 6px;border-radius:6px}.vx-more:hover{background:var(--vx-p-soft)}
/* Week */
.vx-week-h,.vx-week-b,.vx-week-u{display:grid;grid-template-columns:58px repeat(7,minmax(0,1fr))}
.vx-week-h{border-bottom:1px solid var(--vx-line)}
.vx-week-h>div{padding:8px 4px;text-align:center;font-size:.7rem;font-weight:700;color:var(--vx-muted)}
.vx-week-h b{display:block;font-size:1.1rem;color:var(--vx-text)}
.vx-week-h .is-today{background:var(--vx-p-soft);color:var(--vx-p)}.vx-week-h .is-today b{color:var(--vx-p)}
.vx-week-u{border-bottom:1px solid var(--vx-line)}.vx-week-u>div{padding:4px;border-left:1px solid var(--vx-line2);display:flex;flex-direction:column;gap:3px;min-width:0}
.vx-hours{position:relative}.vx-hours span{position:absolute;right:8px;font-size:.66rem;color:var(--vx-faint);transform:translateY(-50%)}
.vx-wcol{position:relative;border-left:1px solid var(--vx-line2);background-image:repeating-linear-gradient(to bottom,var(--vx-line2) 0 1px,transparent 1px {{ $hourPx }}px)}
.vx-wcol.add{cursor:copy}.vx-wcol.is-today{background-color:color-mix(in srgb,var(--vx-p) 4%,transparent)}
.vx-ev{position:absolute;padding:4px 6px;border-radius:8px;border-left:3px solid var(--c);background:color-mix(in srgb,var(--c) 13%,var(--vx-bg));overflow:hidden;text-align:left;font-size:.7rem;line-height:1.25}
.vx-ev:hover{box-shadow:0 3px 10px rgba(15,23,42,.14);z-index:2}
.vx-ev b{display:block;font-size:.72rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-ev span{color:var(--vx-muted)}
/* List / Day */
.vx-agenda-day{padding:14px 16px;border-bottom:1px solid var(--vx-line)}
.vx-agenda-h{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;font-size:.74rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase}
.vx-agenda-h span{font-weight:600;letter-spacing:0;text-transform:none;color:var(--vx-muted)}
.vx-arow{display:grid;grid-template-columns:84px minmax(0,1.5fr) minmax(0,1fr) auto;gap:12px;align-items:center;width:100%;padding:8px 10px;border-radius:10px;text-align:left}
.vx-arow:hover{background:var(--vx-soft)}
.vx-arow .tm{font-size:.78rem;font-weight:600;color:var(--vx-muted)}
.vx-arow .tt{display:flex;align-items:center;gap:8px;min-width:0;font-size:.85rem;font-weight:700}.vx-arow .tt span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-arow .who{display:flex;align-items:center;gap:6px;min-width:0;font-size:.8rem;color:var(--vx-muted)}
.vx-tl{padding:8px 16px 16px}
.vx-tl-row{display:grid;grid-template-columns:78px minmax(0,1fr);gap:14px;padding:6px 0}
.vx-tl-time{padding-top:12px;text-align:right;font-size:.8rem;font-weight:700}.vx-tl-time small{display:block;font-weight:500;color:var(--vx-faint)}
.vx-tl-card{display:flex;align-items:center;gap:14px;width:100%;padding:12px 14px;border:1px solid var(--vx-line);border-left:4px solid var(--c);border-radius:12px;background:var(--vx-bg);text-align:left}
.vx-tl-card:hover{box-shadow:0 4px 14px rgba(15,23,42,.08)}
.vx-cover{flex:none;width:52px;height:52px;border-radius:10px;object-fit:cover;background:var(--vx-line2)}
.vx-empty{padding:48px 16px;text-align:center;color:var(--vx-muted);font-size:.86rem}
/* Drawer: right panel on desktop, bottom sheet on phones */
.vx-drawer{position:fixed;z-index:45;top:0;right:0;bottom:0;width:410px;max-width:100vw;display:flex;flex-direction:column;background:var(--vx-bg);border-left:1px solid var(--vx-line);box-shadow:-12px 0 40px rgba(15,23,42,.14);transition:transform .25s ease,height .25s ease}
.vx-drawer-scroll{flex:1;min-height:0;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch}
.vx-drawer-hero{position:relative;height:150px;background:linear-gradient(135deg,var(--c),color-mix(in srgb,var(--c) 40%,#0f172a))}
.vx-drawer-hero img{width:100%;height:100%;object-fit:cover}
.vx-drawer-x{position:absolute;top:10px;right:10px;display:grid;place-items:center;width:44px;height:44px;border-radius:999px;background:rgba(255,255,255,.92);color:#0f172a;box-shadow:0 2px 6px rgba(0,0,0,.15)}
.vx-drawer-hero .vx-pill{position:absolute;top:12px;left:12px}
.vx-handle{display:none}
.vx-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
.vx-stats>div{border:1px solid var(--vx-line);border-radius:12px;padding:10px 8px;min-width:0}
.vx-stats b{display:block;font-size:1rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.vx-stats span{font-size:.66rem;color:var(--vx-muted)}
.vx-kv{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-top:1px solid var(--vx-line2);font-size:.8rem}
.vx-kv>span:first-child{color:var(--vx-muted)}.vx-kv>span:last-child{font-weight:600;text-align:right;min-width:0;overflow-wrap:anywhere}
.vx-ok{color:#16a34a}.vx-wait{color:var(--vx-faint)}
.vx-backdrop{display:none}
.vx-m-only{display:none!important}
.vx-drawer.vx-drawer-off{transform:translateX(100%)}
@media(max-width:767px){
 .vx-drawer{top:auto;left:0;width:auto;height:70vh;border-left:0;border-radius:22px 22px 0 0;box-shadow:0 -12px 40px rgba(15,23,42,.25);z-index:60}
 .vx-drawer.full{height:calc(100dvh - 16px)}
 .vx-handle{display:flex;justify-content:center;padding:10px 0 6px;touch-action:none}
 .vx-handle i{width:44px;height:5px;border-radius:999px;background:var(--vx-line)}
 .vx-drawer-hero{display:none}
 .vx-m-only{display:inline-flex!important}div.vx-m-only{display:block!important}
 .vx-backdrop{display:block;position:fixed;inset:0;z-index:59;background:rgba(15,23,42,.45)}
 .vx-stats{grid-template-columns:repeat(3,minmax(0,1fr))}.vx-stats>div:nth-child(4){display:none}
 .vx-drawer.vx-drawer-off{transform:translateY(100%)}
}
/* Phone layout */
.vx-m-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px}
.vx-m-head h2{font-size:1rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.vx-m .vx-seg{display:flex;width:100%}.vx-m .vx-seg button{flex:1}
.vx-strip{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px;margin:12px 0 4px;touch-action:pan-y}
.vx-sday{display:flex;flex-direction:column;align-items:center;gap:2px;padding:7px 0 6px;border-radius:12px;min-width:0}
.vx-sday .wd{font-size:.62rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--vx-muted)}
.vx-sday .n{font-size:1.05rem;font-weight:800}.vx-sday .c{font-size:.6rem;color:var(--vx-faint);min-height:12px}
.vx-sday.today .n{color:var(--vx-p)}
.vx-sday.on{background:var(--vx-p);box-shadow:0 4px 12px color-mix(in srgb,var(--vx-p) 35%,transparent)}.vx-sday.on *{color:#fff!important}
.vx-mgrid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:2px;margin:12px 0 4px;touch-action:pan-y}
.vx-mgrid .h{text-align:center;font-size:.6rem;font-weight:700;color:var(--vx-muted);padding:4px 0}
.vx-mcell{display:flex;flex-direction:column;align-items:center;gap:3px;padding:6px 0;border-radius:10px;font-size:.85rem;font-weight:700}
.vx-mcell.out{color:var(--vx-faint);font-weight:500}.vx-mcell.today{color:var(--vx-p)}.vx-mcell.on{background:var(--vx-p);color:#fff}
.vx-mcell i{width:5px;height:5px;border-radius:999px;background:var(--vx-p)}.vx-mcell.on i{background:#fff}
.vx-mday-h{display:flex;justify-content:space-between;align-items:baseline;margin:14px 2px 8px}
.vx-mday-h b{font-size:.98rem}.vx-mday-h span{font-size:.78rem;color:var(--vx-muted);font-weight:600}
.vx-acard{display:flex;align-items:center;gap:10px;width:100%;margin-bottom:10px;padding:12px 12px 12px 14px;border:1px solid var(--vx-line);border-left:4px solid var(--c);border-radius:14px;background:var(--vx-bg);text-align:left;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.vx-acard .tm{font-size:.74rem;font-weight:600;color:var(--vx-muted)}
.vx-acard .tt{display:flex;align-items:center;gap:7px;margin-top:4px;font-size:.92rem;font-weight:800;min-width:0}.vx-acard .tt span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-acard .who{display:flex;align-items:center;gap:6px;margin-top:6px;font-size:.78rem;color:var(--vx-muted)}
.vx-in-right{animation:vxInR .22s ease}.vx-in-left{animation:vxInL .22s ease}
@keyframes vxInR{from{opacity:.3;transform:translateX(28px)}}@keyframes vxInL{from{opacity:.3;transform:translateX(-28px)}}
@media(prefers-reduced-motion:reduce){.vx-in-right,.vx-in-left,.vx-pill.live:before{animation:none}.vx-drawer{transition:none}}

/* A channel's mascot on its pill. */
.vx-mascot{width:20px;height:20px;margin:-4px 0 -4px -4px;object-fit:contain;image-rendering:pixelated}
button.vx-chan.off .vx-mascot{filter:grayscale(1) opacity(.5)}
/* Month with the day panel */
.vx-month-wrap{display:flex;flex-wrap:wrap}
.vx-month-main{flex:999 1 720px;min-width:0}
.vx-cell{height:auto;min-height:136px;cursor:pointer}
.vx-cell:hover{background:color-mix(in srgb,var(--vx-p) 3%,transparent)}
.vx-cell.picked{box-shadow:inset 0 0 0 2px color-mix(in srgb,var(--vx-p) 55%,transparent);background:color-mix(in srgb,var(--vx-p) 5%,transparent)}
.vx-cell.today{box-shadow:inset 0 0 0 2px var(--vx-p)}
.vx-cell-list{overflow:visible;flex:none}
.vx-mix{display:flex;gap:1px;height:4px;margin:2px 2px 4px;border-radius:999px;overflow:hidden;background:var(--vx-line2)}
.vx-mix i{display:block;min-width:4px}
.vx-cdot{flex:none;width:7px;height:7px;border-radius:999px;background:var(--c)}
.vx-month .vx-chip{border:0;border-left:0;padding:3px 6px;background:color-mix(in srgb,var(--c) 8%,var(--vx-bg));border-radius:6px}
.vx-month .vx-chip:hover{background:color-mix(in srgb,var(--c) 16%,var(--vx-bg));box-shadow:none}
.vx-month .vx-chip .tx{display:flex;gap:5px;align-items:baseline;min-width:0}
.vx-month .vx-chip .tm{flex:none;font-weight:600}
.vx-month .vx-chip .tt{min-width:0}
.vx-dayp{flex:1 1 300px;padding:14px 16px;border-left:1px solid var(--vx-line);background:var(--vx-soft);min-width:0}
/* contain:size: the panel takes the calendar's height instead of adding its
   own, so a long day never makes the page longer; it sticks while the
   calendar scrolls by and its list scrolls inside it. */
@media(min-width:1181px){.vx-dayp{contain:size;min-height:440px}}
.vx-dayp-in{position:sticky;top:calc(var(--vx-topbar-h, 64px) + 12px);display:flex;flex-direction:column;gap:10px;max-height:min(calc(100vh - var(--vx-topbar-h, 64px) - 36px),100%)}
.vx-dayp-list{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:10px;margin:0 -6px;padding:2px 6px;scrollbar-width:thin}
.vx-dayp-list:focus-visible{outline:2px solid var(--vx-p);outline-offset:2px;border-radius:10px}
.vx-dayp-add{flex:none}
.vx-dayp-h{display:flex;align-items:baseline;justify-content:space-between;gap:8px}
.vx-dayp-h h3{font-size:1rem;font-weight:800}
.vx-dayp-h span{font-size:.74rem;font-weight:600;color:var(--vx-muted)}
.vx-dcard{display:flex;gap:12px;width:100%;padding:11px 12px;border-radius:12px;border:1px solid var(--vx-line);background:var(--vx-bg);text-align:left}
.vx-dcard:hover{border-color:color-mix(in srgb,var(--c) 45%,var(--vx-line));box-shadow:0 3px 10px rgba(15,23,42,.06)}
.vx-dcard .tm{flex:none;width:58px;font-size:.74rem;font-weight:700;color:var(--vx-p)}
.vx-dcard .tt{display:block;font-size:.84rem;font-weight:700;line-height:1.3;overflow-wrap:anywhere}
.vx-dcard .who{display:flex;align-items:center;gap:6px;margin:3px 0 5px;font-size:.74rem;color:var(--vx-muted);min-width:0}
.vx-dcard .who span:last-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-dayp-empty{padding:24px 8px;text-align:center;font-size:.82rem;color:var(--vx-muted)}
.vx-dayp-add{padding:10px;border-radius:10px;border:1px dashed color-mix(in srgb,var(--vx-p) 45%,transparent);color:var(--vx-p);font-size:.8rem;font-weight:700}
.vx-dayp-add:hover{background:var(--vx-p-soft)}
@media(max-width:1180px){.vx-dayp{border-left:0;border-top:1px solid var(--vx-line)}.vx-dayp-in{position:static;max-height:none}.vx-dayp-list{max-height:520px}}
/* "only" appears on hover or focus, so the channel row reads as one set of switches. */
@media(hover:hover){.vx-d .vx-only{opacity:0;transition:opacity .15s}.vx-d .vx-ctog:hover .vx-only,.vx-d .vx-ctog:focus-within .vx-only{opacity:1}}

/* Phones: one row of header buttons (Show Performance lives in the Reports
   menu), and channel pills without their "only" links. */
@media(max-width:767px){
 html body .fi-page:has(.vx-cal) .fi-header-actions-ctn{width:100%}
 html body .fi-page:has(.vx-cal) .fi-header-actions-ctn>.fi-ac{display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;width:100%;gap:8px!important}
 .fi-page:has(.vx-cal) .fi-header-actions-ctn a[href$="/admin/reports"]{display:none!important}
 .fi-page:has(.vx-cal) .fi-header-actions-ctn>.fi-ac>*{flex:1 1 0!important;min-width:0;width:auto!important}
 .vx-m .vx-only{display:none}
 .vx-m .vx-legend{gap:6px}
}

/* Show details are a centered dialog at every screen size. */
.vx-show-dialog-portal{position:relative;z-index:9999}
.vx-show-dialog-portal .vx-backdrop{z-index:9998}
.vx-show-dialog-portal .vx-drawer{position:fixed!important;z-index:9999!important;margin:0!important;inset:auto!important;top:50dvh!important;left:50vw!important;transform:translate(-50%,-50%)!important}
.vx-show-dialog-portal .vx-drawer.vx-drawer-off{transform:translate(-50%,-48%)!important;opacity:0}

.vx-backdrop{display:block;position:fixed;inset:0;z-index:109;background:rgba(15,23,42,.5);backdrop-filter:blur(3px)}
.vx-drawer,.vx-drawer.full{z-index:110;top:50%;left:50%;right:auto;bottom:auto;transform:translate(-50%,-50%);width:min(960px,calc(100vw - 40px));height:auto;max-height:calc(100dvh - 48px);border:1px solid var(--vx-line);border-radius:20px;overflow:hidden;box-shadow:0 24px 80px rgba(15,23,42,.3)}
.vx-drawer>div{max-height:calc(100dvh - 48px)}
.vx-drawer{height:min(780px,calc(100dvh - 48px));max-height:calc(100dvh - 48px)}
.vx-drawer>div{height:100%;min-height:0;overflow:hidden}
.vx-drawer-scroll{height:100%;min-height:0;overflow-y:auto!important;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;touch-action:pan-y}
.vx-drawer-scroll .vx-drawer-hero{flex-shrink:0}
.vx-drawer.vx-drawer-off{transform:translate(-50%,-48%);opacity:0}.vx-handle{display:none!important}.vx-drawer-hero{display:block;height:110px}.vx-drawer-x{width:42px;height:42px}.vx-drawer-scroll{min-height:0}.vx-drawer .vx-stats{grid-template-columns:repeat(4,minmax(0,1fr))}.vx-drawer .vx-stats>div:nth-child(4){display:block}
@media(max-width:640px){.vx-drawer,.vx-drawer.full{width:calc(100vw - 24px);max-height:calc(100dvh - 24px);border-radius:16px}.vx-drawer>div{max-height:calc(100dvh - 24px)}.vx-drawer .vx-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
.vx-period{display:none}
@media(min-width:768px){
.fi-page .vx-cal .vx-kstrip{gap:0;overflow:hidden;background:var(--vx-bg);border:1px solid var(--vx-line);grid-template-columns:1.55fr repeat(4,minmax(0,1fr));margin-bottom:8px;border-radius:9px}
.vx-period{display:flex;align-items:center;padding:10px 15px;background:color-mix(in srgb,var(--vx-p) 6%,transparent)}
.fi-page .vx-cal .vx-kstrip .vx-kcell{border:none;border-left:1px solid var(--vx-line);border-radius:0;box-shadow:none;padding:6px 10px;justify-content:center}
.vx-kcell .s{display:none}
.vx-cal .vx-kbar{margin-top:1px;height:4px}
.vx-cal .vx-kbar i{background:var(--vx-p)}
.vx-cal .vx-title{font-size:15px;margin:0}
.vx-cal .vx-legend{padding:6px 10px}
.vx-cal .vx-bar>.ml-auto{flex-wrap:wrap}
.vx-cal .vx-bar .vx-btn,.vx-cal .vx-seg button{padding-inline:7px}
.vx-cal .vx-d .vx-scard-meta{display:inline-flex;max-width:48%}
.vx-cal .vx-scard-people{display:flex;gap:10px}
.vx-cal .vx-d .vx-scard-title{min-height:0}
.vx-cal .vx-bar{gap:6px;padding:8px 10px}
.vx-cal .vx-btn,.vx-cal .vx-seg button{min-height:32px;padding:5px 10px;font-size:12px}
.vx-cal .vx-find{width:160px;text-align:left;font-weight:400}
.vx-dates,.vx-dates>div{display:flex;align-items:center;gap:7px}
.vx-dates{padding:3px 10px;border-block:1px solid var(--vx-line)}
.vx-dates>div{position:relative;overflow:auto;flex:1;scrollbar-width:thin;padding:2px}
.vx-dates>div button{flex:1 0 95px;flex-direction:column;gap:1px;line-height:1.25}
.vx-dates button[aria-pressed=true]{background:var(--vx-p);color:white}
.vx-cal .vx-d .vx-cards-wrap{padding:4px 10px 12px}
.vx-cal .vx-d .vx-cards-grid{gap:10px}
.vx-cal .vx-d .vx-scard-cover{aspect-ratio:3/1}
.vx-cal .vx-d .vx-scard-body{padding:6px 9px;gap:3px}
.vx-cal .vx-scard-title{min-height:0;line-height:1.2}
.vx-cal .vx-d .vx-scard-footer{padding-top:4px;font-size:11px}
.vx-cal .vx-d .vx-scard-nums{padding-top:3px}
.vx-cal .vx-ops-sync-panel{margin:4px 10px}
.vx-cal .vx-ops-sync-toggle{padding:4px 8px}
.vx-list-table{overflow:auto}
.vx-list-table table{width:100%;font-size:12px;text-align:left;font-variant-numeric:tabular-nums}
.vx-list-table :is(th,td){padding:5px 8px;border-bottom:1px solid var(--vx-line);white-space:nowrap}
.vx-list-table thead,.vx-list-table tr:hover{background:color-mix(in srgb,var(--vx-p) 6%,transparent)}
.vx-list-table button{display:flex;align-items:center;gap:8px;text-align:left;font-weight:700}
.vx-list-table button span{max-width:22vw;overflow:hidden;text-overflow:ellipsis}
.vx-list-table small{display:block;font-weight:400;color:var(--vx-muted)}
.vx-list-table img{width:54px;height:30px;border-radius:4px;object-fit:cover}
.vx-list-table td:last-child button{color:var(--vx-p)}
}
</style>

@if(auth()->user()->isStreamer() && ! $isAdmin && auth()->user()->streamer)
    <div class="mb-4">@livewire('create-manual-show', ['streamer' => auth()->user()->streamer])</div>
@endif

{{-- ── KPIs: one slim strip on desktop, a swipeable row on phones ─── --}}
@php $netPct = $stats['gross'] > 0 ? (int) round($stats['net'] / $stats['gross'] * 100) : null; $unassignedCount = $isAdmin ? $this->unassignedShows->count() : 0; @endphp
<section class="vx-kstrip" aria-label="{{ $this->anchorDate()->format('F') }} at a glance">
    <strong class="vx-period">{{ $this->anchorDate()->format('F Y') }} · Monthly totals</strong>
    <div class="vx-kcell"><span class="l">Total shows</span><span class="v">{{ number_format($stats['total']) }}</span><span class="s">{{ $stats['label'] }}</span></div>
    <div class="vx-kcell"><span class="l">Reports done</span><span class="v">{{ number_format($stats['completed']) }} <small>of {{ number_format($stats['total']) }}</small></span>
        <span class="vx-kbar" role="img" aria-label="{{ $stats['completedPct'] }}% of reports done"><i style="width:{{ max($stats['completedPct'], $stats['completed'] ? 2 : 0) }}%"></i></span></div>
    @if($this->showsMoney())
    <div class="vx-kcell"><span class="l">Whatnot gross</span><span class="v">${{ number_format($stats['gross'], 0) }}</span><span class="s">{{ $stats['label'] }}</span></div>
    <div class="vx-kcell"><span class="l">Est. Whatnot net</span><span class="v">${{ number_format($stats['net'], 0) }}</span><span class="s">{{ $netPct !== null ? $netPct.'% of gross after fees' : $stats['label'] }}</span></div>
    @endif
</section>
@if($unassignedCount)
    {{-- Phones: the Unassigned header button is tucked away, so the count sits here too. --}}
    <button type="button" class="vx-unassigned-bar vx-m-flex" wire:click="mountAction('unassigned')">
        <span class="n">{{ $unassignedCount }}</span>{{ Str::plural('show', $unassignedCount) }} with no streamer yet<span class="go">Assign ›</span>
    </button>
@endif

{{-- ── Filters (shared by both layouts) ──────────────────────────── --}}
@php $filterCount = $this->activeFilterCount(); @endphp

{{-- ── Desktop calendar ──────────────────────────────────────────── --}}
@php
    $agenda = in_array($viewMode, ['cards', 'list'], true) ? $this->agendaDays() : collect();
    $anchor = $this->anchorDate()->toDateString();
    $selectedDay = $agenda->has($anchor) ? $anchor : ($agenda->keys()->first(fn ($day) => $day >= $anchor) ?? $agenda->keys()->last());
@endphp
<section class="vx-d vx-card" style="overflow:clip" x-data="{ focusDay: @js($selectedDay) }">
    <div class="vx-bar">
        <button type="button" class="vx-btn ic" wire:click="goPrevious" wire:loading.attr="disabled" wire:target="goPrevious,goNext,goToToday" aria-label="Previous"><x-filament::icon icon="heroicon-m-chevron-left" class="h-4 w-4" /></button>
        <button type="button" class="vx-btn" wire:click="goToToday" wire:loading.attr="disabled" wire:target="goPrevious,goNext,goToToday">Today</button>
        @if(auth()->user()?->isOwner())
        <button type="button" class="vx-btn" x-on:click="window.dispatchEvent(new CustomEvent('vx-open-whatnot-sync'))" wire:click="syncTodaysWhatnotShows" wire:loading.attr="disabled" wire:target="syncTodaysWhatnotShows" title="Request fresh Whatnot shows, orders, items, analytics, shipments and finance across enabled channels">
            <x-filament::icon icon="heroicon-o-arrow-path" class="h-4 w-4" /> <span wire:loading.remove wire:target="syncTodaysWhatnotShows">Sync today's shows</span><span wire:loading wire:target="syncTodaysWhatnotShows">Syncing…</span>
        </button>
        @endif
        <button type="button" class="vx-btn ic" wire:click="goNext" wire:loading.attr="disabled" wire:target="goPrevious,goNext,goToToday" aria-label="Next"><x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4" /></button>
        <h2 class="vx-title">{{ $this->calendarTitle() }}</h2>
        <div wire:loading.delay class="text-xs" style="color:var(--vx-faint)">Loading…</div>
        <div class="ml-auto flex items-center gap-2">
            <div class="vx-seg" role="group" aria-label="Calendar view">
                @foreach(['cards' => 'Cards', 'month' => 'Month', 'week' => 'Week', 'channels' => 'By channel', 'list' => 'List'] as $v => $label)
                    <button type="button" wire:click="setView('{{ $v }}')" @class(['on' => $viewMode === $v]) aria-pressed="{{ $viewMode === $v ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            <button type="button" class="vx-btn" :class="filters && 'on'" @click="filters = !filters" :aria-expanded="filters.toString()"><x-filament::icon icon="heroicon-o-funnel" class="h-4 w-4" />Filters @if($filterCount)<span class="vx-badge">{{ $filterCount }}</span>@endif</button>
        </div>
        <input class="vx-btn vx-find" type="search" aria-label="Search shows" wire:model.change="searchQuery" @keydown.enter.prevent="$el.blur()" placeholder="Search shows…">
    </div>
    @include('filament.pages.partials.shows-filters')
    @include('filament.pages.partials.shows-channel-toggles')
    @if(in_array($viewMode,['week','channels'],true) && count($this->packingAssignmentOptions))
        <section class="vx-packing-tray" aria-label="Fulfillment assignment shortcuts">
            <strong>Assign fulfillment</strong><span style="color:var(--vx-muted)">Drag a worker onto an upcoming show, or open the show to assign.</span>
            @foreach($this->packingAssignmentOptions as $workerId=>$name)
                <span class="vx-packing-chip" draggable="true" @dragstart="packingDrag={{ (int)$workerId }}; $event.dataTransfer.setData('text/plain','fulfillment:{{ (int)$workerId }}'); $event.dataTransfer.effectAllowed='copy'" @dragend="packingDrag=null; packingTarget=null">{{ $name }}</span>
            @endforeach
            <span class="vx-packing-chip" draggable="true" @dragstart="packingDrag=0; $event.dataTransfer.setData('text/plain','fulfillment:0'); $event.dataTransfer.effectAllowed='copy'" @dragend="packingDrag=null; packingTarget=null">Shared pool</span>
        </section>
    @endif

    @if(in_array($viewMode, ['cards','list'], true))
        @if($agenda->isNotEmpty())
            <nav class="vx-dates" aria-label="Show dates">
                <button class="vx-btn" @click="focusDay = null" :aria-pressed="!focusDay">All dates</button>
                <div x-init="$nextTick(() => { let el = $el.querySelector('[aria-pressed=true]'); if(el) $el.scrollLeft = el.offsetLeft - $el.clientWidth / 2 + el.offsetWidth / 2 })">
                    @foreach($agenda as $iso => $slots)
                        <button class="vx-btn" @click="focusDay = '{{ $iso }}'" :aria-pressed="focusDay === '{{ $iso }}'">
                            {{ \Carbon\Carbon::parse($iso)->format('D j') }}{{ $iso === $todayIso ? ' · Today' : '' }}
                            <small>{{ $slots->count() }} {{ Str::plural('show', $slots->count()) }}</small>
                        </button>
                    @endforeach
                </div>
                <input type="date" class="vx-btn" aria-label="Jump to date" value="{{ $anchor }}" @change="if ($el.value) $wire.goToDate($el.value)">
            </nav>
        @endif
    @endif
    @if($viewMode === 'cards')
        @if(auth()->user()?->isOwner())
            <div class="vx-ops-sync-panel" x-data="{ expanded: false }">
                <button type="button" @click="expanded = !expanded" :aria-expanded="expanded.toString()" class="vx-ops-sync-toggle"><x-filament::icon icon="heroicon-o-arrow-path" class="h-4 w-4" /> Sync progress &amp; details <span wire:loading wire:target="syncTodaysWhatnotShows"> · Sync running…</span><x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4" /></button>
                <div x-show="expanded" x-cloak class="vx-ops-sync-details"><pre wire:stream="today-whatnot-sync-progress" aria-live="polite">Run “Sync today's shows” to fetch the latest available Whatnot data.</pre></div>
            </div>
        @endif
        <div class="vx-cards-wrap">
        @forelse($this->agendaDays() as $iso => $shows)
            @php $date = \Carbon\Carbon::parse($iso); @endphp
            <section class="vx-cards-day" wire:key="cards-{{ $iso }}" x-show="!focusDay || focusDay === '{{ $iso }}'" x-cloak>
                <h3 class="vx-cards-h"><button type="button" wire:click="openDay('{{ $iso }}')" @if($iso === $todayIso) style="color:var(--vx-p)" @endif>{{ $date->format('l, M j') }}@if($iso === $todayIso) · Today @endif</button><span>{{ $shows->count() }} {{ Str::plural('show', $shows->count()) }}</span></h3>
                <div class="vx-cards-grid">
                    @foreach($shows as $p)
                        <button type="button" class="vx-scard {{ $p['state'] }}" style="--c:{{ $p['color'] }}" @click="open({{ $p['id'] }})" title="{{ $p['title'] }}">
                            <span class="vx-scard-cover">
                                @if($p['cover'])<img src="{{ $p['cover'] }}" alt="" loading="lazy" decoding="async">@else<span class="vx-scard-ph" aria-hidden="true">{{ mb_strtoupper(mb_substr($p['title'], 0, 1)) }}</span>@endif
                                <span class="vx-pill {{ $p['state'] }}">{{ $p['stateLabel'] }}</span>
                                <span class="vx-scard-time">{{ $p['time'] }}</span>
                            </span>
                            <span class="vx-scard-body">
                                <span class="vx-scard-title">{{ $p['title'] }}</span>
                                <span class="vx-scard-people">
                                <span class="vx-scard-meta"><span class="vx-cdot" aria-hidden="true"></span><span class="truncate">{{ $p['channel'] ?? 'No channel' }}</span></span>
                                <span class="vx-scard-meta"><span class="vx-av">{{ $p['streamers'] ? $p['initial'] : '?' }}</span><span class="truncate">{{ $p['streamers'] ?? 'Unassigned' }}</span></span>
                                </span>
                                @if($p['state'] !== 'upcoming' && $p['gross'] !== null)
                                    <span class="vx-scard-nums"><span><b>{{ $p['gross'] }}</b> sales</span><span><b>{{ $p['net'] }}</b> net</span><span><b>{{ $p['units'] }}</b> units</span></span>
                                @elseif($p['state'] === 'done')
                                    <span class="vx-ops-sync-pending">Analytics pending · Check sync status</span>
                                @endif
                                <span class="vx-scard-footer"><span>View show details</span><x-filament::icon icon="heroicon-m-arrow-right" /></span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </section>
        @empty
            <div class="vx-empty">No shows in {{ $this->anchorDate()->format('F Y') }}{{ $filterCount ? ' match these filters' : '' }}.@if($canAddShow) <button type="button" class="vx-btn primary" style="margin-left:8px" @click="addOn('{{ $todayIso }}')">Add a show</button>@endif</div>
        @endforelse
        </div>

    @elseif($viewMode === 'month')
        {{-- Month (as in the mockups): each day shows its count and a strip of
             its channel mix; clicking a day lists all of it in the panel. The
             per-show chips below are hidden by the theme ("Shows month view"). --}}
        <div class="vx-month-wrap">
        <div class="vx-month-main">
        <div class="vx-dows">@foreach(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $d)<div>{{ strtoupper($d) }}</div>@endforeach</div>
        <div class="vx-month">
            @foreach($this->monthWeeks() as $week)
                @foreach($week as $cell)
                    @php
                        $iso = $cell['date']->toDateString(); $count = $cell['shows']->count(); $isToday = $iso === $todayIso;
                        $mix = $cell['shows']->groupBy('color')->map->count()->sortDesc();
                    @endphp
                    <div wire:key="cell-{{ $iso }}" @class(['vx-cell', 'out' => ! $cell['inMonth'], 'today' => $isToday])
                         :class="sel === '{{ $iso }}' && 'picked'" @click="pick('{{ $iso }}')" title="{{ $cell['date']->format('l, M j') }}">
                        <div class="vx-cell-h">
                            <button type="button" class="vx-num" wire:click.stop="openDay('{{ $iso }}')" @click.stop aria-label="Open {{ $cell['date']->format('l, F j') }}">{{ $cell['date']->day === 1 || $loop->parent->first && $loop->first ? $cell['date']->format('M j') : $cell['date']->day }}</button>
                            @if($isToday)<span class="vx-today-tag">Today</span>@endif
                        </div>
                        @if($count)<span class="vx-cell-count">{{ $count }} {{ Str::plural('show', $count) }}</span>@endif
                        @if($count)
                            <div class="vx-mix" aria-hidden="true">@foreach($mix as $color => $n)<i style="flex:{{ $n }};background:{{ $color }}"></i>@endforeach</div>
                            <div class="vx-cell-list">
                                @foreach($cell['shows']->take(3) as $p)
                                    <button type="button" class="vx-chip {{ $p['state'] }}" style="--c:{{ $p['color'] }}" @click.stop="open({{ $p['id'] }})" title="{{ $p['title'] }}@if($p['channel']) · {{ $p['channel'] }}@endif">
                                        <span class="vx-cdot" aria-hidden="true"></span>
                                        <span class="tx"><span class="tm">{{ $p['time'] }}</span> <span class="tt">{{ $p['title'] }}</span></span>
                                        @if($p['state'] === 'live')<span class="vx-pill live">Live</span>@endif
                                        {{-- The back of the card, shown on hover: the numbers, or who and when if it has not aired. --}}
                                        <span class="vx-chip-back" aria-hidden="true">
                                            @if($p['state'] === 'upcoming' || $p['gross'] === null)
                                                <span class="ln"><b>{{ $p['time'] }}</b></span><span class="ln">{{ $p['streamers'] ?? 'No streamer yet' }}</span>
                                            @else
                                                <span class="ln"><b>{{ $p['gross'] }}</b> sales</span><span class="ln"><b>{{ $p['net'] }}</b> earned · <b>{{ $p['units'] }}</b> units</span>
                                            @endif
                                        </span>
                                    </button>
                                @endforeach
                                @if($count > 3)<button type="button" class="vx-more" @click.stop="pick('{{ $iso }}')">+{{ $count - 3 }} more</button>@endif
                            </div>
                        @endif
                    </div>
                @endforeach
            @endforeach
        </div>
        </div>

        {{-- The picked day, in full. Rendered from the same JSON as the phone agenda. --}}
        <aside class="vx-dayp" aria-label="Selected day" aria-live="polite">
            {{-- Sticks beside the calendar as the page scrolls; the day's shows scroll inside it. --}}
            <div class="vx-dayp-in">
            <div class="vx-dayp-h">
                <h3 x-text="sel && fmt(sel, { weekday: 'short', month: 'short', day: 'numeric' })"></h3>
                <span x-text="dayLine(sel)"></span>
            </div>
            <div class="vx-dayp-list" tabindex="0" aria-label="Shows on the selected day">
            <template x-for="p in day(sel)" :key="p.id">
                <button type="button" class="vx-dcard" :style="'--c:' + p.color" @click="open(p.id)">
                    <span class="tm" x-text="p.time"></span>
                    <span class="min-w-0 flex-1">
                        <span class="tt" x-text="p.title"></span>
                        <span class="who"><span class="vx-cdot"></span><span x-text="(p.channel || 'No channel') + ' · ' + (p.streamers || 'Unassigned')"></span></span>
                        <span class="vx-pill" :class="p.state" x-text="p.stateLabel"></span>
                    </span>
                </button>
            </template>
            <div x-show="!day(sel).length" class="vx-dayp-empty">No shows this day.</div>
            </div>
            <template x-if="d.canAdd"><button type="button" class="vx-dayp-add" @click="addOn(sel)" x-text="'+ Add a show on ' + (sel ? fmt(sel, { month: 'short', day: 'numeric' }) : '')"></button></template>
            </div>
        </aside>
        </div>

    @elseif($viewMode === 'week')
        @php $wk = $this->weekGrid(); $rows = $wk['last'] - $wk['first']; @endphp
        <div class="vx-week-h"><div></div>@foreach($wk['columns'] as $col)<div @class(['is-today' => $col['date']->toDateString() === $todayIso])>{{ strtoupper($col['date']->format('D')) }}<b>{{ $col['date']->day }}</b></div>@endforeach</div>
        @if($wk['hasUntimed'])
            <div class="vx-week-u"><div class="vx-hours" style="font-size:.62rem;color:var(--vx-faint);padding:8px 6px;text-align:right">Time TBD</div>
                @foreach($wk['columns'] as $col)<div>@foreach($col['untimed'] as $p)<button type="button" class="vx-chip" style="--c:{{ $p['color'] }}" @click="open({{ $p['id'] }})"><span class="tx"><span class="tt block">{{ $p['title'] }}</span>@if(auth()->user()?->isOwner())<span class="block text-[10px]">{{ $p['analytics'] }}</span>@endif</span></button>@endforeach</div>@endforeach
            </div>
        @endif
        <div style="max-height:720px;overflow-y:auto">
            <div class="vx-week-b" style="height:{{ $rows * $hourPx }}px">
                <div class="vx-hours">@for($h = $wk['first'] + 1; $h < $wk['last']; $h++)<span style="top:{{ ($h - $wk['first']) * $hourPx }}px">{{ \Carbon\Carbon::createFromTime($h % 24)->format('g A') }}</span>@endfor</div>
                @foreach($wk['columns'] as $col)
                    @php $iso = $col['date']->toDateString(); @endphp
                    <div @class(['vx-wcol', 'add' => $canAddShow, 'is-today' => $iso === $todayIso]) @if($canAddShow) @click.self="addAt('{{ $iso }}', $event, {{ $wk['first'] }})" @endif>
                        @foreach($col['timed'] as $p)
                            <button type="button" class="vx-ev" style="--c:{{ $p['color'] }};top:{{ $p['top'] / 60 * $hourPx + 1 }}px;height:{{ max(26, $p['height'] / 60 * $hourPx - 2) }}px;left:calc({{ $p['lane'] }} * 100% / {{ $p['lanes'] }} + 2px);width:calc(100% / {{ $p['lanes'] }} - 4px)" @click="open({{ $p['id'] }})" title="{{ $p['title'] }} · {{ $p['timeRange'] }}" @if($p['canReservePacking'] ?? false) @dragover="if(packingDrag!==null){$event.preventDefault(); packingTarget={{ $p['id'] }}}" @dragleave="if(!$el.contains($event.relatedTarget)) packingTarget=null" @drop.prevent.stop="dropPacking({{ $p['id'] }})" :class="packingTarget==={{ $p['id'] }} && 'vx-packing-target'" @endif>
                                <span>{{ $p['time'] }}</span><b>{{ $p['title'] }}</b>@if(auth()->user()?->isOwner())<span>{{ $p['analytics'] }}</span>@endif @if($p['streamers'])<span>{{ $p['streamers'] }}</span>@endif
                                @if($p['packingWorker'] ?? null)<span class="vx-packing-name">Pack: {{ $p['packingWorker'] }}</span>@endif
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>

    @elseif($viewMode === 'channels')
        @php $board = $this->channelBoard(); @endphp
        @if($board['rows']->isEmpty())
            <div class="vx-empty">No shows this week{{ $this->hiddenChannelKeys() ? ' for the channels shown' : '' }}.</div>
        @else
            <div class="vx-board" role="region" aria-label="Shows by channel, {{ $this->calendarTitle() }}" tabindex="0">
                <div class="vx-board-grid">
                    <div class="h" style="left:0;z-index:2;text-align:left">Channel</div>
                    @foreach($board['days'] as $d)<div @class(['h', 'is-today' => $d->toDateString() === $todayIso])>{{ strtoupper($d->format('D')) }}<b>{{ $d->day }}</b></div>@endforeach
                    @foreach($board['rows'] as $row)
                        <div class="vx-board-ch"><span class="vx-chan" style="--c:{{ $row['color'] }}">{{ $row['name'] }}</span><small>{{ $row['weekCount'] }} {{ Str::plural('show', $row['weekCount']) }} this week</small></div>
                        @foreach($row['cells'] as $i => $shows)
                            @php $iso = $board['days'][$i]->toDateString(); @endphp
                            <div @class(['vx-board-cell', 'is-today' => $iso === $todayIso])>
                                @forelse($shows as $p)
                                    <button type="button" class="vx-bcard" style="--c:{{ $p['color'] }}" @click="open({{ $p['id'] }})" title="{{ $p['title'] }}" @if($p['canReservePacking'] ?? false) @dragover="if(packingDrag!==null){$event.preventDefault(); packingTarget={{ $p['id'] }}}" @dragleave="if(!$el.contains($event.relatedTarget)) packingTarget=null" @drop.prevent.stop="dropPacking({{ $p['id'] }})" :class="packingTarget==={{ $p['id'] }} && 'vx-packing-target'" @endif>
                                        <span class="tm">{{ $p['timeRange'] }}</span>
                                        <span class="tt">{{ $p['title'] }}</span>
                                        <span class="who">{{ $p['streamers'] ?? 'Unassigned' }}</span>
                                        @if($p['packingWorker'] ?? null)<span class="vx-packing-name">Pack: {{ $p['packingWorker'] }}</span>@endif
                                    </button>
                                @empty
                                    <span class="vx-board-empty">—</span>
                                @endforelse
                            </div>
                        @endforeach
                    @endforeach
                </div>
            </div>
        @endif

    @elseif($viewMode === 'list')
        @forelse($this->agendaDays() as $iso => $shows)
            @php $date = \Carbon\Carbon::parse($iso); @endphp
            <div class="vx-agenda-day" wire:key="agenda-{{ $iso }}" x-show="!focusDay || focusDay === '{{ $iso }}'" x-cloak>
                <div class="vx-agenda-h"><button type="button" wire:click="openDay('{{ $iso }}')" class="hover:underline" @if($iso === $todayIso) style="color:var(--vx-p)" @endif>{{ $date->format('D, M j') }}@if($iso === $todayIso) · Today @endif</button><span>{{ $shows->count() }} {{ Str::plural('show', $shows->count()) }}</span></div>
                <div class="vx-list-table">
                    <table>
                        <thead><tr><th>Show</th><th>Channel</th><th>Start time ↑</th><th>Status</th>
                            @if($this->showsMoney())<th>Sales</th><th>Net</th>@endif
                            <th>Units</th><th>Report status</th><th>Details</th>
                        </tr></thead>
                        <tbody>
                        @foreach($shows as $p)
                            <tr>
                                <td><button @click="open({{ $p['id'] }})">
                                    @if($p['cover'])<img src="{{ $p['cover'] }}" loading="lazy" alt="">@endif
                                    <span>{{ $p['title'] }}<small>{{ $p['streamers'] ?: 'Unassigned' }}</small></span>
                                </button></td>
                                <td><span class="vx-chan" style="--c:{{ $p['color'] }}">{{ $p['channel'] ?: '—' }}</span></td>
                                <td>{{ $p['time'] }}</td>
                                <td><span class="vx-pill {{ $p['state'] }}">{{ $p['stateLabel'] }}</span></td>
                                @if($this->showsMoney())
                                    <td>{{ $p['state'] === 'upcoming' ? '—' : $p['gross'] }}</td>
                                    <td>{{ $p['state'] === 'upcoming' ? '—' : $p['net'] }}</td>
                                @endif
                                <td>{{ $p['state'] === 'upcoming' ? '—' : $p['units'] }}</td>
                                <td>{{ $p['workflow'] }}</td>
                                <td><button @click="open({{ $p['id'] }})" aria-label="View {{ $p['title'] }}">View ›</button></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @empty
            <div class="vx-empty">No shows in {{ $this->anchorDate()->format('F Y') }}{{ $filterCount ? ' match these filters' : '' }}.</div>
        @endforelse

    @else
        @php $shows = $this->dayShows(); $a = $this->anchorDate(); @endphp
        <div class="vx-bar" style="justify-content:space-between">
            <div><div class="text-xs font-extrabold uppercase tracking-wider" style="color:var(--vx-muted)">{{ $a->format('l') }}</div><div class="text-lg font-extrabold">{{ $a->format('F j') }} <span class="text-sm font-semibold" style="color:var(--vx-muted)">· {{ $shows->count() }} {{ Str::plural('show', $shows->count()) }}</span></div></div>
            @if($canAddShow)<button type="button" class="vx-btn primary" @click="addOn('{{ $a->toDateString() }}')"><x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" />Add show</button>@endif
        </div>
        <div class="vx-tl">
            @forelse($shows as $p)
                <div class="vx-tl-row">
                    <div class="vx-tl-time">{{ $p['time'] }}@if($p['duration'])<small>{{ $p['duration'] }}</small>@endif</div>
                    <button type="button" class="vx-tl-card" style="--c:{{ $p['color'] }}" @click="open({{ $p['id'] }})">
                        @if($p['cover'])<img class="vx-cover" src="{{ $p['cover'] }}" alt="" loading="lazy">@endif
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-bold">{{ $p['title'] }}</span>@if(auth()->user()?->isOwner())<span class="block text-xs text-gray-500">{{ $p['analytics'] }}</span>@endif
                            <span class="mt-1 flex items-center gap-2 text-xs" style="color:var(--vx-muted)"><span class="vx-av">{{ $p['streamers'] ? $p['initial'] : '?' }}</span>{{ $p['streamers'] ?? 'Unassigned' }} · {{ $p['timeRange'] }}@if($p['channel']) <span class="vx-chan">{{ $p['channel'] }}</span>@endif</span>
                        </span>
                        <span class="vx-pill {{ $p['state'] }}">{{ $p['stateLabel'] }}</span>
                    </button>
                </div>
            @empty
                <div class="vx-empty">No shows scheduled for {{ $a->format('l, F j') }}.@if($canAddShow)<div class="mt-3"><button type="button" class="vx-btn primary" @click="addOn('{{ $a->toDateString() }}')">Add a show</button></div>@endif</div>
            @endforelse
        </div>
    @endif
</section>

{{-- ── Phone: date swiper + vertical agenda ──────────────────────── --}}
<section class="vx-m">
    <div class="vx-m-head">
        <button type="button" class="vx-btn ic" @click="step(-1)" aria-label="Previous"><x-filament::icon icon="heroicon-m-chevron-left" class="h-4 w-4" /></button>
        <h2 x-text="sel && fmt(sel, { month: 'long', year: 'numeric' })"></h2>
        <button type="button" class="vx-btn ic" @click="step(1)" aria-label="Next"><x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4" /></button>
    </div>
    <div class="flex items-center gap-2">
        <div class="vx-seg flex-1" role="group" aria-label="Calendar view">
            <button type="button" :class="mview === 'cards' && 'on'" @click="mview = 'cards'">Cards</button>
            <button type="button" :class="mview === 'month' && 'on'" @click="mview = 'month'">Month</button>
            <button type="button" :class="mview === 'week' && 'on'" @click="mview = 'week'">Week</button>
            <button type="button" :class="mview === 'list' && 'on'" @click="mview = 'list'">List</button>
        </div>
        <button type="button" class="vx-btn" @click="select(d.today)" x-show="sel !== d.today">Today</button>
        <button type="button" class="vx-btn ic" :class="filters && 'on'" @click="filters = !filters" :aria-expanded="filters.toString()" aria-label="Filters" style="position:relative"><x-filament::icon icon="heroicon-o-funnel" class="h-4 w-4" />@if($filterCount)<span class="vx-badge" style="position:absolute;top:-6px;right:-6px">{{ $filterCount }}</span>@endif</button>
    </div>
    <div class="mt-3 vx-card" x-show="filters" x-cloak style="overflow:hidden">@include('filament.pages.partials.shows-filters', ['mobile' => true])</div>
    @include('filament.pages.partials.shows-channel-toggles')

    <template x-if="mview !== 'month'">
        <div class="vx-strip" @touchstart.passive="ts($event)" @touchend="te($event, n => select(add(sel, 7 * n), n))">
            <template x-for="w in weekDays()" :key="w.s">
                <button type="button" class="vx-sday" :class="{ on: w.s === sel, today: w.s === d.today }" @click="select(w.s, w.s > sel ? 1 : -1); mview === 'cards' && $nextTick(() => document.getElementById('vx-mcards-' + w.s)?.scrollIntoView({ behavior: 'smooth', block: 'start' }))" :aria-label="fmt(w.s, { weekday: 'long', month: 'long', day: 'numeric' }) + ', ' + w.count + ' shows'">
                    <span class="wd" x-text="w.wd"></span><span class="n" x-text="w.n"></span><span class="c" x-text="w.count ? w.count : ''"></span>
                </button>
            </template>
        </div>
    </template>
    <template x-if="mview === 'month'">
        <div class="vx-mgrid" @touchstart.passive="ts($event)" @touchend="te($event, n => step(n))">
            <template x-for="h in ['S','M','T','W','T','F','S']"><div class="h" x-text="h"></div></template>
            <template x-for="c in monthCells()" :key="c.s">
                <button type="button" class="vx-mcell" :class="{ out: c.out, on: c.s === sel, today: c.s === d.today }" @click="select(c.s)"><span x-text="c.n"></span><i :style="c.count ? '' : 'visibility:hidden'"></i></button>
            </template>
        </div>
    </template>

    {{-- Cards: the picked week, one swipeable row of cover cards per day. --}}
    <template x-if="mview === 'cards'">
        <div class="vx-mcards" style="min-height:40vh">
            <template x-for="w in weekDays().filter(w => w.count)" :key="w.s">
                <section class="vx-mcards-day" :id="'vx-mcards-' + w.s" x-init="w.s === sel && $nextTick(() => $el.scrollIntoView({ block: 'nearest' }))">
                    <div class="vx-mday-h"><b x-text="fmt(w.s, { weekday: 'long', month: 'short', day: 'numeric' })" :style="w.s === d.today ? 'color:var(--vx-p)' : ''"></b><span x-text="w.count + (w.count === 1 ? ' show' : ' shows')"></span></div>
                    <div class="vx-mcards-row" tabindex="0" :aria-label="'Shows on ' + fmt(w.s, { weekday: 'long', month: 'long', day: 'numeric' })">
                        <template x-for="p in day(w.s)" :key="p.id">
                            <button type="button" class="vx-scard" :class="p.state" :style="'--c:' + p.color" @click="open(p.id)">
                                <span class="vx-scard-cover">
                                    <template x-if="p.cover"><img :src="p.cover" alt="" loading="lazy" decoding="async"></template>
                                    <template x-if="!p.cover"><span class="vx-scard-ph" aria-hidden="true" x-text="(p.title || '?').charAt(0).toUpperCase()"></span></template>
                                    <span class="vx-pill" :class="p.state" x-text="p.stateLabel"></span>
                                    <span class="vx-scard-time" x-text="p.time"></span>
                                </span>
                                <span class="vx-scard-body">
                                    <span class="vx-scard-title" x-text="p.title"></span>
                                    <span class="vx-scard-meta"><span class="vx-cdot" aria-hidden="true"></span><span class="truncate" x-text="p.channel || 'No channel'"></span></span>
                                    <span class="vx-scard-meta"><span class="vx-av" x-text="p.streamers ? p.initial : '?'"></span><span class="truncate" x-text="p.streamers || 'Unassigned'"></span></span>
                                    <template x-if="p.state !== 'upcoming' && p.gross !== null">
                                        <span class="vx-scard-nums"><span><b x-text="p.gross"></b> sales</span><span><b x-text="p.net"></b> net</span></span>
                                    </template>
                                </span>
                            </button>
                        </template>
                    </div>
                </section>
            </template>
            <div x-show="!weekDays().some(w => w.count)" class="vx-card vx-empty" style="margin-top:14px;padding:28px 16px">
                No shows this week.
                <template x-if="d.canAdd"><div class="mt-3"><button type="button" class="vx-btn primary" @click="addOn(sel)">Add a show</button></div></template>
            </div>
        </div>
    </template>

    <div x-show="mview !== 'cards'" @touchstart.passive="ts($event)" @touchend="te($event, n => select(add(sel, mview === 'week' ? 7 * n : n), n))" style="min-height:40vh">
        <template x-for="k in [sel + mview]" :key="k">
            <div :class="slide">
                <template x-for="s in (mview === 'week' ? weekDays().map(w => w.s) : [sel])" :key="s">
                    <div x-show="mview !== 'week' || day(s).length">
                        <div class="vx-mday-h"><b x-text="fmt(s, { weekday: 'long', month: 'long', day: 'numeric' })"></b><span x-text="day(s).length + (day(s).length === 1 ? ' show' : ' shows')"></span></div>
                        <template x-for="p in day(s)" :key="p.id">
                            <button type="button" class="vx-acard" :style="'--c:' + p.color" @click="open(p.id)">
                                <span class="min-w-0 flex-1">
                                    <span class="flex items-center justify-between gap-2"><span class="flex min-w-0 items-center gap-2"><span class="tm" x-text="p.timeRange"></span><span class="vx-chan" :class="!p.channel && 'none'" x-text="p.channel || 'No channel'"></span></span><span class="vx-pill" :class="p.state" x-text="p.stateLabel"></span></span>
                                    <span class="tt"><span><span x-text="p.title"></span>@if(auth()->user()?->isOwner())<small class="block text-xs text-gray-500" x-text="p.analytics"></small>@endif</span></span>
                                    <span class="who"><span class="vx-av" x-text="p.streamers ? p.initial : '?'"></span><span x-text="p.streamers || 'Unassigned'"></span></span>
                                </span>
                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-5 w-5" style="color:var(--vx-faint)" />
                            </button>
                        </template>
                        <div x-show="!day(s).length" class="vx-card vx-empty" style="padding:28px 16px">
                            No shows this day.
                            <template x-if="d.canAdd"><div class="mt-3"><button type="button" class="vx-btn primary" @click="addOn(s)">Add a show</button></div></template>
                        </div>
                    </div>
                </template>
                <div x-show="mview === 'week' && !weekDays().some(w => w.count)" class="vx-card vx-empty" style="margin-top:14px">No shows this week.</div>
            </div>
        </template>
    </div>
</section>

{{-- Teleport the dialog out of Filament's scroll/transform containers so fixed positioning is viewport-relative. --}}
<template x-teleport="body">
<div class="vx-cal vx-show-dialog-portal">
{{-- ── Show drawer / bottom sheet ────────────────────────────────── --}}
<div class="vx-backdrop" x-show="show" x-cloak x-transition.opacity @click="close()"></div>
<aside data-vx-dialog class="vx-drawer" x-show="show" x-cloak role="dialog" aria-modal="true" x-trap.inert.noscroll="show !== null" :aria-label="show && show.title" :class="full && 'full'" :style="show && ('--c:' + show.color)"
       x-transition:enter-start="vx-drawer-off" x-transition:leave-end="vx-drawer-off">
    <template x-if="show">
        <div class="flex min-h-0 flex-1 flex-col">
            <div class="vx-handle" @touchstart.passive="ds($event)" @touchend="de($event)" @click="full = !full"><i></i></div>
            <div class="vx-drawer-scroll">
                <div class="vx-drawer-hero">
                    <template x-if="show.cover"><img :src="show.cover" alt=""></template>
                    <span class="vx-pill" :class="show.state" x-text="show.state === 'live' ? 'Live now' : show.stateLabel"></span>
                    <button type="button" class="vx-drawer-x" @click="close()" aria-label="Close"><x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" /></button>
                </div>
                <div class="p-5">
                    <div class="flex items-start justify-between gap-3">
                        <h3 class="text-xl font-extrabold leading-tight" x-text="show.title"></h3>
                        <template x-if="show.whatnotUrl"><a :href="show.whatnotUrl" target="_blank" rel="noopener" class="mt-1 shrink-0" style="color:var(--vx-p)" aria-label="Open on Whatnot"><x-filament::icon icon="heroicon-o-arrow-top-right-on-square" class="h-5 w-5" /></a></template>
                        <button type="button" class="vx-btn ic vx-m-only" @click="close()" aria-label="Close"><x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" /></button>
                    </div>
                    <div class="mt-2 vx-m-only"><span class="vx-pill" :class="show.state" x-text="show.state === 'live' ? 'Live now' : show.stateLabel"></span></div>
                    <div class="mt-3 space-y-2 text-sm" style="color:var(--vx-muted)">
                        <div class="flex items-center gap-2"><x-filament::icon icon="heroicon-o-calendar" class="h-4 w-4" /><span x-text="show.dateLabel + ' · ' + show.timeRange + (show.duration ? ' (' + show.duration + ')' : '')"></span></div>
                        <div class="flex items-center gap-2" x-show="show.channel"><span class="vx-chan" x-text="show.channel"></span></div>
                        <div class="flex items-center gap-2"><span class="vx-av" x-text="show.streamers ? show.initial : '?'"></span><span class="font-semibold" style="color:var(--vx-text)" x-text="show.streamers || 'Unassigned'"></span></div>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <template x-if="show.whatnotUrl"><a :href="show.whatnotUrl" target="_blank" rel="noopener" class="vx-btn on"><x-filament::icon icon="heroicon-o-arrow-top-right-on-square" class="h-4 w-4" />View on Whatnot</a></template>
                        <template x-if="show.editUrl"><a :href="show.editUrl" wire:navigate class="vx-btn" :class="!show.whatnotUrl && 'col-span-2'"><x-filament::icon icon="heroicon-o-pencil-square" class="h-4 w-4" />Edit Show</a></template>
                    </div>
                    <template x-if="show.canAssignScheduledStreamers">
                        <button type="button" class="vx-btn mt-2 w-full" @click="const id=show.id; close(); $wire.mountAction('assignScheduledStreamers',{id})"><x-filament::icon icon="heroicon-o-user-group" class="h-4 w-4" />Assign Streamers</button>
                    </template>
                    <template x-if="show.canReservePacking || show.packingWorker">
                        <div class="mt-4 rounded-lg border p-3" style="border-color:var(--vx-line)">
                            <p class="text-xs font-semibold" style="color:var(--vx-muted)">Fulfillment assignment</p>
                            <p class="mt-1 text-sm font-semibold" x-text="show.packingWorker || 'Shared packing pool'"></p>
                            <button type="button" class="vx-btn mt-2 w-full" x-show="show.canReservePacking" @click="const id=show.id; close(); $wire.mountAction('reservePacking',{id})"><x-filament::icon icon="heroicon-o-user-plus" class="h-4 w-4" />Assign Fulfillment</button>
                        </div>
                    </template>
                    <div class="mt-4" x-show="show.canEndForFulfillment || show.fulfillmentEnded">
                        <button type="button" class="vx-btn primary w-full" x-show="show.canEndForFulfillment" style="min-height:44px"
                            @click="const id=show.id; close(); $wire.mountAction('endShow',{id})"
                            wire:loading.attr="disabled" wire:target="endShowForFulfillment">End Show</button>
                        <p x-show="show.fulfillmentEnded" class="mt-2 text-sm font-semibold">Show finished · released to fulfillment</p>
                    </div>
                    <div class="vx-stats mt-5">
                        @if($this->showsMoney())
                        <div><b x-text="show.gross"></b><span>Gross Sales</span></div>
                        <div><b x-text="show.net"></b><span>Est. Net</span></div>
                        @endif
                        <div><b x-text="show.units"></b><span>Items Sold</span></div>
                        <div><b x-text="show.views"></b><span>Views</span></div>
                    </div>
                    <div class="mt-5">
                        @if(auth()->user()?->isOwner())
                        <div class="vx-kv"><span>Analytics</span><span :class="show.analyticsOk ? 'vx-ok' : 'vx-wait'" x-text="show.analytics + (show.analyticsOk ? ' ✓' : '')"></span></div>
                        <div class="vx-kv"><span>Orders</span><span :class="show.ordersOk ? 'vx-ok' : 'vx-wait'" x-text="show.orders + (show.ordersOk ? ' ✓' : '')"></span></div>
                        <div class="vx-kv" x-show="show.analyticsQueued"><span>Retry queued</span><span x-text="show.analyticsQueued ? new Date(show.analyticsQueued).toLocaleString() : ''"></span></div>
                        <div class="vx-kv"><span>Last API check</span><span x-text="show.analyticsChecked ? new Date(show.analyticsChecked).toLocaleString() : 'Not checked yet'"></span></div>
                        <p class="mt-2 break-words text-xs text-gray-500" x-show="show.analyticsNote" x-text="show.analyticsNote"></p>
                        <button type="button" x-show="show.whatnotId && show.state === 'done'" @click="$wire.retryShowAnalytics(show.id)" wire:loading.attr="disabled" wire:target="retryShowAnalytics" class="vx-btn mt-2 w-full">Retry analytics</button>
                        @endif
                        <div class="vx-kv"><span>Inventory</span><span :class="show.inventoryOk ? 'vx-ok' : 'vx-wait'" x-text="show.inventory + (show.inventoryOk ? ' ✓' : '')"></span></div>
                        <div class="vx-kv"><span>Report</span><span x-text="show.workflow"></span></div>
                        <div class="vx-kv" x-show="show.whatnotId"><span>Whatnot show ID</span><span x-text="show.whatnotId"></span></div>
                    </div>
                </div>
            </div>
            <div class="p-4" style="border-top:1px solid var(--vx-line)" x-show="show.viewUrl">
                <a :href="show.viewUrl" wire:navigate class="vx-btn primary w-full" style="min-height:44px">View Full Show Details <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4" /></a>
            </div>
        </div>
    </template>
</aside>
</div>
</template>
</div>

@if(auth()->user()?->isOwner())
<div wire:stream="today-whatnot-sync-progress" x-data x-init="window.addEventListener('vx-open-whatnot-sync', () => { $store.vxSyncProgress.text = 'Connecting to Whatnot…' }); const observer = new MutationObserver(() => { $store.vxSyncProgress.text = $el.textContent }); observer.observe($el, { childList: true, characterData: true, subtree: true });" style="position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)" aria-hidden="true"></div>
<div x-data="{ open:false, started:false }" x-init="if (!Alpine.store('vxSyncProgress')) Alpine.store('vxSyncProgress', { text: 'Waiting for API response…' })"
     x-on:vx-open-whatnot-sync.window="open=true; started=true"
     x-on:keydown.escape.window="if (!started) open=false"
     x-on:livewire:navigating.window="open=false"
     x-cloak>
    <template x-teleport="body">
        <div x-show="open" x-cloak x-transition.opacity class="fixed inset-0 z-[99999] flex items-center justify-center p-3 sm:p-6" role="dialog" aria-modal="true" aria-labelledby="vx-sync-title">
            <div class="absolute inset-0 bg-slate-950/70"></div>
            <section class="relative flex w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl dark:bg-gray-900" style="max-height:min(85dvh,850px)">
                <header class="flex items-center justify-between gap-4 border-b border-gray-200 p-5 dark:border-gray-700">
                    <div>
                        <h2 id="vx-sync-title" class="text-xl font-bold text-gray-950 dark:text-white">Whatnot live sync</h2>
                        <p class="text-sm text-gray-500">Live results by channel: shows, orders, items, analytics, shipments and finance.</p>
                    </div>
                    <button type="button" class="vx-btn" x-on:click="open=false" aria-label="Close sync progress">Close</button>
                </header>
                <div class="min-h-0 flex-1 overflow-y-auto p-5">
                    <div wire:loading wire:target="syncTodaysWhatnotShows" class="mb-3 flex items-center gap-2 text-sm font-semibold text-indigo-600">
                        <x-filament::loading-indicator class="h-5 w-5" /> Syncing directly with Whatnot API…
                    </div>
                    <p class="mb-3 text-xs text-gray-500">Results appear as the API responds. A channel can take time; closing this window does not guarantee the request continues.</p>
                    <pre class="whitespace-pre-wrap break-words rounded-xl bg-slate-950 p-4 text-sm leading-6 text-emerald-300" style="min-height:180px"><span x-text="$store.vxSyncProgress?.text || 'Connecting to Whatnot…'"></span></pre>
                </div>
                <footer class="border-t border-gray-200 p-4 text-sm text-gray-500 dark:border-gray-700">Counts reflect imported API responses. Missing analytics may still be pending at Whatnot.</footer>
            </section>
        </div>
    </template>
</div>
@endif
</x-filament-panels::page>
