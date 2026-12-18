@php
    $money = fn ($value) => \App\Support\AccountingDisplay::money($value);
    $canLink = !auth()->user()->isAccounting();
    $link = function (string $label, ?string $resource, $id, string $page = 'view') use ($canLink) {
        if (!$canLink || !$resource || !$id) return e($label);
        return '<a href="'.e($resource::getUrl($page, ['record' => $id])).'">'.e($label).'</a>';
    };
    $payoutLink = fn ($id) => $link('payout #'.$id, \App\Filament\Resources\PayoutResource::class, $id);
    $runLink = fn ($id) => $id ? $link('pay run #'.$id, \App\Filament\Resources\WeeklyPayoutBatchResource::class, $id) : 'no pay run';
    $grossSource = match (true) {
        $line->gross_source === 'completed_earnings' => 'Completed Whatnot earnings recorded on '.$link('the show', \App\Filament\Resources\ShowResource::class, $line->show_id).'.',
        $line->gross_source === 'estimated_net' => 'Estimated Whatnot net after fees on '.$link('the show', \App\Filament\Resources\ShowResource::class, $line->show_id).'; completed earnings replace it once settled.',
        str_starts_with((string) $line->gross_source, 'marketplace_') => 'Marketplace net for order #'.e($line->order_id).' ('.e(str(substr($line->gross_source, 12))->headline()).').',
        default => 'Not recorded yet.',
    };
    $costSource = match ($line->cost_source) {
        'payout' => 'Recorded on '.$payoutLink($line->cost_record_id).' when the pay run was calculated.',
        'deduction_request' => 'Approved '.$link('product deduction #'.$line->cost_record_id, \App\Filament\Resources\DeductionRequestResource::class, $line->cost_record_id).'.',
        'streamer_log' => 'Admin-approved '.$link('streamer log #'.$line->cost_record_id, \App\Filament\Resources\StreamerLogResource::class, $line->cost_record_id, 'edit').'.',
        'marketplace_inputs' => 'Marketplace accounting product cost recorded on order #'.e($line->cost_record_id).'.',
        default => 'Not recorded yet.',
    };
    $snapshot = $line->snapshot;
    $burdenTypes = ['profit_share', 'hybrid', 'shift_share'];
    $burdenSource = match (true) {
        $line->source !== 'show' => $line->burden_amount === null ? 'Marketplace burden not recorded yet.' : 'Marketplace accounting burden recorded on order #'.e($line->order_id).'.',
        $snapshot === null => 'No single payout line for this streamer, so no burden snapshot.',
        in_array($snapshot->type, $burdenTypes, true) => 'Recorded on '.$payoutLink($snapshot->id).' ('.e(str($snapshot->type)->headline()).'): '.e($snapshot->shipments ?? '—').' shipments and '.e($snapshot->hours ?? '—').' hours at the burden rates in effect when '.$runLink($snapshot->run).' was calculated.',
        default => 'Not charged on '.e(str($snapshot->type)->headline()).' compensation ('.$payoutLink($snapshot->id).').',
    };
    $title = $line->source === 'show' ? $link($line->title ?: 'Untitled show', \App\Filament\Resources\ShowResource::class, $line->show_id) : e($line->title ?: 'Marketplace order #'.$line->order_id);
@endphp
<section class="breakdown" id="show-breakdown" aria-labelledby="show-breakdown-title" data-breakdown-total="{{ $line->business }}">
    <header>
        <div>
            <h3 id="show-breakdown-title">How this {{ $line->source === 'show' ? 'show' : 'sale' }} was calculated</h3>
            <p>{!! $title !!} · {{ \Illuminate\Support\Carbon::parse($line->show_date)->format('M j, Y') }}{{ $line->channel ? ' · '.$line->channel : '' }} · the same figures as the Totals / Profit worksheet.</p>
        </div>
        <a href="{{ request()->fullUrlWithQuery(['show' => null, 'order' => null]) }}">Close</a>
    </header>
    <ol>
        <li><strong>Gross Rev</strong><span class="why">{!! $grossSource !!}</span><strong>{{ $money($line->gross_show_revenue) }}</strong></li>
        <li><strong>− Product Cost</strong><span class="why">{!! $costSource !!}</span><strong>{{ $money($line->product_cost) }}</strong></li>
        <li><strong>− Burden Rate</strong><span class="why">{!! $burdenSource !!}</span><strong>{{ $money($line->burden_amount) }}</strong></li>
        <li class="total"><strong>= Net Rev</strong><span class="why">Gross Rev − Product Cost − Burden Rate: {{ $money($line->gross_show_revenue) }} − {{ $money($line->product_cost) }} − {{ $money($line->burden_amount) }}</span><strong data-breakdown="basis">{{ $money($line->net_revenue_basis) }}</strong></li>
        <li><strong>− Compensation</strong>
            <span class="why">
                @if($line->source === 'house')
                    House sales pay no streamer compensation.
                @elseif($line->direct->isEmpty())
                    No direct compensation line recorded.
                @else
                    Direct compensation on closed pay runs: calculated payout + loan deduction + ledger deduction − included tips.
                    <ul class="sub">
                        @foreach($line->direct as $payout)
                            <li><span>{!! $payoutLink($payout->id) !!} · {{ str($payout->type)->headline() }} · {!! $runLink($payout->run) !!}{{ $payout->run_status ? ' ('.str($payout->run_status)->headline().')' : '' }}: {{ $money($payout->calculated_payout) }} + {{ $money($payout->loan) }} + {{ $money($payout->ledger) }} − {{ $money($payout->tips) }}</span><strong>{{ $money($payout->amount) }}</strong></li>
                        @endforeach
                    </ul>
                @endif
            </span>
            <strong data-breakdown="compensation">{{ $money($line->compensation) }}</strong></li>
        <li class="total"><strong>= Bus Rev</strong><span class="why">Net Rev − Compensation: {{ $money($line->net_revenue_basis) }} − {{ $money($line->compensation) }}</span><strong data-breakdown="business">{{ $money($line->business) }}</strong></li>
        <li><strong>Hours Streamed</strong><span class="why">{{ $snapshot ? 'Hours recorded on the payout snapshot.' : ($line->source === 'show' ? 'No payout snapshot.' : 'Marketplace sales have no stream hours.') }}</span><strong>{{ $line->hours_worked === null ? '—' : number_format((float) $line->hours_worked, 2) }}</strong></li>
    </ol>
    @if($line->incomplete)
        <p class="excluded"><strong>Not complete yet:</strong> {{ implode('; ', $line->incomplete) }}. Totals that depend on this line show — until it is recorded.</p>
    @endif
    @if($line->excluded->isNotEmpty())
        <p class="excluded"><strong>Other payout lines on this show, not part of Bus Rev:</strong>
            @foreach($line->excluded as $payout){!! $payoutLink($payout->id) !!} {{ str($payout->type)->headline() }} {{ $money($payout->amount) }}@if(!$loop->last); @endif @endforeach.
            Hourly, tip and other pay lines are paid through payroll and counted in monthly salaries where mapped.</p>
    @endif
</section>
