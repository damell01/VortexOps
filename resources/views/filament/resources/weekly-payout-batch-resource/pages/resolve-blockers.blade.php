{{-- Pay run "Resolve blockers" modal: one card per show that still has something
     open, with the fixes that can be made without leaving the pay run. --}}
@php
    $cards = $breakdown['shows'];
    $general = $breakdown['general'];
    $money = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $issueCount = collect($cards)->sum(fn ($c) => count($c['issues'])) + count($general);
@endphp
<style>
.vx-rb{display:grid;gap:14px}
.vx-rb-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 12px;border:1px solid rgb(229 231 235);border-radius:14px;background:rgb(249 250 251)}
.vx-rb-bar .vx-rb-count{font-size:.875rem;font-weight:700}
.vx-rb-bar .vx-rb-hint{flex:1 1 200px;font-size:.75rem;color:rgb(107 114 128)}
.vx-rb-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:0 12px;border:1px solid rgb(209 213 219);border-radius:10px;background:#fff;color:rgb(55 65 81);font-size:.8125rem;font-weight:600;white-space:nowrap;text-decoration:none}
.vx-rb-btn:hover{border-color:var(--primary-400,#818cf8)}
.vx-rb-btn.primary{border-color:transparent;background:var(--primary-600,#4f46e5);color:#fff}
.vx-rb-btn.warn{border-color:#fcd34d;background:#fffbeb;color:#92400e}
.vx-rb-btn svg{width:16px;height:16px}
.vx-rb-grid{display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(280px,1fr))}
.vx-rb-card{display:flex;flex-direction:column;gap:10px;padding:14px;border:1px solid rgb(229 231 235);border-left:4px solid #f59e0b;border-radius:16px;background:#fff}
.vx-rb-top{display:flex;gap:10px;align-items:flex-start}
.vx-rb-date{display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:46px;padding:6px 4px;border-radius:12px;background:#fffbeb;color:#b45309;line-height:1}
.vx-rb-date b{font-size:1.2rem}
.vx-rb-date small{margin-top:2px;font-size:.625rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.vx-rb-head{min-width:0;flex:1}
.vx-rb-title{font-size:.9375rem;font-weight:700;line-height:1.3;overflow-wrap:anywhere}
.vx-rb-sub{margin-top:2px;font-size:.75rem;color:rgb(107 114 128)}
.vx-rb-n{flex:none;border-radius:999px;background:#fef3c7;color:#92400e;padding:2px 8px;font-size:.6875rem;font-weight:700}
.vx-rb-issues{display:grid;gap:6px;margin:0;padding:0;list-style:none}
.vx-rb-issues li{display:flex;gap:6px;padding:7px 9px;border-radius:10px;background:#fffbeb;color:#78350f;font-size:.8125rem;line-height:1.35}
.vx-rb-issues li svg{flex:none;width:16px;height:16px;margin-top:1px;color:#d97706}
.vx-rb-pay{display:flex;flex-wrap:wrap;gap:6px}
.vx-rb-pay span{border-radius:999px;background:rgb(243 244 246);padding:3px 9px;font-size:.75rem;color:rgb(55 65 81)}
.vx-rb-pay b{font-weight:700}
.vx-rb-acts{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-top:auto}
.vx-rb-acts > :last-child:nth-child(odd){grid-column:1/-1}
.vx-rb-general{padding:12px 14px;border:1px solid #fde68a;border-radius:14px;background:#fffbeb}
.vx-rb-general h4{margin:0 0 6px;font-size:.875rem;font-weight:700;color:#92400e}
.vx-rb-general ul{margin:0;padding-left:18px;font-size:.8125rem;color:#78350f}
.vx-rb-empty{padding:32px 16px;border:1px dashed #6ee7b7;border-radius:16px;background:#ecfdf5;text-align:center;font-size:.9rem;color:#047857}
.dark .vx-rb-bar{background:rgb(17 24 39);border-color:rgb(55 65 81)}
.dark .vx-rb-card,.dark .vx-rb-btn{background:rgb(17 24 39);border-color:rgb(55 65 81);color:rgb(229 231 235)}
.dark .vx-rb-card{border-left-color:#f59e0b}
.dark .vx-rb-btn.primary{background:var(--primary-600,#4f46e5);color:#fff;border-color:transparent}
.dark .vx-rb-issues li,.dark .vx-rb-general,.dark .vx-rb-btn.warn{background:rgba(245,158,11,.12);color:#fde68a;border-color:rgba(245,158,11,.35)}
.dark .vx-rb-date,.dark .vx-rb-n{background:rgba(245,158,11,.15);color:#fcd34d}
.dark .vx-rb-pay span{background:rgb(31 41 55);color:rgb(209 213 219)}
.dark .vx-rb-general h4{color:#fcd34d}
@media(max-width:640px){.vx-rb-grid{grid-template-columns:1fr}}
</style>

<div class="vx-rb">
    <div class="vx-rb-bar">
        <span class="vx-rb-count">{{ count($cards) }} {{ \Illuminate\Support\Str::plural('show', count($cards)) }} · {{ $issueCount }} open {{ \Illuminate\Support\Str::plural('item', $issueCount) }}</span>
        <span class="vx-rb-hint">Fix a report or cost in its tab, then Recheck. A stale line only needs Recalculate.</span>
        <button type="button" class="vx-rb-btn" wire:click="$refresh" wire:loading.attr="disabled">
            <x-filament::icon icon="heroicon-m-arrow-path" /> <span wire:loading.remove wire:target="$refresh">Recheck</span><span wire:loading wire:target="$refresh">Checking…</span>
        </button>
        <a href="{{ $blockedUrl }}" target="_blank" rel="noopener" class="vx-rb-btn">All blocked shows</a>
    </div>

    @if($general !== [])
        <div class="vx-rb-general">
            <h4>Pay run</h4>
            <ul>@foreach($general as $item)<li>{{ $item }}</li>@endforeach</ul>
        </div>
    @endif

    @if($cards !== [])
        <div class="vx-rb-grid">
            @foreach($cards as $card)
                @php
                    $show = $card['show'];
                    $report = $show->streamerLogEntry;
                    $firstPayout = $card['payouts']->first();
                @endphp
                <article class="vx-rb-card" wire:key="rb-show-{{ $show->id }}">
                    <div class="vx-rb-top">
                        <div class="vx-rb-date" aria-hidden="true">
                            <b>{{ $show->show_date?->format('j') ?? '–' }}</b><small>{{ $show->show_date?->format('M') ?? '' }}</small>
                        </div>
                        <div class="vx-rb-head">
                            <div class="vx-rb-title">{{ $show->title ?: 'Show #'.$show->id }}</div>
                            <div class="vx-rb-sub">
                                {{ $show->channel?->name ?: 'No channel' }} · {{ $show->show_date?->format('D, M j') ?: 'No date' }}
                                · {{ $show->streamers->pluck('name')->join(', ') ?: 'No streamer' }}
                            </div>
                        </div>
                        <span class="vx-rb-n">{{ count($card['issues']) }}</span>
                    </div>

                    <ul class="vx-rb-issues">
                        @foreach($card['issues'] as $issue)
                            <li><x-filament::icon icon="heroicon-m-exclamation-triangle" /><span>{{ \Illuminate\Support\Str::ucfirst($issue) }}</span></li>
                        @endforeach
                    </ul>

                    @if($card['payouts']->isNotEmpty())
                        <div class="vx-rb-pay">
                            @foreach($card['payouts'] as $payout)
                                <span>{{ $payout->streamer?->name ?? 'Unassigned' }} · <b>{{ $money($payout->calculated_payout) }}</b></span>
                            @endforeach
                        </div>
                    @endif

                    <div class="vx-rb-acts">
                        @if($report)
                            <a href="{{ \App\Filament\Resources\StreamerLogResource::getUrl('edit', ['record' => $report]) }}" target="_blank" rel="noopener" class="vx-rb-btn">
                                <x-filament::icon icon="heroicon-m-document-text" /> Open report
                            </a>
                        @endif
                        <a href="{{ \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $show]) }}" target="_blank" rel="noopener" class="vx-rb-btn">
                            <x-filament::icon icon="heroicon-m-video-camera" /> Open show
                        </a>
                        @if($report && $firstPayout)
                            <button type="button" class="vx-rb-btn" wire:click="mountAction('edit_show_inputs', { payout_id: {{ (int) $firstPayout->id }} })">
                                <x-filament::icon icon="heroicon-m-pencil-square" /> Edit inputs
                            </button>
                        @endif
                        <button type="button" @class(['vx-rb-btn', 'primary' => $card['stale'], 'warn' => ! $card['stale']])
                            wire:click="recalculateBlockedShow({{ (int) $show->id }})" wire:loading.attr="disabled" wire:target="recalculateBlockedShow({{ (int) $show->id }})">
                            <x-filament::icon icon="heroicon-m-calculator" />
                            <span wire:loading.remove wire:target="recalculateBlockedShow({{ (int) $show->id }})">Recalculate show</span>
                            <span wire:loading wire:target="recalculateBlockedShow({{ (int) $show->id }})">Recalculating…</span>
                        </button>
                    </div>
                </article>
            @endforeach
        </div>
    @elseif($general === [])
        <div class="vx-rb-empty">All clear. Close this and finalize the pay run.</div>
    @endif
</div>
