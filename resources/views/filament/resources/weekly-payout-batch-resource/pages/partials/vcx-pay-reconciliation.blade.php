@php
    $vcxReconciliation = auth()->user()?->canSeeBusinessFinancials()
        ? app(\App\Services\VcxPayRunReconciliation::class)->forRun($run) : null;
    $formatPay = fn ($value) => ($value < 0 ? '−' : '') . '$' . number_format(abs($value), 2);
@endphp
@if($vcxReconciliation)
<section class="vxw-card" data-vx-collects-payouts>
    <div class="vxw-card-head">
        <h3 class="vxw-h2">Collects payouts · Breaks + Cards</h3>
        <span class="vxw-pill vxw-pill--accent">{{ $formatPay($vcxReconciliation['groups']['Breaks + Cards']['recorded']) }}</span>
    </div>
    <div class="vxw-card-body">
        @foreach($vcxReconciliation['channels'] as $channel => $amounts)
            <dl class="vxw-dl">
                <div><dt><strong>{{ $channel }}</strong></dt><dd><strong>{{ $formatPay($amounts['recorded']) }}</strong></dd></div>
            </dl>
        @endforeach
        <dl class="vxw-dl">
            @foreach(['wages'=>'Hourly & shipping pay','share'=>'Profit share / formula pay','marketplace'=>'Marketplace earnings (payroll)','other'=>'Other recorded pay','tips'=>'Included tips'] as $key => $label)
                <div><dt>{{ $label }}</dt><dd>{{ $formatPay($vcxReconciliation['groups']['Breaks + Cards'][$key]) }}</dd></div>
            @endforeach
            <div><dt>Loan withholding</dt><dd>{{ $formatPay(-$vcxReconciliation['groups']['Breaks + Cards']['loans']) }}</dd></div>
            <div><dt>Signed payroll ledger corrections</dt><dd>{{ $formatPay(-$vcxReconciliation['groups']['Breaks + Cards']['ledger']) }}</dd></div>
            <div><dt><strong>Breaks + Cards payout total</strong></dt><dd><strong>{{ $formatPay($vcxReconciliation['groups']['Breaks + Cards']['recorded']) }}</strong></dd></div>
            <div><dt>Other channels</dt><dd>{{ $formatPay($vcxReconciliation['groups']['Other channels']['recorded']) }}</dd></div>
            <div><dt>Unallocated</dt><dd>{{ $formatPay($vcxReconciliation['groups']['Unallocated']['recorded']) }}</dd></div>
            <div><dt><strong>All recorded run payouts</strong></dt><dd><strong>{{ $formatPay($vcxReconciliation['total']['recorded']) }}</strong></dd></div>
        </dl>
        @if(!$vcxReconciliation['matches_saved_total'])
            <p class="vxw-meta text-danger-600">Recorded lines differ from the saved run total ({{ $formatPay($vcxReconciliation['saved_run_total']) }}). Review before exporting.</p>
        @endif
        <p class="vxw-meta mt-2">{{ $vcxReconciliation['closed'] ? 'Recorded net pay after posted withholding; agrees with the saved payout lines.' : 'Draft recorded lines before any unposted finalization deductions. See the run’s expected net total for those deductions.' }} Tips and marketplace earnings are counted only once. Business-absorbed corrections belong in the separate channel net summary, not personal payroll. Hourly and shipping pay may be combined on a wage line.</p>
    </div>
</section>
@endif
