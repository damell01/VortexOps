@php
    $p = $preview;
    $money = fn ($value) => '$' . number_format((float) $value, 2);
    $payoutLines = $payoutLines ?? collect();
    $byPerson = $payoutLines->groupBy('streamer_id');
    $payRunLinks = \App\Support\PayRunRecordLinks::forLines($payoutLines);
@endphp
<style>
.vx-pp{display:grid;gap:14px}
.vx-pp-total{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px;padding:12px;border:1px solid rgb(229 231 235);border-radius:14px;background:rgb(249 250 251)}
.vx-pp-total small,.vx-pp-card small{display:block;font-size:.6875rem;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:rgb(107 114 128)}
.vx-pp-total b{display:block;margin-top:2px;font-size:1.05rem;font-variant-numeric:tabular-nums}
.vx-pp-total .is-net b{font-size:1.25rem;color:var(--primary-600,#4f46e5)}
.vx-pp-grid{display:grid;gap:10px;grid-template-columns:repeat(auto-fill,minmax(190px,1fr))}
.vx-pp-card{display:flex;flex-direction:column;gap:6px;padding:12px;border:1px solid rgb(229 231 235);border-radius:14px;background:#fff}
.vx-pp-name{font-size:.875rem;font-weight:700;line-height:1.3;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-pp-net{font-size:1.2rem;font-weight:800;font-variant-numeric:tabular-nums}
.vx-pp-row{display:flex;justify-content:space-between;gap:8px;font-size:.75rem;color:rgb(75 85 99);font-variant-numeric:tabular-nums}
.vx-pp-row .warn{color:#b45309;font-weight:600}
.vx-pp-details{border-top:1px solid var(--vx-border,#d1d5db);padding-top:8px;margin-top:2px}
.vx-pp-details summary{cursor:pointer;font-size:.75rem;font-weight:600}
.vx-pp-show{display:grid;gap:4px;padding:7px 0;border-bottom:1px solid var(--vx-border,#d1d5db);font-size:.75rem;overflow-wrap:anywhere}
.vx-pp-show a{color:inherit;text-decoration:underline;text-underline-offset:2px}
.vx-pp-show a:focus-visible,.vx-pp-details summary:focus-visible{outline:2px solid var(--primary-600,#4f46e5);outline-offset:2px}
.vx-pp-show .vx-pp-row{flex-wrap:wrap}
.dark .vx-pp-total{background:rgb(17 24 39);border-color:rgb(55 65 81)}
.dark .vx-pp-card{background:rgb(17 24 39);border-color:rgb(55 65 81)}
.dark .vx-pp-row{color:rgb(156 163 175)}
.dark .vx-pp-row .warn{color:#fcd34d}
@media(max-width:480px){.vx-pp-grid{grid-template-columns:1fr 1fr}.vx-pp-total b{font-size:.95rem}.vx-pp-total .is-net b{font-size:1.05rem}}
</style>
<div class="vx-pp">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        What each team member will receive if you finalize this pay run now, after loan
        repayments and ledger chargebacks. Nothing is saved — this is a preview.
    </p>

    @if (! empty($p['rows']))
        <section class="vx-pp-total" aria-label="Payout preview totals">
            <div><small>Gross ({{ count($p['rows']) }})</small><b>{{ $money($p['gross']) }}</b></div>
            <div><small>Loan repayment</small><b>{{ $p['loan'] > 0 ? '−' . $money($p['loan']) : '—' }}</b></div>
            @if(($p['ledger'] ?? 0) != 0)<div><small>Chargebacks</small><b>{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float)$p['ledger']) }}</b></div>@endif
            <div class="is-net"><small>Net pay</small><b>{{ $money($p['net']) }}</b></div>
        </section>
    @endif

    <div class="vx-pp-grid" aria-label="Payout preview by person">
        @forelse ($p['rows'] as $row)
            <article class="vx-pp-card">
                <div class="vx-pp-name" title="{{ $row['streamer'] }}">{{ $row['streamer'] }}</div>
                <div><small>Net pay</small><div class="vx-pp-net">{{ $money($row['net']) }}</div></div>
                <div class="vx-pp-row"><span>Gross</span><span>{{ $money($row['gross']) }}</span></div>
                <div class="vx-pp-row"><span>Loan</span><span class="{{ $row['loan'] > 0 ? 'warn' : '' }}">{{ $row['loan'] > 0 ? '−' . $money($row['loan']) : '—' }}</span></div>
                @if(($row['ledger'] ?? 0) != 0)<div class="vx-pp-row"><span>Chargebacks</span><span class="warn">{{ \App\Services\VcxBusinessLedgerCorrections::signedImpact((float)$row['ledger']) }}</span></div>@endif
                @php $lines = $byPerson->get($row['streamer_id'] ?? null, collect()); @endphp
                @if($lines->isNotEmpty())
                    <details class="vx-pp-details">
                        <summary>Pay breakdown · {{ $lines->count() }} {{ \Illuminate\Support\Str::plural('line', $lines->count()) }}</summary>
                        @foreach($lines as $line)
                            <div class="vx-pp-show">
                                @include('filament.resources.weekly-payout-batch-resource.pages.partials.pay-run-record-links', ['line' => $line, 'payRunLinks' => $payRunLinks])
                                <div class="vx-pp-row">
                                    <span>{{ \App\Models\Streamer::payoutTypeLabels()[$line->payout_type] ?? $line->payout_type }}</span>
                                    <strong>{{ $money($line->calculated_payout) }}</strong>
                                </div>
                                @if($line->burden_amount !== null && (float)$line->burden_amount !== 0.0)
                                    <p class="vxw-meta">Burden in share basis: {{ $money($line->burden_amount) }}</p>
                                @endif
                            </div>
                        @endforeach
                        <p class="vxw-meta mt-1">Recorded pay lines before new finalization deductions.</p>
                    </details>
                @endif
            </article>
        @empty
            <p class="vxw-empty">No payouts in this batch yet.</p>
        @endforelse
    </div>
</div>
