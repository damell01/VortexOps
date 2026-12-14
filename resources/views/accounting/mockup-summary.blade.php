@php
    $money = \App\Support\AccountingDisplay::money(...);
    $sum = function ($group, $key) {
        $values = $group->pluck($key);
        return $values->isEmpty() || $values->containsStrict(null) ? null : $values->sum();
    };
    $cards = match ($report) {
        'sales' => ['Gross Rev (after Whatnot fees)'=>$sum($rows,'sales_revenue'),'Recorded tips'=>$sum($rows,'tips')],
        'payroll' => ['Gross pay'=>$sum($rows,'compensation'),'Loan deductions'=>$sum($rows,'loan'),'Ledger deductions'=>$sum($rows,'ledger'),'Net payout'=>$sum($rows,'net')],
        'loans' => ['Current balance'=>$sum($rows,'current_balance'),'Period payments'=>$sum($rows,'period_total_payments'),'Payroll deductions'=>$sum($rows,'period_payroll_payments'),'Manual payments'=>$sum($rows,'period_manual_payments')],
    };
    [$title,$icon,$description,$headings] = match ($report) {
        'sales' => ['Daily sales','shopping-cart','Sales by day, with a breakdown by source and channel.',['Date','Gross Rev (after Whatnot fees)','Tips']],
        'payroll' => ['Payroll by streamer','user-group','Finalized pay for the selected period.',['Streamer','Sales pay','Tips','Profit share','Other pay','Net payout']],
        'loans' => ['Loan accounts','wallet','Dates filter payments. Balances are current.',['Borrower','Original','Repaid','Balance','Period payments']],
    };
    $groups = match ($report) {
        'payroll' => $rows->groupBy('streamer'),
        'sales' => $rows->groupBy('date')->sortKeysDesc(),
        'loans' => $rows->groupBy('loan_id'),
    };
@endphp
<div class="accounting-mockup-kpis">
    @foreach($cards as $label=>$amount)
        <div><x-filament::icon :icon="'heroicon-o-'.['circle-stack','chart-bar','square-3-stack-3d','arrow-trending-up'][$loop->index]" /><span>{{ $label }}<strong>{{ $money($amount) }}</strong></span></div>
    @endforeach
