@php
    $pairChannels = collect($bizNet['channels'])->filter(fn ($c) => \App\Services\BusinessChannelNet::isPairChannel($c['channel']));
    $otherChannels = collect($bizNet['channels'])->reject(fn ($c) => \App\Services\BusinessChannelNet::isPairChannel($c['channel']));
    $pair = $bizNet['pair'];
    $chargebackCount = collect($bizNet['channels'])->sum('chargeback_entries');
@endphp
<section class="vxw-card" data-vx-business-net data-vx-vcx-pair-net>
    <div class="vxw-card-head">
        <h3 class="vxw-h2">VCX net streams · Breaks + Cards</h3>
        <span class="vxw-pill vxw-pill--accent" data-vx-pair-whatnot-net>{{ $money($pair['after_chargebacks']) }}</span>
    </div>
    <div class="vxw-card-body">
        <p class="vxw-meta" style="margin:0 0 8px">Whatnot net after channel corrections · {{ $pair['shows'] }} {{ \Illuminate\Support\Str::plural('show', $pair['shows']) }} · {{ $run->week_start?->format('M j') }} – {{ $run->week_end?->format('M j') }}</p>
        <style>.vx-cb-link{color:inherit;text-align:left;text-decoration:underline;text-decoration-style:dotted;text-underline-offset:3px}.vx-cb-link:hover{color:var(--primary-600,#4f46e5)}</style>
        @if($pairChannels->isEmpty())
            <p class="vxw-meta">No VCX shows on Breaks or Cards in this period.</p>
        @else
            <dl class="vxw-dl">
                @foreach($pairChannels as $c)
                    <div><dt>{{ $c['channel'] }} <span class="vxw-meta">({{ $c['shows'] }} {{ \Illuminate\Support\Str::plural('show', $c['shows']) }})</span></dt><dd>{{ $money($c['net']) }}</dd></div>
                    @if($c['chargeback_entries'] > 0)
                        <div data-vx-channel-chargebacks><dt style="padding-left:12px"><button type="button" class="vx-cb-link" wire:click="mountAction('channelChargebacks', { channel: @js($c['channel']) })">Ledger chargebacks <span class="vxw-meta">({{ $c['chargeback_entries'] }})</span></button></dt><dd style="white-space:nowrap">{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $c['chargebacks']) }}</dd></div>
                    @endif
                @endforeach
                <div><dt><strong>Breaks + Cards total</strong></dt><dd><strong>{{ $money($pair['net']) }}</strong></dd></div>
                @if($pairChannels->sum('chargeback_entries') > 0)
                    <div><dt>Ledger chargebacks (charged to the channel)</dt><dd style="white-space:nowrap">{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $pair['chargebacks']) }}</dd></div>
                    <div><dt><strong>Net after chargebacks</strong></dt><dd><strong>{{ $money($pair['after_chargebacks']) }}</strong></dd></div>
                @endif
            </dl>
        @endif
        <p class="vxw-meta mt-2">Revenue on shows hosted by VCX streamers; not personal payroll or a bank transfer.</p>
        @if($otherChannels->isNotEmpty() || $chargebackCount > 0)
            <details class="mt-3">
                <summary class="vxw-meta cursor-pointer font-semibold">Other channels and all-channel reconciliation</summary>
                <dl class="vxw-dl mt-2">
                    @foreach($otherChannels as $c)
                        <div><dt>{{ $c['channel'] }} <span class="vxw-meta">({{ $c['shows'] }} {{ \Illuminate\Support\Str::plural('show', $c['shows']) }})</span></dt><dd>{{ $money($c['net']) }}</dd></div>
                        @if($c['chargeback_entries'] > 0)
                            <div data-vx-channel-chargebacks><dt style="padding-left:12px"><button type="button" class="vx-cb-link" wire:click="mountAction('channelChargebacks', { channel: @js($c['channel']) })">Ledger chargebacks ({{ $c['chargeback_entries'] }})</button></dt><dd>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $c['chargebacks']) }}</dd></div>
                        @endif
                    @endforeach
                    <div><dt>All-channel Whatnot net</dt><dd>{{ $money($bizNet['total']) }}</dd></div>
                    @if($chargebackCount > 0)
                        <div><dt>All-channel ledger corrections</dt><dd>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float) $bizNet['chargebacks']) }}</dd></div>
                        <div><dt><strong>All-channel net after corrections</strong></dt><dd><strong>{{ $money($bizNet['total_after_chargebacks']) }}</strong></dd></div>
                    @endif
                </dl>
                @if($chargebackCount > 0)
                    <button type="button" class="vxw-btn vxw-btn--sm mt-3" style="width:100%;justify-content:center" wire:click="mountAction('channelChargebacks')">
                        <x-filament::icon icon="heroicon-m-receipt-refund" style="width:16px;height:16px" /> View all {{ $chargebackCount }} ledger chargebacks
                    </button>
                @endif
            </details>
        @endif
        @if(($bizNet['marketplace_conflicts'] ?? 0) > 0)
            <p class="vxw-meta text-amber-600">{{ $bizNet['marketplace_conflicts'] }} marketplace ledger attribution {{ \Illuminate\Support\Str::plural('conflict', $bizNet['marketplace_conflicts']) }} excluded from channel corrections. Review Marketplace Sales before relying on these figures.</p>
        @endif
    </div>
</section>
