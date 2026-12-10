<?php

namespace App\Services;

use App\Models\WeeklyPayoutBatch;

/**
 * Informational checks only. Never calls payout calculators, writes models,
 * or participates in readiness/finalization decisions.
 */
final class PayRunReconciliationDiagnostics
{
    /** @return array<int, array{show_id:int, title:string, label:string, detail:string}> */
    public function for(WeeklyPayoutBatch $batch): array
    {
        $batch->loadMissing('payouts.show');
        $flags = [];
        $showIds = $batch->payouts->pluck('show_id')->filter()->unique()->values();
        // No shows on the run: nothing to look up (and no empty IN () queries).
        $allLines = $showIds->isEmpty() ? collect() : \App\Models\Payout::query()->whereIn('show_id',$showIds)
            ->with('batch:id,status')->get()->groupBy('show_id');
        $ledgerTips = $showIds->isEmpty() ? collect() : \Illuminate\Support\Facades\DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le','le.id','=','a.whatnot_ledger_entry_id')
            ->whereIn('a.show_id',$showIds)->where('a.status','approved')
            ->where(fn ($q)=>$q->where('a.category','tips')->orWhereRaw('LOWER(TRIM(le.transaction_type)) IN (?, ?)',['tip','tips']))
            ->selectRaw('a.show_id, SUM(le.amount) as total')->groupBy('a.show_id')->pluck('total','show_id');

        foreach ($batch->payouts->pluck('show')->filter()->unique('id') as $show) {
            $label = (string) ($show->title ?: 'Show #'.$show->id);
            $add = static function (string $title, string $detail) use (&$flags, $show, $label): void {
                $flags[] = ['show_id' => (int) $show->id, 'title' => $title, 'label' => $label, 'detail' => $detail];
            };

            if (in_array((string) $show->analytics_sync_status, ['pending', 'failed', 'unavailable'], true)) {
                $add('Analytics not finalized', 'Whatnot API status: '.(string) $show->analytics_sync_status.'. Figures may be provisional.');
            }
            if ((bool) $show->financials_revised_after_lock) {
                $add('Financial revision after approval', 'The show was flagged for revised financial data after it was locked. Compare with saved pay lines.');
            }
            $recorded = round((float)$show->tips,2);
            $attributed = round((float)($ledgerTips[$show->id] ?? 0),2);
            $lines = $allLines->get($show->id,collect());
            $included = round((float)$lines->sum('tips_included'),2);
            $locked = round((float)$lines->filter(fn ($line)=>in_array($line->batch?->status,['finalized','submitted_to_adp','paid'],true) || $line->status==='paid')->sum('tips_included'),2);
            $available = max($recorded,$attributed);
            if ($recorded > 0 && $attributed > 0 && abs($recorded-$attributed) > .01) {
                $add('Tip sources differ',sprintf('Show records $%.2f; approved ledger attribution $%.2f. Review source completeness; the amounts may overlap.',$recorded,$attributed));
            }
            if (abs($available-$included) > .01) {
                $add('Tips reconciliation',sprintf('Recorded tip basis $%.2f; all saved pay lines $%.2f, including $%.2f on locked or paid lines. Compare eligibility, split and pay schedule before making corrections.',$available,$included,$locked));
            }
            if ((bool) $show->channel_attribution_suspect) {
                $add('Channel attribution needs review', 'Confirm this show belongs to the correct Whatnot channel.');
            }
        }

        return $flags;
    }
}