</div>
<section class="accounting-mockup-panel" aria-label="{{ $title }}"
    x-data="{ query:'', status:'', page:1, size:5, statuses:@js($report === 'loans' ? $groups->map(fn ($group) => $group->first()['current_status'])->values() : []), names:@js($groups->map(fn ($group,$key) => (string) ($report==='loans' ? data_get($group->first(),'streamer') : $key))->values()), get matches(){return this.names.map((name,index)=>({name,index})).filter(row=>row.name.toLowerCase().includes(this.query.trim().toLowerCase()) && (!this.status || this.statuses[row.index]===this.status))}, get pages(){return Math.max(1,Math.ceil(this.matches.length/this.size))}, shown(index){return this.matches.slice((this.page-1)*this.size,this.page*this.size).some(row=>row.index===index)} }">
    <div class="accounting-mockup-panel-heading">
        <x-filament::icon :icon="'heroicon-o-'.$icon" />
        <div><h2>{{ $title }}</h2><p>{{ $description }}</p></div>
        @if($report !== 'sales')
            <input type="search" aria-label="{{ $report === 'loans' ? 'Find borrower' : 'Find streamer' }}" placeholder="{{ $report === 'loans' ? 'Find borrower' : 'Find streamer' }}" x-model="query" @input="page=1">
        @endif
        @if($report === 'loans')
            <select aria-label="Loan status" x-model="status" @change="page=1">
                <option value="">Status: All</option>
                @foreach($rows->pluck('current_status')->unique()->sort() as $status)
                    <option value="{{ $status }}">{{ str($status)->headline() }}</option>
                @endforeach
            </select>
        @endif
        @if($report === 'sales')
            <a class="accounting-mockup-detail-link" href="#accounting-full-results" @click="document.getElementById('accounting-full-results').open=true">By show</a>
        @endif
    </div>
    <div class="accounting-mockup-scroll" role="region" aria-label="{{ $title }} results" tabindex="0">
        <table class="accounting-mockup-table">
            <thead><tr>@foreach($headings as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
            @foreach($groups as $name=>$group)
                @php
                    $first = $group->first();
                    $label = $report === 'loans' ? ($first['streamer'] ?? 'Unknown borrower') : $name;
                    $repaid = $report === 'loans' && $first['original_amount'] > 0 ? max(0,min(100,round(100*($first['original_amount']-$first['current_balance'])/$first['original_amount']))) : null;
                    $values = match ($report) {
                        'sales' => [$money($sum($group,'sales_revenue')),$money($sum($group,'tips'))],
                        'payroll' => array_map(fn ($key) => $money($sum($group,$key)), ['sales_pay','tips_pay','profit_share_pay','other_pay','net']),
                        'loans' => [$money($first['original_amount']),$repaid === null ? '—' : $repaid.'%',$money($first['current_balance']),$money($first['period_total_payments'])],
                    };
                @endphp
                <tbody x-data="{ expanded:false }" x-show="shown({{ $loop->index }})" :class="{ 'is-expanded':expanded }">
                    <tr><th scope="row"><button type="button" @click="expanded=!expanded" :aria-expanded="expanded"><span aria-hidden="true" x-text="expanded?'⌄':'›'">›</span>{{ $label }}</button></th>
                        @foreach($values as $value)
                            <td>
                                @if($report === 'loans' && $loop->index === 1 && $repaid !== null)
                                    <progress max="100" value="{{ $repaid }}" aria-label="Repaid"></progress>
                                @endif
                                {{ $value }}
                            </td>
                        @endforeach
                    </tr>
                    <tr class="accounting-mockup-detail" x-show="expanded" x-cloak><td colspan="{{ count($headings) }}">
                        @if($report === 'loans')
                            {{ $first['label'] }} · {{ str($first['current_status'])->headline() }} · Payroll deductions {{ $money($first['period_payroll_payments']) }} · Manual payments {{ $money($first['period_manual_payments']) }} · Other payments {{ $money($first['period_other_payments']) }}
                        @elseif($report === 'payroll')
                            <p>Included tips {{ $money($sum($group,'tips')) }} · Loan deductions {{ $money($sum($group,'loan')) }} · Ledger deductions {{ $money($sum($group,'ledger')) }}</p>
                            @foreach($group->groupBy('type') as $type=>$lines)
                                <p>{{ str($type)->headline() }} · {{ $money($sum($lines,'compensation')) }}</p>
                            @endforeach
                        @else
                            @foreach($group->groupBy(fn ($row) => $row->source.' · '.($row->channel ?? 'Unknown channel')) as $source=>$lines)
                                <p>{{ $source }} · Gross Rev {{ $money($sum($lines,'sales_revenue')) }} · Tips {{ $money($sum($lines,'tips')) }}</p>
                            @endforeach
                        @endif
                    </td></tr>
                </tbody>
            @endforeach
            <tbody x-show="matches.length === 0"><tr><td colspan="{{ count($headings) }}">No matching records.</td></tr></tbody>
        </table>
    </div>
    <div class="accounting-mockup-pagination" x-show="matches.length">
        <span aria-live="polite" x-text="`${(page-1)*size+1}–${Math.min(page*size,matches.length)} of ${matches.length}`"></span>
        <label>Rows per page <select x-model.number="size" @change="page=1"><option value="5">5</option><option value="10">10</option></select></label>
        <div><button type="button" @click="page--" :disabled="page===1">‹ Previous</button><span x-text="page + ' / ' + pages"></span><button type="button" @click="page++" :disabled="page===pages">Next ›</button></div>
    </div>
</section>
