{{-- Pay run "Ledger chargebacks" popup: every charge, as small cards,
     filterable by group (channel for VCX, streamer for Estill) and search.
     Each line carries 'group'; 'status' is optional. --}}
@php
    $channels = collect($lines)->groupBy('group')->map(fn ($g) => ['count' => $g->count(), 'total' => round($g->sum('amount'), 2)])->sortKeys();
    $start = $channels->has($channel) ? $channel : '';
    $allLabel ??= 'All channels';
@endphp
<style>
.vx-ccb{display:grid;gap:12px}
.vx-ccb-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.vx-ccb-chip{display:inline-flex;align-items:center;gap:6px;min-height:34px;padding:0 12px;border:1px solid rgb(209 213 219);border-radius:999px;background:#fff;font-size:.8125rem;font-weight:600;color:rgb(55 65 81);white-space:nowrap}
.vx-ccb-chip small{font-weight:500;color:rgb(107 114 128)}
.vx-ccb-chip.is-on{border-color:transparent;background:var(--primary-600,#4f46e5);color:#fff}
.vx-ccb-chip.is-on small{color:rgba(255,255,255,.8)}
.vx-ccb-search{flex:1 1 200px;min-height:34px;padding:0 12px;border:1px solid rgb(209 213 219);border-radius:10px;font-size:.8125rem;background:#fff}
.vx-ccb-sum{display:flex;flex-wrap:wrap;justify-content:space-between;gap:6px;padding:10px 12px;border:1px solid rgb(229 231 235);border-radius:12px;background:rgb(249 250 251);font-size:.8125rem}
.vx-ccb-sum b{font-variant-numeric:tabular-nums}
.vx-ccb-list{display:grid;gap:8px;max-height:56vh;overflow-y:auto;padding-right:2px}
.vx-ccb-row{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 12px;padding:10px 12px;border:1px solid rgb(229 231 235);border-left:4px solid #ef4444;border-radius:12px;background:#fff}
.vx-ccb-row.is-credit{border-left-color:#10b981}
.vx-ccb-title{font-size:.8125rem;font-weight:700;overflow-wrap:anywhere}
.vx-ccb-meta{font-size:.75rem;color:rgb(107 114 128);overflow-wrap:anywhere}
.vx-ccb-amt{grid-row:1/3;grid-column:2;align-self:center;font-size:.9375rem;font-weight:800;font-variant-numeric:tabular-nums;color:#dc2626}
.vx-ccb-row.is-credit .vx-ccb-amt{color:#059669}
.vx-ccb-tag{display:inline-block;margin-right:4px;padding:1px 7px;border-radius:999px;background:rgb(243 244 246);font-size:.6875rem;font-weight:600;color:rgb(55 65 81)}
.vx-ccb-row.is-off{border-left-color:#9ca3af;opacity:.7}.vx-ccb-row.is-off .vx-ccb-amt{text-decoration:line-through;color:rgb(107 114 128)}
.vx-ccb-status[data-tone=warn]{background:#fffbeb;color:#92400e}.vx-ccb-status[data-tone=ok]{background:#ecfdf5;color:#047857}.vx-ccb-status[data-tone=bad]{background:#fef2f2;color:#b91c1c}
.dark .vx-ccb-status[data-tone=warn]{background:rgba(245,158,11,.15);color:#fcd34d}.dark .vx-ccb-status[data-tone=ok]{background:rgba(16,185,129,.15);color:#6ee7b7}.dark .vx-ccb-status[data-tone=bad]{background:rgba(239,68,68,.15);color:#fca5a5}
.vx-ccb-acts{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:6px;margin-top:4px}
.vx-ccb-act{min-height:30px;padding:0 12px;border:1px solid rgb(209 213 219);border-radius:8px;background:#fff;font-size:.75rem;font-weight:600;color:rgb(55 65 81)}
.vx-ccb-act:hover{border-color:var(--primary-400,#818cf8)}
.vx-ccb-act.is-danger{color:#b91c1c;border-color:#fecaca}
.dark .vx-ccb-act{background:rgb(31 41 55);border-color:rgb(75 85 99);color:rgb(229 231 235)}.dark .vx-ccb-act.is-danger{color:#fca5a5;border-color:rgba(239,68,68,.4)}
.vx-ccb-empty{padding:24px;text-align:center;font-size:.875rem;color:rgb(107 114 128)}
.dark .vx-ccb-chip,.dark .vx-ccb-search,.dark .vx-ccb-row{background:rgb(17 24 39);border-color:rgb(55 65 81);color:rgb(229 231 235)}
.dark .vx-ccb-chip.is-on{background:var(--primary-600,#4f46e5);color:#fff}
.dark .vx-ccb-sum{background:rgb(31 41 55);border-color:rgb(55 65 81)}
.dark .vx-ccb-tag{background:rgb(31 41 55);color:rgb(209 213 219)}
.dark .vx-ccb-amt{color:#f87171}.dark .vx-ccb-row.is-credit .vx-ccb-amt{color:#6ee7b7}
</style>

<div class="vx-ccb" wire:key="ccb-{{ md5(json_encode($lines)) }}" x-data="{
        channel: @js($start), q: '',
        lines: @js($lines),
        get shown() {
            const q = this.q.trim().toLowerCase();
            return this.lines.filter(l => (! this.channel || l.group === this.channel)
                && (! q || [l.show, l.streamer, l.channel, l.type, l.message, l.order, l.category, l.status].join(' ').toLowerCase().includes(q)));
        },
        get total() { return this.shown.reduce((s, l) => s + l.amount, 0); },
        money(v) { return (v < 0 ? '+' : '−') + '$' + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        day(d) { return d ? new Date(d + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : ''; },
    }">
    @if($lines === [])
        <p class="vx-ccb-empty">{{ $emptyText ?? 'No ledger chargebacks in this period.' }}</p>
    @else
        <div class="vx-ccb-bar" role="group" aria-label="Filter">
            <button type="button" class="vx-ccb-chip" :class="{ 'is-on': channel === '' }" x-on:click="channel = ''">{{ $allLabel }} <small>{{ count($lines) }}</small></button>
            @foreach($channels as $name => $c)
                <button type="button" class="vx-ccb-chip" :class="{ 'is-on': channel === @js($name) }" x-on:click="channel = @js($name)">{{ $name }} <small>{{ $c['count'] }}</small></button>
            @endforeach
            <input type="search" class="vx-ccb-search" x-model.debounce.150ms="q" placeholder="Search show, streamer, order…" aria-label="Search chargebacks">
        </div>

        <div class="vx-ccb-sum">
            <span><span x-text="shown.length"></span> <span x-text="shown.length === 1 ? 'charge' : 'charges'"></span><span x-show="channel" x-text="' on ' + channel"></span></span>
            <span>Total <b x-text="money(total)"></b></span>
        </div>

        <div class="vx-ccb-list">
            <template x-for="l in shown" :key="l.id">
                <article class="vx-ccb-row" :class="{ 'is-credit': l.amount < 0, 'is-off': l.off }">
                    <div class="vx-ccb-title" x-text="l.show"></div>
                    <div class="vx-ccb-amt" x-text="money(l.amount)"></div>
                    <div class="vx-ccb-meta">
                        <span class="vx-ccb-tag" x-text="l.category"></span>
                        <span class="vx-ccb-tag vx-ccb-status" x-show="l.status" x-text="l.status" :data-tone="l.tone"></span>
                        <span x-text="[day(l.date), l.group === l.channel ? l.streamer : l.channel, l.type, l.message, l.order ? 'Order ' + l.order : null].filter(Boolean).join(' · ')"></span>
                    </div>
                    <div class="vx-ccb-acts" x-show="l.can">
                        <template x-if="! l.off">
                            <span style="display:contents">
                                <button type="button" class="vx-ccb-act" x-on:click="$wire.mountAction('editLedgerCharge', { charge_id: l.id })">Edit</button>
                                <button type="button" class="vx-ccb-act is-danger" x-on:click="$wire.mountAction('removeLedgerCharge', { charge_id: l.id })">Remove</button>
                            </span>
                        </template>
                        <template x-if="l.off">
                            <button type="button" class="vx-ccb-act" x-on:click="$wire.restoreLedgerCharge(l.id)">Restore</button>
                        </template>
                    </div>
                </article>
            </template>
            <p class="vx-ccb-empty" x-show="shown.length === 0" x-cloak>Nothing matches.</p>
        </div>
    @endif
</div>
