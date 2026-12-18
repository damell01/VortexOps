<x-filament-panels::page>
@php
    $tz = \App\Support\BusinessTime::zone();
    [$rFrom, $rUntil] = $this->range;
    $t = $this->totals;
    $weeks = $this->weeks;
    $hours = fn (int $s) => \App\Filament\Pages\FulfillmentMyReport::hours($s);
    $maxWeek = max(1, (int) $weeks->max('packages'));
@endphp
<div class="vxf vxf-reports vxf-myreport">
    <div class="vxf-head">
        <div>
            <h1>My Packing Report</h1>
            <p>{{ $rFrom->format('M j') }}{{ $rFrom->isSameDay($rUntil) ? '' : ' – ' . $rUntil->format('M j, Y') }} · your own shows only, recorded automatically from Start Packing and Finish Packing</p>
        </div>
        <div class="vxf-actions">
            <div class="vxf-tabs" role="group" aria-label="Period">
                @foreach (\App\Filament\Pages\FulfillmentMyReport::PERIODS as $key => $label)
                    <button type="button" class="vxf-tab" aria-selected="{{ $period === (string) $key ? 'true' : 'false' }}" wire:click="$set('period', '{{ $key }}')">{{ $label }}</button>
                @endforeach
            </div>
            @if ($period === 'custom')
                <label class="sr-only" for="vxmr-from">From</label><input id="vxmr-from" type="date" class="vxf-input vxfr-date" wire:model.live="from" value="{{ $rFrom->toDateString() }}">
                <label class="sr-only" for="vxmr-until">Until</label><input id="vxmr-until" type="date" class="vxf-input vxfr-date" wire:model.live="until" value="{{ $rUntil->toDateString() }}">
            @endif
            <a class="vxf-btn" href="{{ \App\Filament\Pages\FulfillmentHome::getUrl() }}" wire:navigate><x-heroicon-o-home /> Fulfillment Home</a>
        </div>
    </div>

    @if ($t['in_progress'])
        <p class="vxf-sub" role="status">You have {{ $t['in_progress'] }} {{ \Illuminate\Support\Str::plural('show', $t['in_progress']) }} in progress. A show counts here once you finish packing it.</p>
    @endif

    <section class="vxfr-kpis" aria-label="My totals for the period">
        @foreach ([
            ['Shows packed', number_format($t['shows']), $t['awaiting'] ? $t['awaiting'] . ' waiting for sign-off' : ($t['shows'] ? 'all signed off' : 'none finished yet'), 'heroicon-o-check-badge', 'ok'],
            ['Packages packed', number_format($t['packages']), number_format($t['buyers']) . ' ' . \Illuminate\Support\Str::plural('buyer', $t['buyers']), 'heroicon-o-cube', 'brand'],
            ['Orders packed', number_format($t['orders']), number_format($t['items']) . ' ' . \Illuminate\Support\Str::plural('item', $t['items']), 'heroicon-o-receipt-percent', 'brand'],
            ['Time packing', $hours($t['seconds']), 'pauses left out', 'heroicon-o-clock', 'info'],
            ['Average per show', $t['avg_seconds'] !== null ? $hours($t['avg_seconds']) : '—', $t['per_hour'] !== null ? $t['per_hour'] . ' packages an hour' : 'packing time per show', 'heroicon-o-bolt', 'info'],
            ['Issues reported', number_format($t['issues']), 'by you in this period', 'heroicon-o-flag', $t['issues'] ? 'bad' : 'ok'],
        ] as [$label, $value, $sub, $icon, $tone])
            <div class="vxfr-kpi vxfr-kpi--{{ $tone }}">
                <span class="vxfr-kpi__icon" aria-hidden="true"><x-dynamic-component :component="$icon" /></span>
                <div><p class="vxfr-kpi__label">{{ $label }}</p><p class="vxfr-kpi__value vxf-num">{{ $value }}</p><p class="vxfr-kpi__sub">{{ $sub }}</p></div>
            </div>
        @endforeach
    </section>

    <section class="vxf-card" aria-labelledby="vxmr-weeks">
        <div class="vxf-card__head"><div><h2 id="vxmr-weeks">By week</h2><span class="vxf-sub">Monday to Sunday, by the day you finished each show</span></div></div>
        @if ($weeks->isEmpty())
            <div class="vxfr-empty"><x-heroicon-o-calendar-days /><p>No shows finished in this period.</p></div>
        @else
            <div class="vxf-table-wrap">
                <table class="vxf-table">
                    <thead><tr><th scope="col">Week of</th><th scope="col">Shows</th><th scope="col">Packages</th><th scope="col">Buyers</th><th scope="col">Time packing</th></tr></thead>
                    <tbody>
                        @foreach ($weeks as $w)
                            <tr wire:key="week-{{ $w['week']->toDateString() }}">
                                <td style="min-width:150px"><strong>{{ $w['week']->format('M j') }}</strong>
                                    <span class="vxfr-hbars__track" aria-hidden="true" style="display:block;margin-top:4px"><span class="vxfr-bar__fill" style="display:block;height:6px;border-radius:3px;background:var(--vxf-brand);width:{{ round($w['packages'] / $maxWeek * 100) }}%"></span></span></td>
                                <td class="vxf-num">{{ $w['shows'] }}</td>
                                <td class="vxf-num">{{ number_format($w['packages']) }}</td>
                                <td class="vxf-num">{{ number_format($w['buyers']) }}</td>
                                <td class="vxf-num">{{ $hours($w['seconds']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="vxf-card" aria-labelledby="vxmr-shows">
        <div class="vxf-card__head"><div><h2 id="vxmr-shows">My recent shows</h2><span class="vxf-sub">Your part of each show you finished packing</span></div></div>
        @if ($this->rows->isEmpty())
            <div class="vxfr-empty"><x-heroicon-o-clipboard-document-check /><p>No shows finished in this period. Shows you pack appear here once you press Finish Packing.</p></div>
        @else
            <div class="vxf-table-wrap">
                <table class="vxf-table">
                    <thead><tr><th scope="col">Show</th><th scope="col">Finished</th><th scope="col">Time packing</th><th scope="col">Packages</th><th scope="col">Buyers / orders</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($this->showSlice() as $row)
                            @php $run = $row['run']; @endphp
                            <tr wire:key="mine-{{ $run->id }}">
                                <td style="min-width:200px"><strong>{{ $run->show?->title ?? 'Show #' . $run->show_id }}</strong>
                                    <span class="vxf-sub">{{ collect([$run->show?->channel?->name, $run->show?->show_date ? 'streamed ' . $run->show->show_date->format('M j') : null, $row['shared'] ? 'shared show, your part' : null])->filter()->join(' · ') }}</span></td>
                                <td class="vxf-num" style="white-space:nowrap">{{ $run->finished_at?->timezone($tz)->format('M j, g:i A') }}</td>
                                <td class="vxf-num">{{ $hours($row['seconds']) }}</td>
                                <td class="vxf-num">{{ number_format($row['packages']) }}</td>
                                <td class="vxf-num">{{ number_format($row['buyers']) }} / {{ number_format($row['orders']) }}</td>
                                <td>@if ($run->status === 'approved')<span class="vxf-pill vxf-pill--approved">Signed off</span>@else<span class="vxf-pill vxf-pill--completed">Needs sign-off</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @php $showPages = (int) ceil($this->rows->count() / \App\Filament\Pages\FulfillmentMyReport::SHOWS_PER_PAGE); @endphp
            @if ($showPages > 1)
                <nav class="vxf-pager" aria-label="My show pages">
                    <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--icon" wire:click="setShowPage({{ $showPage - 1 }})" @disabled($showPage <= 1) aria-label="Previous page"><x-heroicon-o-chevron-left /></button>
                    <span class="vxf-sub vxf-num">Page {{ $showPage }} of {{ $showPages }} · {{ $this->rows->count() }} shows</span>
                    <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--icon" wire:click="setShowPage({{ $showPage + 1 }})" @disabled($showPage >= $showPages) aria-label="Next page"><x-heroicon-o-chevron-right /></button>
                </nav>
            @endif
        @endif
    </section>
</div>
</x-filament-panels::page>
