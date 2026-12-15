@php
    $pageRoute = $nativeAccounting ? 'filament.admin.pages.accounting-reports' : ($report === 'loans' ? 'accounting.loans' : 'accounting.reports');
    $downloadRoute = $report === 'loans' ? 'accounting.loans.download' : 'accounting.reports.download';
    $params = ['report'=>$report,'business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until'],'compare'=>$filters['compare'] ?? 'none'];
    if ($report === 'sales') {
        $params += array_intersect_key($filters,array_flip(['streamer','channels','group','sort','direction']));
    }
@endphp
<header id="accounting-report-top" @class(['accounting-mockup-header', 'accounting-workbook-header'=>$report === 'sales'])>
    <h2>{{ $report === 'sales' ? 'Accounting workbook' : 'Accounting reports' }}</h2>
    @if($businesses->isNotEmpty() && $report === 'sales')
        <div class="accounting-workbook-exports">
            <a class="accounting-workbook-download" href="{{ route($downloadRoute,$params+['format'=>'csv']) }}"><x-filament::icon icon="heroicon-o-arrow-down-tray" /> Download CSV</a>
            <a href="{{ route($downloadRoute,$params+['format'=>'xlsx']) }}"><x-filament::icon icon="heroicon-o-arrow-up-tray" /> Export workbook .xlsx</a>
        </div>
    @endif
    @if($businesses->isNotEmpty())
        <form class="accounting-mockup-controls" method="get" action="{{ route($pageRoute, $pageRoute === 'accounting.reports' ? ['report'=>$report] : []) }}#accounting-report-top">
            <input type="hidden" name="report" value="{{ $report }}">
            @if($report === 'profit')
                <input type="hidden" name="view" value="{{ request('view','table') }}">
            @endif
            @if($report === 'sales')<label class="accounting-workbook-select"><span>Business:</span>@endif
            <select name="business" aria-label="Business" required>
                @foreach($businesses as $id=>$name)
                    <option value="{{ $id }}" @selected((int)$id === $businessId)>{{ $name }}</option>
                @endforeach
            </select>
            @if($report === 'sales')
                </label>
                <label class="accounting-workbook-select"><span>Streamer:</span><select name="streamer" aria-label="Streamer">
                    <option value="">All streamers</option>
                    @foreach($salesOptions['streamers'] as $id=>$name)
                        <option value="{{ $id }}" @selected((int)($filters['streamer']??0)===(int)$id)>{{ $name }}</option>
                    @endforeach
                </select></label>
                <details class="accounting-mockup-menu">
                    <summary><x-filament::icon icon="heroicon-o-square-3-stack-3d" /> Channel: {{ empty($filters['channels']) ? 'All channels' : count($filters['channels']).' selected' }}</summary>
                    <div class="accounting-mockup-popover accounting-channel-options" x-data="{ search:'' }">
                        <input type="search" aria-label="Search channels" placeholder="Search channels" x-model="search">
                        <div class="accounting-channel-tools">
                            <button type="button" class="secondary" @click="$el.closest('.accounting-channel-options').querySelectorAll('input[name]').forEach(input => input.checked=true)">Select all</button>
                            <button type="button" class="secondary" @click="$el.closest('.accounting-channel-options').querySelectorAll('input[name]').forEach(input => input.checked=false)">Reset</button>
                        </div>
                        @forelse($salesOptions['channels'] as $id=>$name)
                            <label x-show="$el.textContent.toLowerCase().includes(search.trim().toLowerCase())"><input type="checkbox" name="channels[]" value="{{ $id }}" @checked(in_array((int)$id,array_map('intval',$filters['channels']??[]),true))> {{ $name }}</label>
                        @empty
                            <span>No channels in this period</span>
                        @endforelse
                    </div>
                </details>
            @endif
            <details class="accounting-mockup-menu">
                <summary><x-filament::icon icon="heroicon-o-calendar-days" /> {{ \Illuminate\Support\Carbon::parse($filters['from'])->format('M j') }} – {{ \Illuminate\Support\Carbon::parse($filters['until'])->format('M j, Y') }}</summary>
                <div class="accounting-mockup-popover">
                    <label>From<input type="date" name="from" value="{{ $filters['from'] }}" required></label>
                    <label>Through<input type="date" name="until" value="{{ $filters['until'] }}" required></label>
                    @if($report === 'profit')
                        <label>Compare to<select name="compare"><option value="none">No comparison</option><option value="previous" @selected(($filters['compare']??'none')==='previous')>Previous period</option></select></label>
                    @endif
                </div>
            </details>
            @if($report === 'sales')
                <label class="accounting-workbook-select"><span>Group by:</span><select name="group" aria-label="Group by">
                    @foreach(['none'=>'None','streamer'=>'Streamer','timeline'=>'Streamer › Month › Week › Day'] as $key=>$label)
                        <option value="{{ $key }}" @selected(($filters['group']??'none')===$key)>{{ $label }}</option>
                    @endforeach
                </select></label>
                @if(($filters['group'] ?? 'none') !== 'none')
                    <label class="accounting-workbook-expand" x-data>
                        <input type="checkbox" @change="$dispatch('accounting-sheet-expand', $event.target.checked)">
                        Expand all
                    </label>
                    <button type="button" class="secondary" x-data @click="$dispatch('accounting-sheet-expand', false); $el.previousElementSibling.querySelector('input').checked=false">Collapse all</button>
                @endif
            @endif
            <button type="submit">Apply filters</button>
            @unless($report === 'sales')
            <a class="accounting-mockup-primary" href="{{ route($downloadRoute,$params+['format'=>'csv']) }}"><x-filament::icon icon="heroicon-o-arrow-down-tray" /> Download CSV</a>
            <details class="accounting-mockup-menu">
                <summary><x-filament::icon icon="heroicon-o-arrow-up-tray" /> Export all</summary>
                <div class="accounting-mockup-popover">
                    @foreach(['csv'=>'CSV','xlsx'=>'Excel','pdf'=>'PDF'] as $format=>$label)
                        <a href="{{ route($downloadRoute,$params+['format'=>$format]) }}"><x-filament::icon icon="heroicon-o-document-arrow-down" class="h-4 w-4 shrink-0" aria-hidden="true" /> {{ $label }}</a>
                    @endforeach
                </div>
            </details>
            @endunless
        </form>
    @endif
</header>
@unless($report === 'sales')
    @include('accounting.workbook-tabs')
@endunless
