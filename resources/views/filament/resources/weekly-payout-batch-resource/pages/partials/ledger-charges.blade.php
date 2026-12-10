{{-- One person's ledger chargebacks on a pay run, as small cards. --}}
@php
    $labels = \App\Services\LedgerChargeReport::LABELS;
    $carried = $plan['carried'] ?? [];
@endphp
<style>
.vx-lc{display:grid;gap:8px;margin:4px 0 10px}
.vx-lc-head{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:.8125rem;font-weight:700}
.vx-lc-grid{display:grid;gap:8px;grid-template-columns:repeat(auto-fill,minmax(230px,1fr))}
.vx-lc-card{display:flex;flex-direction:column;gap:6px;padding:10px 12px;border:1px solid var(--vxw-line,#e5e7eb);border-left:3px solid var(--vxw-bad,#dc2626);border-radius:12px;background:var(--vxw-surface,#fff)}
.vx-lc-card.is-removed{border-left-color:#9ca3af;opacity:.75}
.vx-lc-card.is-carried{border-left-color:var(--vxw-warn,#d97706)}
.vx-lc-card.is-credit{border-left-color:var(--vxw-ok,#059669)}
.vx-lc-top{display:flex;align-items:flex-start;justify-content:space-between;gap:8px}
.vx-lc-what{min-width:0;font-size:.8125rem;font-weight:600;line-height:1.3;overflow-wrap:anywhere}
.vx-lc-amt{flex:none;font-weight:800;font-variant-numeric:tabular-nums}
.vx-lc-meta{font-size:.75rem;color:var(--vxw-muted,#6b7280);overflow-wrap:anywhere}
.vx-lc-note{font-size:.75rem;border-radius:8px;padding:5px 8px;background:var(--vxw-warn-soft,#fffbeb);color:var(--vxw-warn,#92400e)}
.vx-lc-acts{display:flex;flex-wrap:wrap;gap:6px;margin-top:2px}
.vx-lc-card s{opacity:.7}
</style>
<section class="vx-lc" aria-label="Ledger chargebacks">
    <div class="vx-lc-head">
        <span>Ledger chargebacks
            @isset($personName)<button type="button" class="vxw-meta" style="margin-left:6px;font-weight:500;text-decoration:underline;text-underline-offset:2px" wire:click="mountAction('runChargebacks', { streamer: @js($personName) })">View list</button>@endisset
        </span>
        @if($draft && $carried !== [])<span class="vxw-meta" style="font-weight:500">Charges that don't fit this week's pay move to the next run.</span>@endif
    </div>
    <div class="vx-lc-grid">
        @foreach($charges as $charge)
            @php
                $entry = $charge->ledgerEntry;
                $status = $charge->displayStatus($plan ?? null);
                $amount = (float) $charge->amount;
                $statusLabel = match ($status) {
                    'pending' => $amount < 0 ? 'Gives back' : 'Will deduct',
                    'carried' => 'Next run',
                    default => \App\Models\PayRunLedgerCharge::STATUS_LABELS[$status] ?? ucfirst($status),
                };
                $pill = match ($status) { 'deducted' => 'vxw-pill--bad', 'carried' => 'vxw-pill--warn', 'removed', 'not_deducted' => '', default => $amount < 0 ? 'vxw-pill--ok' : 'vxw-pill--bad' };
            @endphp
            <article wire:key="ledger-charge-{{ $charge->id }}" @class(['vx-lc-card', 'is-removed' => in_array($status, ['removed', 'not_deducted'], true), 'is-carried' => $status === 'carried', 'is-credit' => $amount < 0 && $status !== 'removed'])>
                <div class="vx-lc-top">
                    <div class="vx-lc-what">{{ $labels[$charge->category] ?? ucfirst($charge->category) }}@if($entry?->message) · {{ \Illuminate\Support\Str::limit($entry->message, 60) }}@endif</div>
                    <div class="vx-lc-amt">
                        @if(in_array($status, ['removed', 'not_deducted'], true))<s>{{ $money(abs($amount)) }}</s>@else{{ $amount < 0 ? '+' : '−' }}{{ $money(abs($amount)) }}@endif
                    </div>
                </div>
                <div class="vx-lc-meta">
                    {{ $entry?->created_date?->format('M j') }}
                    @if($entry?->whatnot_order_id && $entry->whatnot_order_id !== '-') · Order {{ $entry->whatnot_order_id }}@endif
                    @if($charge->show) · {{ \Illuminate\Support\Str::limit($charge->show->title, 40) }}@endif
                </div>
                <div><span class="vxw-pill {{ $pill }}" style="height:20px;font-size:11px">{{ $statusLabel }}</span>
                    @if($charge->edited && (float) $charge->amount !== round(-(float) $charge->ledger_amount, 2) && $status !== 'removed')<span class="vxw-meta"> · ledger {{ $money(abs((float) $charge->ledger_amount)) }}</span>@endif
                </div>
                @if($charge->reason)
                    <div class="vx-lc-note">{{ $charge->reason }}@if($charge->updater) — {{ $charge->updater->name }}@endif</div>
                @endif
                @if($draft && $canManage)
                    <div class="vx-lc-acts">
                        @if($charge->status === 'removed')
                            <button type="button" class="vxw-btn vxw-btn--sm" wire:click="restoreLedgerCharge({{ (int) $charge->id }})" wire:confirm="Put this chargeback back on the pay run at its ledger amount?">Restore</button>
                        @else
                            <button type="button" class="vxw-btn vxw-btn--sm" wire:click="mountAction('editLedgerCharge', { charge_id: {{ (int) $charge->id }} })"><x-filament::icon icon="heroicon-m-pencil-square" /> Edit</button>
                            <button type="button" class="vxw-btn vxw-btn--sm" wire:click="mountAction('removeLedgerCharge', { charge_id: {{ (int) $charge->id }} })"><x-filament::icon icon="heroicon-m-x-mark" /> Remove</button>
                        @endif
                    </div>
                @endif
            </article>
        @endforeach
    </div>
</section>
