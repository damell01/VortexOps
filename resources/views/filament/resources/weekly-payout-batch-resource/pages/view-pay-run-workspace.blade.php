<x-filament-panels::page>
<style>
/* Pay-run header: keep the title readable when Filament has many actions. */
/* Keep the pay-run left and right columns in one document scroll flow. */
@media (min-width: 1100px) {
    .fi-page:has(.vxw[data-vx-page="pay-run"]) .vxw-split > .vxw-aside {
        position: static !important;
        top: auto !important;
    }
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 1rem 1.5rem;
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header > :first-child {
    flex: 1 1 22rem;
    min-width: min(100%, 22rem);
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-heading {
    overflow-wrap: normal;
    word-break: normal;
    hyphens: none;
    line-height: 1.2;
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions {
    flex: 1 1 auto;
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-start;
    gap: .5rem;
}
@media (max-width: 640px) {
    .fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header > :first-child {
        flex-basis: 100%;
        min-width: 0;
    }
}
.vxw[data-vx-page="pay-run"] .vxw-stats {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr));
}
.vxw[data-vx-page="pay-run"] .vxw-stat { min-width: 0; overflow-wrap: anywhere; }
/* Override the shared horizontal action strip on this page only. */
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header,
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions {
    width: 100% !important;
    max-width: 100% !important;
    min-width: 0 !important;
    flex-wrap: wrap !important;
    overflow: visible !important;
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions {
    flex: 0 0 100% !important;
    display: flex !important;
    justify-content: flex-start !important;
    gap: .5rem !important;
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions > * {
    flex: 0 0 auto;
    max-width: 100%;
}
/* Filament v5 nests actions in fi-ac / fi-header-actions-ctn. Wrap both levels. */
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions-ctn,
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header > .fi-ac,
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions-ctn > .fi-ac,
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions > .fi-ac {
    display: flex !important;
    flex-wrap: wrap !important;
    flex: 0 1 100% !important;
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    justify-content: flex-start !important;
    overflow: visible !important;
    white-space: normal !important;
    gap: .5rem !important;
}
.fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header .fi-btn {
    flex: 0 0 auto !important;
    max-width: 100% !important;
}

.vxw[data-vx-page="pay-run"] .vxw-card-head { padding:12px 16px; }
.vxw[data-vx-page="pay-run"] .vxw-card-body { padding:12px 16px; gap:12px; }
.vxw[data-vx-page="pay-run"] .vxw-stats { gap:8px; grid-template-columns:repeat(auto-fit,minmax(min(100%,140px),1fr)); padding:10px; }
.vxw[data-vx-page="pay-run"] .vxw-stat { padding:10px 12px; border:1px solid var(--vx-border,#d1d5db); border-radius:9px; }
.vxw[data-vx-page="pay-run"] .vxw-stat-value { font-size:1.15rem; font-variant-numeric:tabular-nums; }
.vxw[data-vx-page="pay-run"] .vx-payroll-person-card > summary { padding:9px 12px; min-height:48px; }
.vxw[data-vx-page="pay-run"] .vx-payroll-person-card[open] > summary { background:rgb(124 58 237 / .09); border-radius:8px; }
.vxw[data-vx-page="pay-run"] .vx-payroll-person-card { margin:4px 8px; }
.vxw[data-vx-page="pay-run"] .vxw-aside { min-width:0; align-self:start; }
@media(min-width:1200px) {
 .vxw[data-vx-page="pay-run"] .vxw-split { display:grid; grid-template-columns:minmax(0,2.5fr) minmax(300px,1fr); gap:14px; align-items:start; }
 .fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions,
 .fi-page:has(.vxw[data-vx-page="pay-run"]) .fi-header-actions-ctn { flex:0 1 auto !important; width:auto !important; justify-content:flex-end !important; }
}

.vxw[data-vx-page="pay-run"] .vx-person-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(125px,1fr)); gap:8px; margin-bottom:12px; }
.vxw[data-vx-page="pay-run"] .vx-person-kpi { border:1px solid var(--vx-border,#d1d5db); border-radius:8px; padding:9px 11px; min-width:0; }
.vxw[data-vx-page="pay-run"] .vx-person-kpi strong { display:block; font-size:16px; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
.vxw[data-vx-page="pay-run"] .vx-pay-table { width:100%; border-collapse:collapse; font-size:12px; }
.vxw[data-vx-page="pay-run"] .vx-pay-table th,.vxw[data-vx-page="pay-run"] .vx-pay-table td { padding:7px 9px; border-bottom:1px solid var(--vx-border,#d1d5db); text-align:left; }
.vxw[data-vx-page="pay-run"] .vx-pay-table th { background:rgb(124 58 237 / .07); font-weight:600; }
.vxw[data-vx-page="pay-run"] .vx-pay-table .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.vxw[data-vx-page="pay-run"] .vx-person-avatar { display:inline-grid; place-items:center; width:30px; height:30px; border-radius:50%; background:rgb(124 58 237 / .13); font-weight:700; font-size:12px; flex:none; }

.vxw[data-vx-page="pay-run"] .vx-channel-tag { display:inline-block; padding:2px 8px; border-radius:999px; background:rgb(124 58 237 / .10); font-weight:600; white-space:nowrap; }
.vxw[data-vx-page="pay-run"] .vxw-aside .vxw-card { border-radius:12px; }
.vxw[data-vx-page="pay-run"] .vxw-aside .vxw-card-head { padding:12px; }
.vxw[data-vx-page="pay-run"] .vxw-aside .vxw-h2 { font-size:14px; }
.vxw[data-vx-page="pay-run"] .vxw-aside .vxw-dl > div { padding:5px 0; font-size:12px; }
.vxw[data-vx-page="pay-run"] .vxw-stages { padding:8px 0; margin:0; }
.vxw[data-vx-page="pay-run"] .vxw-stage-dot { width:26px; height:26px; }
.vxw[data-vx-page="pay-run"] .vxw-stage-label { font-size:12px; }
.vxw[data-vx-page="pay-run"] .vxw-stage.is-done .vxw-stage-dot { background:#15803d; color:white; border-color:#15803d; }
.vxw[data-vx-page="pay-run"] .vxw-hero { gap:8px; }
.vxw[data-vx-page="pay-run"] .vxw-hero .vxw-h1 { font-size:1.35rem; }

.vxw[data-vx-page="pay-run"] .vxw-stat:first-child { background:rgb(124 58 237 / .09); }
.vxw[data-vx-page="pay-run"] .vxw-stat:has([data-vx-net-pay]) { background:rgb(22 163 74 / .09); }
.vxw[data-vx-page="pay-run"] .vxw-stat-label { font-size:12px; }
</style>

@php
    $run = $this->record;
    $run->loadMissing(['payouts.streamer','payouts.show.streamerLogEntry','payouts.show.channel','payouts.channel','createdBy','finalizedBy']);
    $payouts = $run->payouts;
    $marketplaceRows = $payouts->whereNotNull('marketplace_order_id');
    $marketplaceCount = $marketplaceRows->pluck('marketplace_order_id')->unique()->count();
    $marketplaceOrders = \Illuminate\Support\Facades\DB::table('marketplace_orders')->whereIn('id',$marketplaceRows->pluck('marketplace_order_id')->unique())->get(['id','item_name','ordered_at','whatnot_order_id'])->keyBy('id');

    $loanPreview = $run->status === 'draft' ? app(\App\Services\PayoutService::class)->previewFinalization($run) : null;
    $loanTotal = $loanPreview !== null ? $loanPreview['loan'] : (float)$payouts->sum('loan_repayment_deducted');
    $netTotal = $loanPreview !== null ? $loanPreview['net'] : (float)$payouts->sum('calculated_payout');
    // Ledger chargebacks (Estill): what the draft will withhold, or what was withheld.
    $ledgerRowsByPerson = app(\App\Services\PayRunLedgerChargeService::class)->rows($run)->groupBy('streamer_id');
    $ledgerPlan = $loanPreview['ledger_plan'] ?? [];
    $ledgerTotal = $loanPreview !== null ? (float) ($loanPreview['ledger'] ?? 0) : (float) $payouts->sum('ledger_charges_deducted');
    // Show-level approved tip attribution is read-only here; never modify a saved pay run.
    $tipShowIds = $payouts->pluck('show_id')->filter()->unique()->values()->all();
    $approvedTipsByShow = empty($tipShowIds) ? collect() : \Illuminate\Support\Facades\DB::table('ledger_attributions as a')
        ->join('whatnot_ledger_entries as le', 'le.id', '=', 'a.whatnot_ledger_entry_id')
        ->whereIn('a.show_id', $tipShowIds)
        ->where('a.status', 'approved')
        ->where(fn ($q) => $q->where('a.category', 'tips')->orWhereRaw('LOWER(TRIM(le.transaction_type)) IN (?, ?)', ['tip', 'tips']))
        ->selectRaw('a.show_id, SUM(le.amount) as tip_total')
        ->groupBy('a.show_id')->pluck('tip_total', 'show_id');

    $periodShows = $this->periodShows();
    $problems = $run->status === 'draft' ? app(\App\Services\PayRunReadinessService::class)->problems($run) : [];
    $allPeople = $payouts->groupBy('streamer_id');
    $byPerson = $allPeople;
    $peopleSearch = trim($this->peopleSearch);
    if ($peopleSearch !== '') {
        $byPerson = $byPerson->filter(fn($rows) => str_contains(strtolower((string)($rows->first()?->streamer?->name ?? '')), strtolower($peopleSearch)));
    }
    // One section per role (streamers, assistants, fulfillment, other), and
    // largest payouts first inside each: the order a reviewer checks them in.
    $roleOf = fn ($rows) => \App\Support\PayrollRoles::of($rows->first()?->streamer);
    $byPerson = $byPerson->sortBy([
        fn ($a, $b) => \App\Support\PayrollRoles::rank($roleOf($a)) <=> \App\Support\PayrollRoles::rank($roleOf($b)),
        fn ($a, $b) => (float) $b->sum('calculated_payout') <=> (float) $a->sum('calculated_payout'),
    ]);
    $roleTotals = $payouts->groupBy(fn ($p) => \App\Support\PayrollRoles::of($p->streamer))
        ->map(fn ($rows) => ['total' => (float) $rows->sum('calculated_payout'), 'people' => $rows->pluck('streamer_id')->filter()->unique()->count()]);
    $peopleTotal = $byPerson->count();
    $peopleLastPage = max(1, (int) ceil($peopleTotal / $this::PEOPLE_PER_PAGE));
    $peoplePage = min(max(1, $this->peoplePage), $peopleLastPage);
    $visiblePeople = $byPerson->slice(($peoplePage - 1) * $this::PEOPLE_PER_PAGE, $this::PEOPLE_PER_PAGE);
    $statusLabel = \App\Models\WeeklyPayoutBatch::statusLabels()[$run->status] ?? ucfirst($run->status);
    $statusSteps = ['draft'=>'Review','finalized'=>'Finalized','submitted_to_adp'=>'Sent to ADP','paid'=>'Paid'];
    $statusKeys = array_keys($statusSteps);
    $statusIndex = array_search($run->status,$statusKeys,true);
    $statusIndex = $statusIndex === false ? 0 : $statusIndex;
    $showCount = $payouts->pluck('show_id')->filter()->unique()->count();
    $blockedUrl = \App\Filament\Pages\PayrollOverview::getUrl(['workflow'=>'blocked']);
    $nextAction = match ($run->status) {
        'draft' => $problems !== []
            ? ['title'=>'Resolve '.count($problems).' '.\Illuminate\Support\Str::plural('blocker', count($problems)),'detail'=>'Clear these before the run can be finalized.','tone'=>'warn']
            : ($payouts->isEmpty() ? ['title'=>'No pay lines yet','detail'=>'Review the shows below. Reports and approvals are still required before pay can be included.','tone'=>'info'] : ['title'=>'Ready to finalize','detail'=>'All readiness checks are clear. Finalizing locks every payout amount.','tone'=>'ok']),
        'finalized' => ['title'=>'Send to ADP','detail'=>'Amounts are locked. Export the CSV, submit it in ADP, then mark it submitted.','tone'=>'info'],
        'submitted_to_adp' => ['title'=>'Confirm payment','detail'=>'Mark the run paid once ADP confirms the payments went out.','tone'=>'info'],
        'paid' => ['title'=>'Pay run complete','detail'=>'This run is paid and team balances have been updated.','tone'=>'ok'],
        default => ['title'=>$statusLabel,'detail'=>'Review this pay run.','tone'=>'info'],
    };
    $runTone = ['paid'=>'ok','finalized'=>'info','submitted_to_adp'=>'info','draft'=>count($problems) ? 'warn' : 'accent'][$run->status] ?? '';
    $money = fn ($v) => '$' . number_format((float) $v, 2);
    $reconciliationFlags = app(\App\Services\PayRunReconciliationDiagnostics::class)->for($run);
@endphp

@php
    $assistantReport = $this->assistantAndTipSummary();
    $assistantRows = collect($assistantReport['assistants']);
    // Assistants clocked hours in this period but have no pay line yet: they
    // are listed in the assistants section so nobody is missed.
    $paidUserIds = $payouts->map(fn ($p) => $p->streamer?->user_id)->filter()->unique();
    $assistantHoursByUser = $assistantRows->keyBy('user_id');
    $unpaidAssistants = $assistantRows->filter(fn ($a) => $a['hours'] > 0 && ! $paidUserIds->contains($a['user_id']))->values();
    $tipChannels = $assistantReport['tip_channels'];
@endphp

<div class="vxw" data-vx-page="pay-run">




    <section class="vxw-card">
        <div class="vxw-card-body grid gap-5">
            <div class="vxw-hero">
                <div>
                    <div class="vxw-eyebrow">Pay run</div>
                    <h2 class="vxw-h1">{{ $run->week_start?->format('M j') }} – {{ $run->week_end?->format('M j, Y') }}</h2>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <span class="vxw-pill vxw-pill--dot vxw-pill--{{ $runTone }}">{{ $statusLabel }}</span>
                        <span class="vxw-meta">{{ $allPeople->count() }} {{ \Illuminate\Support\Str::plural('person', $allPeople->count()) }} · {{ $showCount }} {{ \Illuminate\Support\Str::plural('show', $showCount) }} · {{ $payouts->count() }} payout {{ \Illuminate\Support\Str::plural('line', $payouts->count()) }}</span>
                    </div>
                </div>
                <div class="vxw-hero-actions" style="width:auto">
                    <a href="{{ \App\Filament\Pages\PayrollOverview::getUrl() }}" class="vxw-btn vxw-btn--ghost vxw-btn--sm"><x-filament::icon icon="heroicon-m-arrow-left" /> Payroll</a>
                    <a href="{{ \App\Filament\Resources\WeeklyPayoutBatchResource::getUrl('index') }}" class="vxw-btn vxw-btn--ghost vxw-btn--sm">History</a>
                </div>
            </div>

            <ol class="vxw-stages" aria-label="Pay run progress">
                @foreach($statusSteps as $key => $label)
                    @php
                        $i = array_search($key, $statusKeys, true);
                    @endphp
                    <li @class(['vxw-stage', 'is-done' => $i < $statusIndex || $run->status === 'paid', 'is-current' => $i === $statusIndex && $run->status !== 'paid']) <?php if ($i === $statusIndex): ?> aria-current="step" <?php endif; ?>>
                        <span class="vxw-stage-dot"><?php if ($i < $statusIndex || $run->status === 'paid'): ?><x-filament::icon icon="heroicon-m-check" /><?php else: ?>
                            {{ $i + 1 }}
                        <?php endif; ?></span>
                        <span class="vxw-stage-label">{{ $label }}</span>
                    </li>
                @endforeach
            </ol>

            {{-- The single next step, with the button that does it. --}}
            <div class="vxw-alert vxw-alert--{{ $nextAction['tone'] }}" style="align-items:center;flex-wrap:wrap">
                <x-filament::icon :icon="$nextAction['tone'] === 'warn' ? 'heroicon-o-exclamation-triangle' : ($nextAction['tone'] === 'ok' ? 'heroicon-o-check-circle' : 'heroicon-o-arrow-right-circle')" />
                <div class="flex-1" style="min-width:200px">
                    <div class="font-semibold">{{ $nextAction['title'] }}</div>
                    <div class="vxw-meta">{{ $nextAction['detail'] }}</div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <?php if ($run->status === 'draft' && count($problems)): ?>
                        <button type="button" wire:click="mountAction('resolve_blockers')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--sm"><x-filament::icon icon="heroicon-m-wrench-screwdriver" /> Fix blocked shows</button>
                    <?php elseif ($run->status === 'draft' && $payouts->isNotEmpty()): ?>
                        <button type="button" wire:click="mountAction('finalize')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--success vxw-btn--sm"><x-filament::icon icon="heroicon-m-lock-closed" /> Finalize</button>
                    <?php elseif ($run->status === 'finalized'): ?>
                        @if($run->canUndoFinalization(auth()->user()))
                            <button type="button" wire:click="mountAction('undo_finalization')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--sm">Undo finalization</button>
                        @endif
                        <button type="button" wire:click="mountAction('export_adp')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--sm"><x-filament::icon icon="heroicon-m-arrow-down-tray" /> Export ADP CSV</button>
                        <button type="button" wire:click="mountAction('mark_submitted')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--primary vxw-btn--sm">Mark submitted</button>
                    <?php elseif ($run->status === 'submitted_to_adp'): ?>
                        <button type="button" wire:click="mountAction('mark_paid')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--success vxw-btn--sm">Mark paid</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="vxw-stats">
            <div class="vxw-stat"><div class="vxw-stat-label">Total payroll</div><div class="vxw-stat-value">{{ $money($run->total_payout) }}</div></div>
            <div class="vxw-stat"><div class="vxw-stat-label">Marketplace sales</div><div class="vxw-stat-value">{{ $marketplaceCount }}</div><div class="vxw-meta">Unique orders on this run</div>@if(\App\Filament\Pages\MarketplaceReconciliation::canAccess())<a class="vxw-meta" style="text-decoration:underline" href="{{ \App\Filament\Pages\MarketplaceReconciliation::getUrl(panel:'admin') }}">Review Marketplace Sales →</a>@endif</div>
            <div class="vxw-stat"><div class="vxw-stat-label">{{ $run->status === 'draft' ? 'Expected loan deductions' : 'Loan deductions' }}</div><div class="vxw-stat-value">{{ $money($loanTotal) }}</div></div>
            @if($ledgerTotal > 0 || $ledgerRowsByPerson->isNotEmpty())
                <button type="button" class="vxw-stat" style="text-align:left;cursor:pointer" wire:click="mountAction('runChargebacks')" title="See every chargeback by streamer"><div class="vxw-stat-label">{{ $run->status === 'draft' ? 'Expected chargebacks' : 'Chargebacks withheld' }}</div><div class="vxw-stat-value">{{ $money($ledgerTotal) }}</div><div class="vxw-meta" style="font-size:.6875rem;text-decoration:underline;text-underline-offset:2px">View by streamer →</div></button>
            @endif
            <div class="vxw-stat"><div class="vxw-stat-label" data-vx-net-pay>{{ $run->status === 'draft' ? 'Expected net pay' : 'Net pay' }}</div><div class="vxw-stat-value">{{ $money($netTotal) }}</div></div>
            @foreach(\App\Support\PayrollRoles::ORDER as $role)
                <?php if (($roleTotals[$role]['people'] ?? 0) > 0 || $role === 'streamer'): ?>
                    <div class="vxw-stat"><div class="vxw-stat-label">{{ \App\Support\PayrollRoles::plural($role) }}</div><div class="vxw-stat-value">{{ $money($roleTotals[$role]['total'] ?? 0) }}</div></div>
                <?php endif; ?>
            @endforeach
            <div class="vxw-stat"><div class="vxw-stat-label">Blockers</div><div class="vxw-stat-value {{ count($problems) ? 'vxw-tone-warn' : 'vxw-tone-ok' }}">{{ count($problems) }}</div></div>
        </div>
        <div class="px-3">            <?php if (count($reconciliationFlags) > 0): ?>
                <details class="rounded-xl border border-amber-200 bg-amber-50 p-4 dark:border-amber-900 dark:bg-amber-950/20">
                    <summary class="cursor-pointer text-sm font-semibold text-amber-900 dark:text-amber-200">
                        {{ count($reconciliationFlags) }} financial reconciliation {{ \Illuminate\Support\Str::plural('notice', count($reconciliationFlags)) }} — informational
                    </summary>
                    <p class="mt-2 text-xs text-amber-800 dark:text-amber-300">These notices do not change pay amounts, payroll readiness, or finalization. Existing pay lines remain authoritative.</p>
                    <ul class="mt-3 space-y-3">
                        @foreach($reconciliationFlags as $flag)
                            <li class="text-sm">
                                <a class="font-semibold underline text-amber-900 dark:text-amber-200" href="{{ \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $flag['show_id']]) }}">{{ $flag['label'] }}</a>
                                <span class="font-semibold"> — {{ $flag['title'] }}</span>
                                <p class="mt-1 text-xs text-amber-800 dark:text-amber-300">{{ $flag['detail'] }}</p>
                            </li>
                        @endforeach
                    </ul>
                </details>
            <?php endif; ?>

        </div>
        @if($run->status === 'draft')
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 px-5 py-3 dark:border-gray-700">
                <p class="vxw-meta">Review gross pay, loan deductions and expected take-home pay. Expand a person below to change or hold a deduction for this run.</p>
                <button type="button" class="vxw-btn vxw-btn--sm" style="white-space:normal;max-width:100%;height:auto;text-align:center" wire:click="mountAction('preview')" wire:loading.attr="disabled" wire:target="mountAction">
                    <x-filament::icon icon="heroicon-m-eye" /> Review loan deductions &amp; net pay
                </button>
            </div>
        @endif
    </section>

    <?php if ($periodShows !== null): ?>
        <section class="vxw-card" aria-label="Shows in this period" x-data="{ showsExpanded: false }">
            <div class="vxw-card-head">
                <div><h3 class="vxw-h2">Shows in this period · {{ $periodShows->total() }}</h3>
                <p class="vxw-sub">Shows assigned to people in this business, including shows awaiting reports or approval. Pending shows do not add to pay.</p></div>
                <button type="button" class="vxw-btn vxw-btn--sm shrink-0" @click="showsExpanded = !showsExpanded" :aria-expanded="showsExpanded.toString()" aria-controls="payrun-period-shows">
                    <span x-text="showsExpanded ? 'Hide shows' : 'View shows'">View shows</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4 transition-transform" x-bind:class="showsExpanded ? 'rotate-180' : ''" />
                </button>
            </div>
            <div id="payrun-period-shows" x-show="showsExpanded" x-cloak class="vxw-card-body grid gap-4">
                @forelse($periodShows as $show)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <a class="font-semibold" href="{{ \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $show]) }}">{{ $show->title }}</a>
                            <div class="vxw-meta">{{ $show->show_date?->format('M j, Y') }} · {{ $show->channel?->name }} · {{ $show->streamers->pluck('name')->join(', ') }}</div>
                        </div>
                        <span class="vxw-pill">{{ $this->periodShowStatus($show) }}</span>
                    </div>
                @empty
                    <p class="vxw-meta">No shows are assigned to this business during these dates.</p>
                @endforelse
                <?php if ($periodShows->hasPages()): ?>
                    <div class="flex items-center justify-between gap-3">
                        <button type="button" wire:click="previousShowsPage" wire:loading.attr="disabled" wire:target="previousShowsPage,nextShowsPage" @disabled($periodShows->onFirstPage()) class="vxw-btn vxw-btn--sm">Previous shows</button>
                        <span class="vxw-meta">Page {{ $periodShows->currentPage() }} of {{ $periodShows->lastPage() }}</span>
                        <button type="button" wire:click="nextShowsPage" wire:loading.attr="disabled" wire:target="previousShowsPage,nextShowsPage" @disabled(! $periodShows->hasMorePages()) class="vxw-btn vxw-btn--sm">Next shows</button>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <div class="vxw-split" x-data="{ allExpanded: false }">
        <section class="vxw-card">
            <div class="vxw-card-head">
                <div>
                    <h3 class="vxw-h2">People in this run</h3>
                    <p class="vxw-sub">Grouped by role, largest payouts first. Open a person to see the lines behind their total.</p>
                </div>
                <?php if ($run->status === 'draft' && $payouts->isNotEmpty()): ?>
                    <button type="button" wire:click="mountAction('other_payment')" wire:loading.attr="disabled" wire:target="mountAction" class="vxw-btn vxw-btn--primary vxw-btn--sm"><x-filament::icon icon="heroicon-m-plus-circle" /> Add Payment</button>
                <?php endif; ?>
                <button type="button" class="vxw-btn vxw-btn--sm" @click="allExpanded = !allExpanded; $root.querySelectorAll('details.vx-payroll-person-card').forEach(el => el.open = allExpanded)" x-text="allExpanded ? 'Collapse all' : 'Expand all'">Expand all</button>
                <div class="vxw-search w-full sm:w-56">
                    <x-filament::icon icon="heroicon-m-magnifying-glass" />
                    <input type="search" wire:model.live.debounce.300ms="peopleSearch" placeholder="Search people" class="vxw-input" aria-label="Search people in this pay run">
                </div>
            </div>

            <div class="vxw-rows vx-payroll-people-cards" wire:loading.class="opacity-60" wire:target="peopleSearch,previousPeoplePage,nextPeoplePage" style="transition:opacity 150ms">
                @php
                    $lastRole = null;
                @endphp
                @forelse($visiblePeople as $streamerId => $rows)
                    @php
                        $person = $rows->first()->streamer;
                        $role = \App\Support\PayrollRoles::of($person);
                        $assistantHours = $role === 'assistant' ? $assistantHoursByUser->get($person?->user_id) : null;
                        $personTotal = (float) $rows->sum('calculated_payout');
                        $previewRow = collect($loanPreview['rows'] ?? [])->firstWhere('streamer_id', $streamerId);
                        $personLoan = $loanPreview !== null ? (float)(collect($loanPreview['rows'])->firstWhere('streamer_id',$streamerId)['loan'] ?? 0) : (float)$rows->sum('loan_repayment_deducted');
                        $personCharges = $ledgerRowsByPerson->get($streamerId, collect());
                        $personLedger = $loanPreview !== null ? (float) ($previewRow['ledger'] ?? $ledgerPlan[$streamerId]['total'] ?? 0) : (float) $rows->sum('ledger_charges_deducted');
                        $personCarried = $loanPreview !== null ? ($ledgerPlan[$streamerId]['carried'] ?? []) : $personCharges->where('status', 'carried')->pluck('id')->all();
                        $personGross = $loanPreview !== null ? (float) ($previewRow['gross'] ?? $personTotal) : $personTotal + $personLoan + $personLedger;
                        $personNet = $loanPreview !== null ? (float) ($previewRow['net'] ?? max(0,round($personTotal-$personLoan-$personLedger,2))) : $personTotal;
                        $personDeducts = $personLoan > 0 || $personLedger > 0;
                        $personTips = (float)$rows->sum('tips_included');
                        // Shift-share and its wage line describe the same physical show.
                        // Count each recorded shipment split once per person and show.
                        $showGroups = $rows->whereNotNull('show_id')->groupBy('show_id');
                        $standalone = $rows->whereNull('show_id');
                        $hours = (float) $showGroups->sum(fn ($group) => $group->max('hours_worked')) + (float) $standalone->sum('hours_worked');
                        $labels = (int) $showGroups->sum(fn ($group) => $group->max('label_count')) + (int) $standalone->sum('label_count');
                        $pwe = (int) $showGroups->sum(fn ($group) => $group->max('pwe_count')) + (int) $standalone->sum('pwe_count');
                        $personShows = $rows->pluck('show_id')->filter()->unique()->count();
                        $personMarketplace = $rows->whereNotNull('marketplace_order_id')->pluck('marketplace_order_id')->unique()->count();
                    @endphp
                    <?php if ($role !== $lastRole): ?>
                        @php
                            $lastRole = $role;
                        @endphp
                        <div class="vx-payroll-role-head" wire:key="pay-role-{{ $role }}" data-payroll-role="{{ $role }}">
                            <span>{{ \App\Support\PayrollRoles::plural($role) }}</span>
                            <span class="vxw-meta">{{ $roleTotals[$role]['people'] ?? 0 }} {{ \Illuminate\Support\Str::plural('person', $roleTotals[$role]['people'] ?? 0) }} · {{ $money($roleTotals[$role]['total'] ?? 0) }}</span>
                        </div>
                    <?php endif; ?>
                    <details class="vxw-disclose vx-payroll-person-card" wire:key="pay-person-{{ $streamerId ?: 'none' }}" x-data="{ open: false }" x-bind:open="open" x-on:toggle="open = $el.open">
                        <summary class="vxw-row" style="border-top:0">
                            <div class="vxw-row-main">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="vx-person-avatar" aria-hidden="true">{{ collect(explode(' ', trim($person?->name ?? '?')))->filter()->take(2)->map(fn($part) => mb_strtoupper(mb_substr($part,0,1)))->implode('') }}</span>
                                    <span class="vxw-row-title" style="white-space:normal">{{ $person?->name ?? 'Unassigned team member' }}</span>
                                    <span class="vxw-pill {{ $role === 'streamer' ? 'vxw-pill--accent' : 'vxw-pill--info' }}" style="height:20px;font-size:11px">{{ \App\Support\PayrollRoles::labels()[$role] }}</span>
                                </div>
                                <div class="vxw-row-line">
                                    <span>{{ $personShows }} {{ \Illuminate\Support\Str::plural('show', $personShows) }}</span>
                                    @if($personMarketplace > 0)<span class="vxw-pill vxw-pill--accent" title="Unique Marketplace orders included in this pay run"><x-filament::icon icon="heroicon-o-shopping-bag" class="h-3 w-3"/> {{ $personMarketplace }} Marketplace {{ \Illuminate\Support\Str::plural('sale',$personMarketplace) }}</span>@endif
                                    @if($hours > 0)<span>{{ number_format($hours, 2) }} hrs</span>@endif
                                    @if($personTips != 0)<span>Tips: {{ $money($personTips) }}</span>@endif
                                    @if($personLoan > 0)<span class="vxw-pill vxw-pill--warn" title="{{ $loanPreview !== null ? 'Expected deduction at finalization' : 'Actual loan deduction' }}">Loan −{{ $money($personLoan) }}</span>@endif
                                    @if($personLedger > 0)<span class="vxw-pill vxw-pill--bad" title="{{ $loanPreview !== null ? 'Ledger chargebacks to withhold at finalization' : 'Ledger chargebacks withheld' }}">Chargebacks −{{ $money($personLedger) }}</span>@endif
                                    @if($personCarried !== [])<span class="vxw-pill" title="Chargebacks that do not fit this week's pay; they come up again on the next run">{{ count($personCarried) }} chargeback{{ count($personCarried) === 1 ? '' : 's' }} → next run</span>@endif
                                    <?php if ($labels || $pwe): ?><span>{{ $labels }} labels · {{ $pwe }} PWE</span><?php endif; ?>
                                    <?php if ($assistantHours): ?><span>{{ number_format($assistantHours['hours'], 2) }} h clocked <?php if ($assistantHours['pending_review']): ?><span class="text-amber-600">· {{ $assistantHours['pending_review'] }} to review</span><?php endif; ?></span><?php endif; ?>
                                </div>
                            </div>
                            <div class="vxw-row-side">
                                <div class="vxw-fig"><div class="vxw-fig-label">{{ $personDeducts ? ($loanPreview !== null ? 'Expected net' : 'Net payout') : 'Payout' }}</div><div class="vxw-fig-value" style="font-size:15px">{{ $money($personNet) }}</div></div>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="vxw-chevron" />
                            </div>
                        </summary>
                        <div class="vxw-disclose-body vx-payroll-line-cards">
                            <div class="vx-person-kpis col-span-full">
                                @foreach(['Gross compensation'=>$personGross,'Tips included'=>$personTips,'Loan deduction'=>$personLoan,'Chargebacks'=>$personLedger,'Net payout'=>$personNet] as $label=>$value)
                                    <div class="vx-person-kpi"><div class="vxw-fig-label">{{ $label }}</div><strong>{{ $money($value) }}</strong></div>
                                @endforeach
                                <div class="vx-person-kpi"><div class="vxw-fig-label">Paid hours</div><strong>{{ number_format($hours,2) }}</strong></div>
                            </div>
                            <div class="col-span-full overflow-x-auto">
                                <h4 class="font-semibold mb-2">Payout breakdown · {{ $rows->count() }} lines</h4>
                                <table class="vx-pay-table">
                                    <thead><tr>@foreach(['Date','Show / order','Channel','Pay category','Revenue basis','Product cost','Hours','Tips','Payout'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
                                    <tbody>
                                    @foreach($rows as $line)
                                        <tr>
                                            <td>{{ $line->show?->show_date?->format('M j') ?? ($line->marketplace_order_id ? substr((string)$marketplaceOrders->get($line->marketplace_order_id)?->ordered_at,0,10) : '—') }}</td>
                                            <td>{{ $line->show?->title ?? ($line->marketplace_order_id ? 'Marketplace #'.$line->marketplace_order_id : 'General payroll') }}</td>
                                            <td><span class="vx-channel-tag">{{ $line->channel?->name ?? $line->show?->channel?->name ?? '—' }}</span></td>
                                            <td>{{ \App\Models\Streamer::payoutTypeLabels()[$line->payout_type] ?? $line->payout_type }}</td>
                                            <td class="num">{{ $line->net_revenue_basis === null ? '—' : $money($line->net_revenue_basis) }}</td>
                                            <td class="num">{{ $line->product_cost === null ? '—' : $money($line->product_cost) }}</td>
                                            <td class="num">{{ number_format((float)$line->hours_worked,2) }}</td>
                                            <td class="num">{{ $money($line->tips_included) }}</td>
                                            <td class="num"><strong>{{ $money($line->calculated_payout) }}</strong></td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if($personDeducts)
                                <div class="flex flex-wrap gap-x-6 gap-y-2 rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-gray-700">
                                    <span>Gross <strong>{{ $money($personGross) }}</strong></span>
                                    @if($personLoan > 0)<span>{{ $loanPreview !== null ? 'Expected loan' : 'Loan withheld' }} <strong>−{{ $money($personLoan) }}</strong></span>@endif
                                    @if($personLedger > 0)<span>{{ $loanPreview !== null ? 'Chargebacks' : 'Chargebacks withheld' }} <strong>−{{ $money($personLedger) }}</strong></span>@endif
                                    <span>Net <strong>{{ $money($personNet) }}</strong></span>
                                </div>
                            @endif
                            @if($personCharges->isNotEmpty())
                                @include('filament.resources.weekly-payout-batch-resource.pages.partials.ledger-charges', [
                                    'charges' => $personCharges,
                                    'plan' => $ledgerPlan[$streamerId] ?? null,
                                    'draft' => $run->status === 'draft',
                                    'canManage' => $this->canManageLedgerCharges(),
                                    'money' => $money,
                                    'personName' => $person?->name ?? 'Unassigned',
                                ])
                            @endif
                            <?php if ($run->status === 'draft'): ?>
                                <div class="flex flex-wrap justify-end gap-2 pb-2">
                                    @if($streamerId && $this->canManageLoanDeductions())
                                        <button type="button" wire:click="mountAction('loanDeductions', { streamer_id: {{ (int) $streamerId }} })" class="vxw-btn vxw-btn--sm"><x-filament::icon icon="heroicon-m-banknotes" /> Edit / Hold Loan Deduction</button>
                                    @endif
                                    <button type="button" wire:click="mountAction('other_payment', { payout_id: {{ (int) $rows->first()->id }} })" class="vxw-btn vxw-btn--sm"><x-filament::icon icon="heroicon-m-plus-circle" /> Add Payment for {{ $person?->name ?? 'this person' }}</button>
                                </div>
                            <?php endif; ?>
                            <details class="col-span-full rounded-lg border border-gray-200 p-2 dark:border-gray-700">
                            <summary class="cursor-pointer font-semibold text-sm">Detailed payout lines &amp; controls</summary>
                            @foreach($rows as $payout)
                                <details class="vxw-disclose vx-compact-pay-line" wire:key="pay-line-{{ $payout->id }}">
                                    <summary class="vxw-row">
                                        <div class="vxw-row-main">
                                            <div class="vxw-row-title" style="white-space:normal;overflow-wrap:anywhere">{{ $payout->marketplace_order_id ? 'Marketplace · '.($marketplaceOrders->get($payout->marketplace_order_id)?->item_name ?? ('Order #'.$payout->marketplace_order_id)) : ($payout->show?->title ?? 'General payroll line') }}</div>
                                            <div class="vxw-meta">{{ $payout->marketplace_order_id ? substr((string)$marketplaceOrders->get($payout->marketplace_order_id)?->ordered_at,0,10) : $payout->show?->show_date?->format('M j') }} · {{ \App\Models\Streamer::payoutTypeLabels()[$payout->payout_type] ?? $payout->payout_type }}
                                                @if((float)$payout->tips_included !== 0.0) · Tips {{ $money($payout->tips_included) }} @endif
                                            </div>
                                        </div>
                                        <div class="vxw-row-side"><strong>{{ $money($payout->calculated_payout) }}</strong><x-filament::icon icon="heroicon-m-chevron-down" class="vxw-chevron" /></div>
                                    </summary>
                                    <article class="vx-payroll-line-card">
                                    <div>
                                        <div class="truncate font-semibold text-[var(--vxw-text)]">{{ $payout->marketplace_order_id ? 'Marketplace · '.($marketplaceOrders->get($payout->marketplace_order_id)?->item_name ?? ('Order #'.$payout->marketplace_order_id)) : ($payout->show?->title ?? 'General payroll line') }}</div>
                                    <?php if ($payout->show): ?>
                                        @php
                                            $recordedTip = max((float) ($payout->show->tips ?? 0), (float) ($approvedTipsByShow[$payout->show_id] ?? 0));
                                        @endphp
                                        <?php if ($recordedTip > 0): ?>
                                            <span class="vxw-pill" style="background:#dcfce7;color:#166534;border-color:#86efac" title="Recorded show tips; whether they are included in payout depends on the pay formula">
                                                Tips recorded: {{ $money($recordedTip) }}
                                            </span>
                                            <span class="vxw-meta">Tips on this pay line: {{ $money($payout->tips_included) }}</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                        <div class="vxw-meta">{{ $payout->payout_type === \App\Services\OtherPayService::TYPE ? 'Other Pay' : (\App\Models\Streamer::payoutTypeLabels()[$payout->payout_type] ?? ucfirst(str_replace('_',' ',$payout->payout_type ?? ''))) }}<?php if ($payout->show?->show_date): ?> · {{ $payout->show->show_date->format('M j') }}<?php endif; ?></div>
                                        <?php if (str_contains((string) $payout->calculation_notes, '[OTHER_PAYMENT:')): ?>
                                            <div class="vxw-meta" style="margin-top:4px">
                                                @foreach(preg_split('/\\r?\\n/', (string) $payout->calculation_notes) as $note)
                                                    <?php if (str_starts_with(trim($note), '[OTHER_PAYMENT:')): ?>
                                                        <div>{{ trim(str_replace(['[OTHER_PAYMENT:PERSON]', '[OTHER_PAYMENT:SHOW]'], ['General payment:', 'Show payment:'], $note)) }}</div>
                                                    <?php endif; ?>
                                                @endforeach
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($payout->show): ?>
                                        <div class="col-span-full text-xs text-gray-500 dark:text-gray-400">
                                            Hours source: {{ $payout->show->streamerLogEntry?->hours_streamed !== null ? 'Streamer report' : 'Time clock / missing' }} ·
                                            Counts source: {{ $payout->show->streamerLogEntry ? 'Streamer report / fulfillment fallback' : 'Show / fulfillment fallback' }}.
                                            Show duration is not automatically paid hours.
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($payout->calculation_notes): ?>
                                        <details class="col-span-full rounded-lg border border-gray-200 p-2 text-xs dark:border-gray-700">
                                            <summary class="cursor-pointer font-semibold">How this payout was calculated</summary>
                                            <div class="mt-2 whitespace-pre-wrap break-words text-gray-600 dark:text-gray-300">{{ $payout->calculation_notes }}</div>
                                        </details>
                                    <?php endif; ?>
                                    <?php if ($run->status === 'draft'): ?>
                                        <div class="col-span-full flex justify-end">
                                            <button type="button" class="vxw-btn vxw-btn--sm" wire:click="mountAction('override_payout', { payout_id: {{ (int) $payout->id }} })">
                                                <x-filament::icon icon="heroicon-m-pencil-square" /> Adjust payout
                                            </button>
                                            <?php if ($payout->show): ?>
                                                <button type="button" class="vxw-btn vxw-btn--sm" wire:click="mountAction('edit_show_inputs', { payout_id: {{ (int) $payout->id }} })">
                                                    <x-filament::icon icon="heroicon-m-pencil-square" /> Edit inputs
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <div><div class="vxw-fig-label">Hours</div><div class="vxw-num">{{ number_format((float)$payout->hours_worked, 2) }}</div></div>
                                    <div><div class="vxw-fig-label">Shipments</div><div class="vxw-num">{{ $payout->shipments_count === null ? 'Not recorded' : number_format((int)$payout->shipments_count) }}</div></div>
                                    <div><div class="vxw-fig-label">Labels</div><div class="vxw-num">{{ $payout->label_count === null ? 'Not recorded' : number_format((int)$payout->label_count) }}</div></div>
                                    <div><div class="vxw-fig-label">PWE</div><div class="vxw-num">{{ $payout->pwe_count === null ? 'Not recorded' : number_format((int)$payout->pwe_count) }}</div></div>
                                    @if((float)$payout->loan_repayment_deducted > 0)
                                        <div><div class="vxw-fig-label">Loan withheld</div><div class="vxw-num">{{ $money($payout->loan_repayment_deducted) }}</div></div>
                                    @endif
                                    <div class="text-right max-[900px]:text-left"><div class="vxw-fig-label">Amount</div><div class="vxw-fig-value">{{ $money($payout->calculated_payout) }}</div></div>
                                    </article>
                                </details>
                            @endforeach
                            </details>
                        </div>
                    </details>
                @empty
                    <div class="vxw-empty">
                        <x-filament::icon icon="heroicon-o-users" />
                        <div class="vxw-empty-text">{{ $peopleSearch !== '' ? 'No people match your search.' : 'No payout lines are attached to this run yet.' }}</div>
                    </div>
                @endforelse

                <?php if ($unpaidAssistants->isNotEmpty() && $peopleSearch === '' && $peoplePage === $peopleLastPage): ?>
                    <div class="vx-payroll-role-head" data-payroll-role="assistant-unpaid">
                        <span>Streamer assistants with hours but no pay line</span>
                        <span class="vxw-meta">Add them before finalizing if they should be paid in this run</span>
                    </div>
                    @foreach($unpaidAssistants as $assistant)
                        <div class="vxw-row" wire:key="pay-assistant-hours-{{ $assistant['user_id'] }}">
                            <div class="vxw-row-main">
                                <div class="flex flex-wrap items-center gap-2"><span class="vxw-row-title">{{ $assistant['name'] }}</span><span class="vxw-pill vxw-pill--warn" style="height:20px;font-size:11px">No pay line</span></div>
                                <div class="vxw-row-line"><span>{{ number_format($assistant['hours'], 2) }} h clocked</span><?php if ($assistant['pending_review']): ?><span class="text-amber-600">{{ $assistant['pending_review'] }} to review</span><?php endif; ?></div>
                            </div>
                            <div class="vxw-row-side"><div class="vxw-fig"><div class="vxw-fig-label">Estimated</div><div class="vxw-fig-value" style="font-size:15px">{{ $assistant['estimated_pay'] !== null ? $money($assistant['estimated_pay']) : 'No rate set' }}</div></div></div>
                        </div>
                    @endforeach
                <?php endif; ?>
            </div>

            <?php if ($peopleLastPage > 1): ?>
                <div class="vxw-card-foot">
                    <span class="vxw-meta">{{ (($peoplePage-1)*$this::PEOPLE_PER_PAGE)+1 }}–{{ min($peoplePage*$this::PEOPLE_PER_PAGE,$peopleTotal) }} of {{ $peopleTotal }} people</span>
                    <div class="vxw-pager">
                        <button type="button" class="vxw-page" wire:click="previousPeoplePage" wire:loading.attr="disabled" wire:target="previousPeoplePage,nextPeoplePage" @disabled($peoplePage <= 1) aria-label="Previous page">‹</button>
                        <span class="vxw-meta px-2">{{ $peoplePage }} / {{ $peopleLastPage }}</span>
                        <button type="button" class="vxw-page" wire:click="nextPeoplePage({{ $peopleLastPage }})" wire:loading.attr="disabled" wire:target="previousPeoplePage,nextPeoplePage" @disabled($peoplePage >= $peopleLastPage) aria-label="Next page">›</button>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <aside class="vxw-aside">
            @php
                // Read-only approved tip attribution; never changes this pay run or distributes unmatched tips.
                // Only the people on this run: tips of streamers it doesn't pay stay off it.
                $streamerTips = $this->runStreamerTips();
                $streamerTips = collect($streamerTips)->sortByDesc('net')->values();
                $approvedTipNet = $streamerTips->sum('net');
                $importedTipNet = array_sum(array_column($tipChannels, 'net'));
            @endphp
            @php
                $vcxId = \App\Services\BusinessChannelNet::vcxId();
                $vcxRows = $vcxId && (int) $run->business_id === $vcxId
                    ? collect(app(\App\Services\CrossChannelPayoutReport::class)->forCollects($run->week_start->toDateString(), $run->week_end->toDateString(), $run->status))->where('run_id', $run->id)
                    : collect();
                $pairRows = $vcxRows->filter(fn ($row) => \App\Services\BusinessChannelNet::isPairChannel($row['channel']));
            @endphp
            @if($vcxId && (int) $run->business_id === $vcxId && auth()->user()?->canSeeBusinessFinancials())
                <section class="vxw-card" data-vx-collects-payouts>
                    <div class="vxw-card-head">
                        <h3 class="vxw-h2">Collects payouts · Breaks + Cards</h3>
                        <span class="vxw-pill vxw-pill--accent">{{ $money($pairRows->sum('recorded_payout')) }}</span>
                    </div>
                    <div class="vxw-card-body">
                        <dl class="vxw-dl">
                            @foreach($vcxRows->groupBy('channel') as $channel => $rows)
                                <div><dt><strong>{{ $channel }}</strong></dt><dd><strong>{{ $money($rows->sum('recorded_payout')) }}</strong></dd></div>
                                <div><dt>Tips included in payout</dt><dd>{{ $money($rows->sum('included_tips')) }}</dd></div>
                                <div><dt>Recorded payroll ledger deductions</dt><dd>{{ $money($rows->sum('recorded_ledger_deductions')) }}</dd></div>
                            @endforeach
                            <div><dt><strong>Breaks + Cards payout total</strong></dt><dd><strong>{{ $money($pairRows->sum('recorded_payout')) }}</strong></dd></div>
                            <div><dt>Included tips</dt><dd>{{ $money($pairRows->sum('included_tips')) }}</dd></div>
                            <div><dt>Recorded payroll ledger deductions</dt><dd>{{ $money($pairRows->sum('recorded_ledger_deductions')) }}</dd></div>
                        </dl>
                        <p class="vxw-meta mt-2">{{ $run->status === 'draft' ? 'Draft recorded payouts, before finalization deductions.' : 'Recorded payouts on this pay run.' }} Tips already included are not added again. Business-absorbed ledger corrections are shown in the channel net summary below, not deducted again from streamer pay. Other channels and unallocated payouts are excluded from the Breaks + Cards total.</p>
                    </div>
                </section>
            @endif
            @php
                $bizNet = $this->businessNet();
                $isVcx = in_array(strtolower(trim($run->business?->short_name ?? '')), ['vcx'], true)
                    || strtolower(trim($run->business?->name ?? '')) === 'vortex collects';
            @endphp
            <?php if ($bizNet['business'] && auth()->user()?->canSeeBusinessFinancials()): ?>
                <section class="vxw-card" data-vx-business-net>
                    <div class="vxw-card-head">
                        <h3 class="vxw-h2">{{ $isVcx ? 'VCX Transfer Amount' : $bizNet['business'] . ' streams · Whatnot net' }}</h3>
                        <span class="vxw-pill vxw-pill--accent">{{ $money($bizNet['total']) }}</span>
                    </div>
                    <div class="vxw-card-body">
                        <?php if ($bizNet['channels']): ?>
                            <div data-vx-pair-net style="border:1px solid #ddd6fe;background:linear-gradient(135deg,#f5f3ff,#ede9fe);border-radius:14px;padding:12px 14px;margin-bottom:12px">
                                <p class="vxw-meta" style="margin:0;font-weight:600">{{ \App\Services\BusinessChannelNet::PAIR_LABEL }}</p>
                                <strong style="font-size:24px;font-variant-numeric:tabular-nums">{{ $money($bizNet['pair']['net']) }}</strong>
                                <p class="vxw-meta" style="margin:0">{{ $bizNet['pair']['shows'] }} {{ \Illuminate\Support\Str::plural('show', $bizNet['pair']['shows']) }} · Whatnot net, this run's dates</p>
                                @if(($bizNet['pair']['chargebacks'] ?? 0) != 0)
                                    <p class="vxw-meta" style="margin:4px 0 0">Ledger chargebacks −{{ $money($bizNet['pair']['chargebacks']) }} · <strong>{{ $money($bizNet['pair']['after_chargebacks']) }}</strong> after</p>
                                @endif
                            </div>
                            <dl class="vxw-dl">
                                @foreach($bizNet['channels'] as $c)
                                    <div><dt>{{ $c['channel'] }} <span class="vxw-meta">({{ $c['shows'] }} {{ \Illuminate\Support\Str::plural('show', $c['shows']) }})</span></dt><dd>{{ $money($c['net']) }}</dd></div>
                                    @if(($c['chargebacks'] ?? 0) != 0)
                                        <div data-vx-channel-chargebacks><dt style="padding-left:12px"><button type="button" class="vx-cb-link" wire:click="mountAction('channelChargebacks', { channel: @js($c['channel']) })">− Ledger chargebacks <span class="vxw-meta">({{ $c['chargeback_entries'] }})</span></button></dt><dd class="text-danger-600" style="white-space:nowrap">−{{ $money($c['chargebacks']) }}</dd></div>
                                    @endif
                                @endforeach
                                <div><dt><strong>Total</strong></dt><dd><strong>{{ $money($bizNet['total']) }}</strong></dd></div>
                                @if(($bizNet['chargebacks'] ?? 0) != 0)
                                    <div><dt>− Ledger chargebacks (charged to the channel)</dt><dd style="white-space:nowrap">−{{ $money($bizNet['chargebacks']) }}</dd></div>
                                    <div><dt><strong>Net after chargebacks</strong></dt><dd><strong>{{ $money($bizNet['total_after_chargebacks']) }}</strong></dd></div>
                                @endif
                            </dl>
                            @if(($bizNet['chargebacks'] ?? 0) != 0)
                                <style>.vx-cb-link{color:inherit;text-align:left;text-decoration:underline;text-decoration-style:dotted;text-underline-offset:3px}.vx-cb-link:hover{color:var(--primary-600,#4f46e5)}</style>
                                <button type="button" class="vxw-btn vxw-btn--sm mt-3" style="width:100%;justify-content:center" wire:click="mountAction('channelChargebacks')">
                                    <x-filament::icon icon="heroicon-m-receipt-refund" style="width:16px;height:16px" /> View all {{ collect($bizNet['channels'])->sum('chargeback_entries') }} ledger chargebacks
                                </button>
                            @endif
                        <?php else: ?>
                            <p class="vxw-meta">No {{ $bizNet['business'] }} shows in this period.</p>
                        <?php endif; ?>
                        <p class="vxw-meta mt-2">Shows hosted by {{ $bizNet['business'] }} streamers, {{ $run->week_start?->format('M j') }} – {{ $run->week_end?->format('M j') }}.</p>
                    </div>
                </section>
            <?php endif; ?>
            <?php if (auth()->user()?->canSeeBusinessFinancials() && ($vcxNet = $this->vcxStreamsNet())): ?>
                <section class="vxw-card" data-vx-vcx-net-streams>
                    <div class="vxw-card-head">
                        <h3 class="vxw-h2">VCX net streams · Breaks + Cards</h3>
                        <span class="vxw-pill vxw-pill--accent">{{ $money($vcxNet['pair']['net']) }}</span>
                    </div>
                    <div class="vxw-card-body">
                        <?php if ($vcxNet['pair_channels']): ?>
                            <dl class="vxw-dl">
                                @foreach($vcxNet['pair_channels'] as $c)
                                    <div><dt>{{ $c['channel'] }} <span class="vxw-meta">({{ $c['shows'] }} {{ \Illuminate\Support\Str::plural('show', $c['shows']) }})</span></dt><dd>{{ $money($c['net']) }}</dd></div>
                                @endforeach
                                <div><dt><strong>Breaks + Cards total</strong></dt><dd><strong>{{ $money($vcxNet['pair']['net']) }}</strong></dd></div>
                                @if(($vcxNet['pair']['chargebacks'] ?? 0) != 0)
                                    <div><dt>− Ledger chargebacks</dt><dd style="white-space:nowrap">−{{ $money($vcxNet['pair']['chargebacks']) }}</dd></div>
                                    <div><dt><strong>After chargebacks</strong></dt><dd><strong>{{ $money($vcxNet['pair']['after_chargebacks']) }}</strong></dd></div>
                                @endif
                            </dl>
                        <?php else: ?>
                            <p class="vxw-meta">No VCX shows on Breaks or Cards in this period.</p>
                        <?php endif; ?>
                        <p class="vxw-meta mt-2">Whatnot net on shows VCX streamers hosted on Vortex Breaks and Vortex Cards, {{ $run->week_start?->format('M j') }} – {{ $run->week_end?->format('M j') }}. Other channels are left out.</p>
                    </div>
                </section>
            <?php endif; ?>
            <section class="vxw-card" data-vx-tip-streamers>
                <div class="vxw-card-head">
                    <h3 class="vxw-h2">Verified tips by streamer</h3>
                    <span class="vxw-pill">{{ $money($approvedTipNet / 100) }}</span>
                </div>
                <div class="vxw-card-body">
                    <?php if ($streamerTips->isNotEmpty()): ?>
                        <dl class="vxw-dl">
                            @foreach($streamerTips as $tip)
                                <div>
                                    <dt>{{ $tip['streamer'] }} <span class="vxw-meta">({{ number_format($tip['entries']) }} tips)</span></dt>
                                    <dd>{{ $money($tip['net'] / 100) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    <?php else: ?>
                        <p class="vxw-meta">No approved streamer tip assignments for this period yet.</p>
                    <?php endif; ?>
                    <p class="vxw-meta mt-2">Approved tips for the people on this run, {{ $run->week_start?->format('M j') }} – {{ $run->week_end?->format('M j') }}. Tips in a streamer's pay formula are on their show tips line.</p>
                    <details class="mt-3">
                        <summary class="vxw-meta cursor-pointer font-semibold">Imported tips by channel and reconciliation</summary>
                        <div class="mt-2">
                            <p class="vxw-meta">{{ $run->business_id ? $run->businessLabel() . ' imported' : 'All-channel imported' }} total: {{ $money($importedTipNet / 100) }}. Verified streamer total: {{ $money($approvedTipNet / 100) }}. These are different attribution scopes; the difference is not necessarily an error.</p>
                            <?php if ($tipChannels): ?>
                                <dl class="vxw-dl mt-2">
                                    @foreach($tipChannels as $channel)
                                        <div><dt>{{ $channel['channel'] }}</dt><dd>{{ $money($channel['net'] / 100) }}</dd></div>
                                    @endforeach
                                </dl>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
            </section>
            @if(!$isVcx && auth()->user()?->canSeeBusinessFinancials())
                @include('accounting.inventory-repurchase-transfer',['repurchase'=>\App\Support\InventoryRepurchaseTransfer::forRun($run)])
            @endif
            <?php if (!$isVcx && auth()->user()?->canSeeBusinessFinancials() && ($transfer = \App\Support\BusinessTransfer::forRun($run))): ?>
            @php
                $signed = fn ($v) => ((float) $v < 0 ? '−' : '') . '$' . number_format(abs((float) $v), 2);
            @endphp
            <section class="vxw-card" data-vx-transfer>
                <div class="vxw-card-head">
                    <h3 class="vxw-h2">Business account transfer<x-vx-help topic="payrun.transfer" /></h3>
                    <span class="vxw-pill vxw-pill--accent">Estimate — review required</span>
                </div>
                <div class="vxw-card-body">
                    <p class="vxw-meta">Estimated combined allocation, not an instruction to transfer funds. Verify complete earnings, product costs and compensation, and reconcile any separate inventory repurchase allocation before moving money. For the {{ $transfer['shows'] }} {{ \Illuminate\Support\Str::plural('show', $transfer['shows']) }} on this run. Pay counts everything for them except tips{{ $run->kind === 'wages' ? ', including profit share paid on a later run' : '' }}.</p>
                    @if(!empty($transfer['review_issues']))
                        @php
                            $reviewGroups = collect($transfer['review_issues'])->groupBy(fn ($issue) => preg_match('/^Show #(\d+):/', $issue, $match) ? (int) $match[1] : 0);
                            $reviewShows = \App\Models\Show::whereIn('id', $reviewGroups->keys()->filter()->all())->get()->keyBy('id');
                        @endphp
                        <details class="mt-3">
                            <summary class="vxw-meta cursor-pointer font-semibold">{{ $reviewGroups->count() }} shows · {{ count($transfer['review_issues']) }} issues</summary>
                            <div class="mt-2 space-y-2" style="max-height:320px;overflow:auto">
                                @foreach($reviewGroups as $showId => $issues)
                                    <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <strong class="text-sm break-words">{{ $reviewShows->get($showId)?->title ?? ('Show #'.$showId) }}</strong>
                                            @if($reviewShows->has($showId))
                                                <a class="text-sm font-semibold text-primary-600 dark:text-primary-400 underline" href="{{ \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $showId]) }}" target="_blank" rel="noopener">Open show #{{ $showId }} ↗</a>
                                            @endif
                                        </div>
                                        @foreach($issues as $issue)
                                            <p class="vxw-meta mt-1">{{ preg_replace('/^Show #\d+:\s*/', '', $issue) }}</p>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif
                    <dl class="vxw-dl mt-2">
                        <div><dt>Product cost</dt><dd>{{ $signed($transfer['product_cost']) }}</dd></div>
                        <div><dt>Whatnot net earnings</dt><dd>{{ $signed($transfer['net']) }}</dd></div>
                        @if(($transfer['chargebacks'] ?? 0) != 0)<div><dt>− Ledger chargebacks</dt><dd>{{ $signed($transfer['chargebacks']) }}</dd></div>@endif
                        <div><dt>− Pay for these shows</dt><dd>{{ $signed($transfer['payouts']) }}</dd></div>
                        <div><dt>= Business revenue</dt><dd>{{ $signed($transfer['business_revenue']) }}</dd></div>
                        <div><dt><strong>Estimated transfer</strong></dt><dd><strong>{{ $signed($transfer['transfer']) }}</strong></dd></div>
                    </dl>
                </div>
            </section>
            <?php endif; ?>
            @php $history = $this->history(); @endphp
            <section class="vxw-card" aria-label="Pay run history">
                <details class="vxw-disclose" open>
                    <summary class="vxw-card-head" style="border-bottom:0">
                        <h3 class="vxw-h2">History</h3>
                        <span class="vxw-meta">{{ count($history) }} {{ \Illuminate\Support\Str::plural('change', count($history)) }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-down" class="vxw-chevron" />
                    </summary>
                    <div class="vxw-card-body vx-hist" style="padding-top:0">
                        <style>
                            .vx-hist{--h-line:rgb(229 231 235)}
                            .dark .vx-hist{--h-line:rgb(55 65 81)}
                            .vx-hist-scroll{max-height:460px;overflow-y:auto;padding-right:4px}
                            .vx-hist-day{margin:12px 0 6px;font-size:.6875rem;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:rgb(107 114 128)}
                            .vx-hist-day:first-child{margin-top:4px}
                            .vx-hist ol{position:relative;display:grid;gap:4px;margin:0;padding:0;list-style:none}
                            .vx-hist li{position:relative;display:grid;grid-template-columns:28px minmax(0,1fr);gap:10px;padding-bottom:10px}
                            .vx-hist li:not(:last-child)::before{content:"";position:absolute;left:13px;top:30px;bottom:0;width:2px;background:var(--h-line)}
                            .vx-hist-ic{display:flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:999px;background:rgb(243 244 246);color:rgb(107 114 128)}
                            .vx-hist-ic svg{width:15px;height:15px}
                            .vx-hist-ic.t-ok{background:#ecfdf5;color:#059669}.vx-hist-ic.t-info{background:#eff6ff;color:#2563eb}
                            .vx-hist-ic.t-warn{background:#fffbeb;color:#d97706}.vx-hist-ic.t-accent{background:#f5f3ff;color:#7c3aed}
                            .dark .vx-hist-ic{background:rgb(31 41 55)}
                            .dark .vx-hist-ic.t-ok{background:rgba(16,185,129,.15);color:#6ee7b7}.dark .vx-hist-ic.t-info{background:rgba(59,130,246,.15);color:#93c5fd}
                            .dark .vx-hist-ic.t-warn{background:rgba(245,158,11,.15);color:#fcd34d}.dark .vx-hist-ic.t-accent{background:rgba(139,92,246,.15);color:#c4b5fd}
                            .vx-hist-top{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:2px 8px;padding-top:4px}
                            .vx-hist-title{font-size:.8125rem;font-weight:700;line-height:1.3}
                            .vx-hist-time{font-size:.6875rem;color:rgb(107 114 128);white-space:nowrap;font-variant-numeric:tabular-nums}
                            .vx-hist-sub{margin-top:2px;font-size:.75rem;color:rgb(75 85 99);line-height:1.35;overflow-wrap:anywhere}
                            .dark .vx-hist-sub{color:rgb(156 163 175)}
                            .vx-hist-amt{display:inline-flex;align-items:center;gap:5px;margin-top:5px;padding:2px 8px;border-radius:8px;background:rgb(249 250 251);border:1px solid var(--h-line);font-size:.75rem;font-weight:600;font-variant-numeric:tabular-nums}
                            .dark .vx-hist-amt{background:rgb(17 24 39)}
                            .vx-hist-amt s{color:rgb(156 163 175);font-weight:500}
                            .vx-hist-reason{margin-top:5px;padding:5px 8px;border-left:3px solid var(--h-line);font-size:.75rem;font-style:italic;color:rgb(75 85 99);overflow-wrap:anywhere}
                            .dark .vx-hist-reason{color:rgb(209 213 219)}
                            .vx-hist-empty{padding:18px 8px;text-align:center;font-size:.8125rem;color:rgb(107 114 128)}
                        </style>
                        @if($history === [])
                            <p class="vx-hist-empty">No changes yet. Edits to pay, chargebacks, loans and status show here.</p>
                        @else
                            <div class="vx-hist-scroll">
                                @foreach(collect($history)->groupBy(fn ($h) => $h['when']?->copy()->timezone(\App\Support\BusinessTime::zone())->format('D, M j') ?? '') as $day => $items)
                                    <div class="vx-hist-day">{{ $day }}</div>
                                    <ol>
                                        @foreach($items as $h)
                                            <li>
                                                <span class="vx-hist-ic t-{{ $h['tone'] }}"><x-filament::icon :icon="$h['icon']" /></span>
                                                <div>
                                                    <div class="vx-hist-top">
                                                        <span class="vx-hist-title">{{ $h['title'] }}</span>
                                                        <span class="vx-hist-time">{{ $h['when']?->copy()->timezone(\App\Support\BusinessTime::zone())->format('g:i A') }}</span>
                                                    </div>
                                                    @if($h['person'] || $h['show'])
                                                        <div class="vx-hist-sub">{{ collect([$h['person'], $h['show']])->filter()->implode(' · ') }}</div>
                                                    @endif
                                                    @if($h['to'])
                                                        <span class="vx-hist-amt">@if($h['from'])<s>{{ $h['from'] }}</s> →@endif {{ $h['to'] }}</span>
                                                    @endif
                                                    @if($h['reason'])<div class="vx-hist-reason">“{{ $h['reason'] }}”</div>@endif
                                                    <div class="vx-hist-sub">by {{ $h['who'] ?: 'System' }}</div>
                                                </div>
                                            </li>
                                        @endforeach
                                    </ol>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </details>
            </section>
            <section class="vxw-card">
                <details class="vxw-disclose">
                    <summary class="vxw-card-head" style="border-bottom:0">
                        <h3 class="vxw-h2">Run details</h3>
                        <x-filament::icon icon="heroicon-m-chevron-down" class="vxw-chevron" />
                    </summary>
                    <div class="vxw-card-body" style="padding-top:0">
                        <dl class="vxw-dl">
                            @foreach([['Status',$statusLabel],['Created by',$run->createdBy?->name],['Finalized by',$run->finalizedBy?->name],['Finalized at',$run->finalized_at?->copy()->timezone(\App\Support\BusinessTime::zone())->format('M j, Y g:i A')],['Notes',$run->notes]] as [$label,$value])
                                <div><dt>{{ $label }}</dt><dd>{{ $value ?: '—' }}</dd></div>
                            @endforeach
                        </dl>
                    </div>
                </details>
            </section>
        </aside>
    </div>
</div>
</x-filament-panels::page>
