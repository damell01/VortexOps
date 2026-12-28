<x-filament-panels::page>
@php
    $dateLabel = fn ($date) => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && strtotime($date) !== false
        ? date('M j, Y', strtotime($date)) : $date;
    $rows = $this->rows;
    $all = $this->matches;
    $groups = $all->groupBy('report_status');
    $money = fn ($n) => (round($n, 2) < 0 ? '−' : '').'$'.number_format(abs($n), 2);
    $cards = [
        '' => ['calculator','base'], 'Carried forward'=>['calendar-days','amber'],
        'Pending draft'=>['document-text','violet'], 'Track only'=>['square-3-stack-3d','gray'],
        'Waived'=>['tag','gray'], 'Outstanding'=>['clock','amber'], 'Partially deducted'=>['adjustments-horizontal','violet'],
    ];
    foreach (['Outstanding','Partially deducted'] as $extra) {
        if (!$groups->has($extra) && $status !== $extra) unset($cards[$extra]);
    }
    $channels = $this->entries->pluck('channel')->push($channel)->filter(fn ($v)=>filled($v))->unique()->sort();
@endphp
<style>
.vx-ledger{--edge:#dcd8eb;--paper:white;--ink:#211c32;--muted:#605a73;--soft:#f4f3fa;--brand:#6b18bd;--lav:#f0e9ff;color:var(--ink);min-width:0;font-size:14px}
.dark .vx-ledger{--edge:#49415c;--paper:#201d2b;--ink:#faf8ff;--muted:#c9c2da;--soft:#2c283a;--brand:#d8baff;--lav:#402c5e}
body:has(.vx-ledger):not(.dark *){background:linear-gradient(145deg,#f0ebff,#faf9ff)}
.vx-ledger :is(header,button,.info,.badge,.card){display:flex;align-items:center;gap:9px}
.vx-ledger header{justify-content:space-between;flex-wrap:wrap;margin-bottom:12px}
.vx-ledger h1{font-size:24px;font-weight:800;letter-spacing:-.03em}
.vx-ledger header p{color:var(--muted);font-size:14px}
.vx-ledger svg{width:18px;height:18px;flex:none}
.vx-ledger button{cursor:pointer;font-weight:650}
.vx-ledger .export{padding:8px 12px;background:#6919b7;color:white;border-radius:8px}
.vx-ledger .cards{display:grid;grid-template-columns:repeat(var(--card-count),minmax(0,1fr));gap:9px;margin-bottom:12px}
.vx-ledger :is(.panel,.card){border:1px solid var(--edge);background:var(--paper);border-radius:12px;box-shadow:0 2px 5px #33205c08}
.vx-ledger .card{align-items:center;padding:9px 11px;gap:9px;font-size:12px;line-height:1.4;text-align:left;font-weight:500}
.vx-ledger .card strong{display:block;font-weight:750;font-size:clamp(17px,1.6vw,21px);line-height:1.35;font-variant-numeric:tabular-nums;word-break:break-all}
.vx-ledger .card svg{padding:7px;width:32px;height:32px;background:var(--lav);color:var(--brand);border-radius:10px}
.vx-ledger .gray,.vx-ledger .badge{background:var(--soft)}
.vx-ledger .gray svg{background:var(--edge);color:var(--muted)}
.vx-ledger .violet{color:var(--brand);background:var(--lav);border-color:#b792ef}
.vx-ledger .amber{color:#803d00;background:#fff5e4;border-color:#efbb69}
.vx-ledger .amber svg{color:#a65500;background:#ffeaca}
.vx-ledger .violet svg{background:color-mix(in srgb,var(--brand) 12%,var(--lav))}
.dark .vx-ledger .amber{background:#432e1a;color:#ffda9b}
.vx-ledger .panel{padding:0 14px 14px}
.vx-ledger nav{display:flex;gap:18px;overflow:auto;border-bottom:1px solid var(--edge)}
.vx-ledger nav button{white-space:nowrap;padding:10px 8px;border-bottom:3px solid transparent;color:var(--muted)}
.vx-ledger nav [aria-pressed=true]{color:var(--brand);border-color:currentColor}
.vx-ledger .filters{display:grid;grid-template-columns:1.2fr 1fr 1fr 1fr;gap:10px;align-items:end;margin:10px 0 12px;font-size:13px}
.vx-ledger :is(input,select,summary,.info,.scroll){border:1px solid var(--edge);border-radius:8px}
.vx-ledger :is(input,select,summary){width:100%;padding:6px 10px;background:var(--paper);color:inherit;min-height:36px}
.vx-ledger .with-icon{position:relative;min-width:0}
.vx-ledger .with-icon svg{position:absolute;left:12px;top:50%;transform:translateY(-50%);pointer-events:none}
.vx-ledger .with-icon :is(input,select){padding-left:35px!important}
.vx-ledger details{position:relative}
.vx-ledger summary{cursor:pointer;display:flex;gap:8px;align-items:center}.vx-ledger summary:after{content:"";width:7px;height:7px;border:solid currentColor;border-width:0 1.5px 1.5px 0;transform:rotate(45deg);margin-left:auto}
.vx-ledger .dates{position:absolute;z-index:5;background:var(--paper);padding:14px;box-shadow:0 8px 24px #24153d26;border-radius:8px;width:100%;min-width:210px}
.vx-ledger .scroll{overflow:auto;max-height:65vh}
.vx-ledger table{width:100%;border-spacing:0;border-collapse:separate;white-space:nowrap;font-variant-numeric:tabular-nums}
.vx-ledger :is(td,th){padding:8px 7px;font-size:13px;text-align:left;border-bottom:1px solid var(--edge)}
.vx-ledger thead th{position:sticky;top:0;background:var(--soft);color:var(--muted)}
.vx-ledger .num{text-align:right}
.vx-ledger .num button{margin-left:auto}
.vx-ledger tfoot>* >*{position:sticky;bottom:0;background:var(--lav);font-weight:750;font-size:14px}
.vx-ledger .badge{width:fit-content;border-radius:10px;font-weight:600;padding:3px 6px;font-size:12px;gap:4px}
.vx-ledger .info{margin-top:12px;background:var(--soft);padding:13px;color:var(--muted)}
.vx-ledger button:hover{color:var(--brand);background:var(--lav)}
.vx-ledger :focus-visible{outline:2px solid var(--brand);outline-offset:-2px}
.vx-ledger .card b{font-size:13px}
.vx-ledger .badge svg{width:15px;height:15px}
.vx-ledger .filters select{padding-right:28px}
.vx-ledger .scroll table{min-width:0!important}
.vx-ledger .scroll tbody td:is(:nth-child(2),:nth-child(3),:nth-child(4)){white-space:normal!important;overflow-wrap:anywhere;max-width:17vw}
.vx-ledger th button{gap:4px;white-space:normal;text-align:inherit;line-height:1.25}
@media(max-width:1350px){.vx-ledger .cards:has(>:nth-child(6)) svg{display:none}}
@media(max-width:1100px){.vx-ledger .card svg{display:none}}
@media(max-width:1000px){.vx-ledger .filters,.vx-ledger .cards{grid-template-columns:repeat(2,minmax(0,1fr))}.vx-ledger .card:first-child{grid-column:1/-1}}
@media(max-width:600px){.vx-ledger .filters{grid-template-columns:1fr;gap:8px}.vx-ledger .card{padding:10px;font-size:12px}.vx-ledger .card:not(:first-child) svg{display:none}.vx-ledger .card strong{font-size:19px}.vx-ledger .panel{padding-inline:8px}}
</style>
<div class="vx-ledger" data-vx-no-pagination>
    <header>
        <div><h1>Uncharged Ledgers</h1><p>Approved ledger amounts not fully applied to payroll.</p></div>
        <button type="button" class="export" wire:click="export" wire:loading.attr="disabled"><x-heroicon-o-arrow-down-tray /> Export CSV</button>
    </header>
    <div class="cards" style="--card-count:{{ count($cards) }}">
        @foreach($cards as $label=>[$icon,$tone])
            @php $items = $label === '' ? $all : $groups->get($label, collect()); @endphp
            <button type="button" class="card {{ $tone }}" wire:click="$set('status', '{{ $label }}')">
                {!! svg('heroicon-o-'.$icon)->toHtml() !!}
                <span><b>{{ $label ?: 'Total undeducted' }}</b><strong>{{ $money($items->sum('remaining_amount')) }}</strong>
                {{ $items->count() }} {{ Str::plural('entry', $items->count()) }}</span>
            </button>
        @endforeach
    </div>
    <div class="panel">
        <nav aria-label="Ledger status">
            @foreach(array_keys($cards) as $label)
                <button type="button" wire:click="$set('status', '{{ $label }}')" aria-pressed="{{ $status === $label ? 'true':'false' }}">{{ $label ?: 'All entries ('.$all->count().')' }}</button>
            @endforeach
        </nav>
        <div class="filters" data-native-select>
            <div>Date range
                <details wire:key="ledger-dates" x-on:click.outside="$el.open=false" x-on:keydown.escape="$el.open=false">
                    <summary><x-heroicon-o-calendar-days /> {{ $dateLabel($from) }} – {{ $dateLabel($until) }} UTC</summary>
                    <div class="dates"><label>From (UTC)<input type="date" wire:model.live="from"></label><label>Through (UTC)<input type="date" wire:model.live="until"></label></div>
                </details>
            </div>
            <div class="with-icon"><x-heroicon-o-user /><select wire:model.live="streamer" aria-label="Streamer"><option value="">All streamers</option>
                @foreach($this->streamers as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
            </select></div>
            <div class="with-icon"><x-heroicon-o-signal /><select wire:model.live="channel" aria-label="Channel"><option value="">All channels</option>
                @foreach($channels as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach
            </select></div>
            <div class="with-icon"><x-heroicon-o-magnifying-glass /><input type="search" wire:model.live.debounce.300ms="search" maxlength="200" placeholder="Search entries…" aria-label="Search entries"></div>
        </div>
        @foreach($errors->all() as $message)<p role="alert">{{ $message }}</p>@endforeach
        <div class="scroll" tabindex="0" role="region" aria-label="Ledger entries">
            <table>
                <thead><tr>
                    @foreach(\App\Filament\Pages\UnchargedLedgers::COLUMNS as $field=>$title)
                        <th scope="col" class="{{ $loop->index>=5?'num':'' }}" aria-sort="{{ $sort===$field ? ($ascending?'ascending':'descending'):'none' }}">
                            <button type="button" wire:click="sortBy('{{ $field }}')">{{ $title }} <span aria-hidden="true">{{ $sort===$field && $ascending?'▴':'▾' }}</span></button>
                        </th>
                    @endforeach
                </tr></thead>
                <tbody>
                @forelse($rows as $row)
                    <tr wire:key="uncharged-ledger-{{ $row->id }}-{{ $row->streamer_id }}">
                        <td title="{{ $row->created_date }}">{{ $dateLabel(substr($row->created_date,0,10)) }}</td>
                        <td>{{ $row->streamer }}</td><td>{{ $row->channel ?: '—' }}</td><td>{{ $row->show_title ?: '—' }}</td>
                        <td><span class="badge {{ $cards[$row->report_status][1] }}">{!! svg('heroicon-o-'.$cards[$row->report_status][0])->toHtml() !!}{{ $row->report_status }}</span></td>
                        @foreach(['amount','deducted_amount','remaining_amount'] as $field)<td class="num">{{ $money($row->$field) }}</td>@endforeach
                    </tr>
                @empty
                    <tr><td colspan="8">No matching entries.</td></tr>
                @endforelse
                </tbody>
                <tfoot><tr><th colspan="5" scope="row">Totals</th>
                    @foreach(['amount','deducted_amount','remaining_amount'] as $field)<td class="num">{{ $money($rows->sum($field)) }}</td>@endforeach
                </tr></tfoot>
            </table>
        </div>
        <p class="info"><x-heroicon-o-information-circle /> Negative amounts are charges. Positive amounts are credits. Track-only and waived entries are for reference only. Partial deductions may be intentional.</p>
    </div>
</div>
</x-filament-panels::page>
