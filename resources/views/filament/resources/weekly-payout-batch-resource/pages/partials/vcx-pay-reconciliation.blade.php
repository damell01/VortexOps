@php
    $vcxReconciliation = auth()->user()?->canSeeBusinessFinancials()
        ? app(\App\Services\VcxPayRunReconciliation::class)->forRun($run, $loanPreview ?? null) : null;
    $formatPay = fn ($value) => ($value < 0 ? '−' : '') . '$' . number_format(abs($value), 2);
@endphp
@if($vcxReconciliation)
@php
    $projected = $vcxReconciliation['projection'];
    $reconciliation = $projected ?? $vcxReconciliation;
    $pair = $reconciliation['groups']['Breaks + Cards'];
    $recordedPair = $vcxReconciliation['groups']['Breaks + Cards']['recorded'];
    $pairChannels = array_filter($reconciliation['channels'], fn ($amounts, $channel) => \App\Services\BusinessChannelNet::isPairChannel($channel), ARRAY_FILTER_USE_BOTH);
    $payoutLabel = $projected !== null ? 'Expected net payout' : ($vcxReconciliation['closed'] ? 'Recorded net payout' : 'Recorded draft payout');
@endphp
<section class="vxw-card" data-vx-collects-payouts>
    <div class="vxw-card-head">
        <h3 class="vxw-h2">VCX payroll · Breaks + Cards</h3>
        <span class="vxw-pill vxw-pill--accent" data-vx-pair-payout>{{ $formatPay($pair['recorded']) }}</span>
    </div>
    <div class="vxw-card-body">
        <p class="vxw-meta" style="margin:0 0 8px">{{ $payoutLabel }} for this pay run · includes tips and applicable personal payroll corrections.</p>
        @if($pairChannels === [])
            <p class="vxw-meta">No Breaks or Cards payout lines on this run.</p>
        @else
            <dl class="vxw-dl">
                @foreach($pairChannels as $channel => $amounts)
                    <div><dt>{{ $channel }}</dt><dd>{{ $formatPay($amounts['recorded']) }}</dd></div>
                @endforeach
                @if($pair['tips'] != 0)
                    <div><dt>Included tips</dt><dd>{{ $formatPay($pair['tips']) }}</dd></div>
                @endif
                @if($pair['ledger'] != 0)
                    <div><dt>Signed payroll ledger corrections</dt><dd>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $pair['ledger']) }}</dd></div>
                @endif
                @if($pair['loans'] != 0)
                    <div><dt>Loan withholding</dt><dd>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $pair['loans']) }}</dd></div>
                @endif
            </dl>
        @endif
        @if($projected !== null && abs($recordedPair - $pair['recorded']) >= 0.01)
            <p class="vxw-meta">Recorded before expected withholding: {{ $formatPay($recordedPair) }}.</p>
        @elseif(!$vcxReconciliation['closed'] && $projected === null)
            <p class="vxw-meta text-amber-600">Expected withholding could not be tied to individual payout lines. See the run’s expected net total; this card shows only recorded amounts.</p>
        @endif
        <details class="mt-3">
            <summary class="vxw-meta cursor-pointer font-semibold">Payroll details and full run reconciliation</summary>
            <dl class="vxw-dl mt-2">
                @foreach(['wages'=>'Hourly & shipping pay','share'=>'Profit share / formula pay','marketplace'=>'Marketplace earnings (payroll)','other'=>'Other recorded pay','tips'=>'Included tips'] as $key => $label)
                    @if($pair[$key] != 0)
                        <div><dt>{{ $label }}</dt><dd>{{ $formatPay($pair[$key]) }}</dd></div>
                    @endif
                @endforeach
                @if($pair['loans'] != 0)
                    <div><dt>Loan withholding</dt><dd>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $pair['loans']) }}</dd></div>
                @endif
                @if($pair['ledger'] != 0)
                    <div><dt>Signed payroll ledger corrections</dt><dd>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $pair['ledger']) }}</dd></div>
                @endif
                <div><dt><strong>Breaks + Cards payout total</strong></dt><dd><strong>{{ $formatPay($pair['recorded']) }}</strong></dd></div>
                @foreach($reconciliation['channels'] as $channel => $amounts)
                    @if(!\App\Services\BusinessChannelNet::isPairChannel($channel) && $amounts['recorded'] != 0)
                        <div><dt>{{ $channel }} <span class="vxw-meta">(excluded from pair)</span></dt><dd>{{ $formatPay($amounts['recorded']) }}</dd></div>
                    @endif
                @endforeach
                <div><dt>Other channels</dt><dd>{{ $formatPay($reconciliation['groups']['Other channels']['recorded']) }}</dd></div>
                <div><dt>Unallocated</dt><dd>{{ $formatPay($reconciliation['groups']['Unallocated']['recorded']) }}</dd></div>
                @if($projected !== null)
                    <div><dt><strong>Expected net for all run payouts</strong></dt><dd><strong>{{ $formatPay($projected['total']) }}</strong></dd></div>
                @endif
                <div><dt><strong>All recorded run payouts</strong></dt><dd><strong>{{ $formatPay($vcxReconciliation['total']['recorded']) }}</strong></dd></div>
            </dl>
            <p class="vxw-meta mt-2">Tips and marketplace pay are counted once. Personal withholding follows the payout lines it is posted against, which may differ from the original charge's channel. Business-absorbed ledger corrections are in the separate Whatnot net summary. Monthly tips appear on their own run, when applicable.</p>
        </details>
        @if(!$vcxReconciliation['matches_saved_total'])
            <p class="vxw-meta text-danger-600">Recorded lines differ from the saved run total ({{ $formatPay($vcxReconciliation['saved_run_total']) }}). Review before exporting.</p>
        @endif
    </div>
</section>
@endif
