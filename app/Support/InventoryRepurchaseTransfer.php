<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\Show;
use App\Models\Payout;
use App\Models\WeeklyPayoutBatch;
use App\Services\VcxBusinessLedgerCorrections;
use App\Services\LedgerChargeReport;
use Illuminate\Support\Facades\DB;

final class InventoryRepurchaseTransfer
{
    public const IDS = 'inventory_repurchase_streamer_ids';
    public const LABEL = 'inventory_repurchase_account_label';

    public static function ids(): array
    {
        $ids = json_decode((string) Setting::get(self::IDS, '[]'), true);
        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
    }

    public static function forRun(WeeklyPayoutBatch $run): ?array
    {
        if (!in_array($run->kind,[null,'wages'],true) || !($ids = self::ids())) return null;
        $runLines = $run->payouts()->whereIn('streamer_id',$ids)->get();
        if ($runLines->isEmpty()) return null;
        $showIds = $runLines->pluck('show_id')->filter()->unique()->values();
        // Marketplace lines are not streamed shows. Never silently fold an
        // order into this show-only account allocation: it has its own ledger
        // earnings and confirmed-cost workflow, and may already belong to a show.
        $marketplaceIds = $runLines->pluck('marketplace_order_id')->filter()->unique();
        if ($showIds->isEmpty() && $marketplaceIds->isEmpty()) return null;
        $shows = Show::whereIn('id',$showIds)->with(['streamers','streamerLogEntry','latestDeductionRequest.lines'])->get();
        $lines = Payout::whereIn('show_id',$showIds)->with('batch')
            ->whereNotIn('payout_type',[...PayRunSchedules::TIP_TYPES,'other_payment','run_adjustment','weekly_burden_allowance'])->get()->groupBy('show_id');
        $problems = [];
        $problemShows = [];
        $net = $cost = $wages = $share = $other = $burden = $ledger = 0.0;
        $marketplaceCount = $marketplaceIds->count();
        if ($marketplaceCount) {
            $problems[] = 'Standalone Marketplace orders require separate business-account reconciliation before transfer.';
            $problemShows[] = ['id' => null, 'title' => 'Marketplace sales', 'message' => end($problems)];
        }
        $included = 0;
        $knownNet = $knownCost = $knownPay = $estimatedNet = 0;
        foreach ($shows as $show) {
            $primary = $show->streamers->firstWhere('pivot.is_primary',true) ?? $show->streamers->first();
            // Never attribute another team's entire show to this bank account.
            if (!$primary || !in_array((int)$primary->id,$ids,true) || $show->streamers->contains(fn($s)=>!in_array((int)$s->id,$ids,true))) {
                $problems[] = $show->title.' — mixed or unverified team ownership.';
                $problemShows[] = ['id' => $show->id, 'title' => $show->title, 'message' => substr(end($problems), strlen($show->title.' — '))];
                continue;
            }
            $pay = $lines->get($show->id,collect());
            if ($pay->contains(fn($p)=>!in_array((int)$p->streamer_id,$ids,true) || ($p->batch && (int)$p->batch->business_id !== (int)$run->business_id))) {
                $problems[] = $show->title.' — compensation attribution needs review.';
                $problemShows[] = ['id' => $show->id, 'title' => $show->title, 'message' => substr(end($problems), strlen($show->title.' — '))];
                continue;
            }
            // Only one wages/all-pay run may claim this show's transfer.
            $wageRuns = $pay->filter(fn($p)=>$p->batch && in_array($p->batch->kind,[null,'wages'],true))->pluck('weekly_payout_batch_id')->unique();
            if ($wageRuns->count() !== 1 || (int)$wageRuns->first() !== (int)$run->id) {
                $problems[] = $show->title.' — transfer run ownership is ambiguous.';
                $problemShows[] = ['id' => $show->id, 'title' => $show->title, 'message' => substr(end($problems), strlen($show->title.' — '))];
                continue;
            }
            $earnings = ProfitShareFormula::earningsForShow($show);
            $pl = $show->profitAndLoss();
            $main = $pay->where('streamer_id',$primary->id)->whereNotIn('payout_type',['show_hours'])->values();
            $snapshot = $main->count() === 1 ? $main->first() : null;
            // Profit-share calculations historically stored a zero when no
            // report was filed. Closing a run freezes the input, but does not
            // turn that placeholder into documented zero inventory cost.
            $savedCost = $snapshot?->product_cost;
            $approvedCost = $pl['cogs_recorded'] ? (float) $pl['cogs'] : null;
            $hasNonzeroSnapshot = $savedCost !== null && (float) $savedCost !== 0.0;
            $closed = ['finalized', 'submitted_to_adp', 'paid'];
            $closedZeroConflicts = $savedCost !== null && (float) $savedCost === 0.0
                && in_array($snapshot?->batch?->status, $closed, true)
                && $approvedCost !== null && $approvedCost !== 0.0;
            $costConflict = $savedCost !== null && $approvedCost !== null
                && abs((float) $savedCost - $approvedCost) >= 0.01;
            $showCost = $closedZeroConflicts || ($hasNonzeroSnapshot && $costConflict)
                ? null : ($hasNonzeroSnapshot ? (float) $savedCost : $approvedCost);
            $issues = [];
            // The source worksheet's independent sale path pays the independent
            // streamer, rather than placing stock and profit in the shared account.
            if ($snapshot?->payout_type === 'sales_split') {
                $problems[] = $show->title.' — independent sales split requires separate ownership reconciliation.';
                $problemShows[] = ['id' => $show->id, 'title' => $show->title, 'message' => end($problems)];
                continue;
            }
            // Weekly allowance is a separate personal payroll line (no show ID).
            // The recorded primary show burden is subtracted exactly once here.
            // Older manually embedded add-backs make the base compensation
            // ambiguous; do not estimate a transfer from those rows.
            if ($pay->contains(fn($p)=>preg_match('/\[(?:TY_)?BURDEN_ADDBACK:/', (string)$p->calculation_notes))) {
                $issues[] = 'legacy embedded burden allowance requires reconciliation';
            }
            if ($snapshot?->payout_type === 'shift_share' && $snapshot->burden_amount === null) {
                $issues[] = 'shift-share burden not recorded';
            } elseif ($snapshot?->burden_amount !== null) {
                $burden += (float)$snapshot->burden_amount;
            }
            $corrections = self::businessCorrectionsForShow($show->id);
            $ledger += $corrections['amount'];
            if ($corrections['marketplace_conflicts'] > 0) {
                $issues[] = 'matched Marketplace correction requires reconciliation before shared-account transfer';
            }
            if ($earnings === null) {
                $issues[] = 'Whatnot net earnings not recorded';
            } else {
                $net += $earnings;
                $knownNet++;
                // The legacy net fallback is useful for review, but it is not
                // a recorded Completed Earnings amount from Whatnot.
                if ($show->completed_earnings === null) {
                    $estimatedNet++;
                }
            }
            if ($showCost === null) {
                $issues[] = $closedZeroConflicts
                    ? 'closed payroll cost of zero conflicts with approved inventory cost'
                    : ($costConflict
                        ? 'payroll product cost differs from approved inventory cost; reconcile before transfer'
                        : 'product cost not recorded in payroll or approved inventory');
            } else {
                $cost += $showCost;
                $knownCost++;
            }
            $payIssues = [];
            foreach ($show->streamers as $member) {
                $memberLines = $pay->where('streamer_id',$member->id);
                $mainCount = $memberLines->whereNotIn('payout_type',['show_hours'])->count();
                if ($mainCount !== 1) $payIssues[] = $member->name.' has '.$mainCount.' main pay lines (expected one)';
                if ($memberLines->where('payout_type','show_hours')->count() > 1) $payIssues[] = $member->name.' has duplicate wage lines';
            }
            if ($pay->contains(fn($p)=>$p->calculated_payout === null)) $payIssues[] = 'a compensation amount is missing';
            if ($payIssues) $issues = array_merge($issues,$payIssues);
            else $knownPay++;
            // Display known, nonduplicated recorded compensation even when a
            // different input is missing. Never calculate a bank total from it.
            foreach ($pay->groupBy(fn($p)=>$p->streamer_id.':'.$p->payout_type) as $sameType) {
                if ($sameType->count() !== 1) continue;
                $p = $sameType->first();
                if ($p->calculated_payout === null) continue;
                $amount = (float)$p->calculated_payout + (float)$p->loan_repayment_deducted + (float)$p->ledger_charges_deducted - (float)$p->tips_included;
                if (in_array($p->payout_type,PayRunSchedules::SHARE_TYPES,true)) $share += $amount;
                elseif (in_array($p->payout_type,['show_hours','hourly','pwe_labels'],true)) $wages += $amount;
                else $other += $amount;
            }
            if ($issues) {
                $problems[] = $show->title.' — '.implode('; ',$issues).'.';
                $problemShows[] = ['id' => $show->id, 'title' => $show->title, 'message' => substr(end($problems), strlen($show->title.' — '))];
                continue;
            }
            $included++;
        }
        foreach ($showIds->diff($shows->pluck('id')) as $missingId) {
            $problems[] = "Show #{$missingId} — show record unavailable.";
            $problemShows[] = ['id' => null, 'title' => "Show #{$missingId}", 'message' => 'Show record unavailable.'];
        }
        $pay = round($wages+$share+$other,2);
        // The sheet uses net earnings minus cost, burden, wages and share.
        // Business-carried signed ledger adjustments are distinct from
        // personal deductions already restored to gross compensation.
        $revenue = round($net-$cost-$pay-$burden-$ledger,2);
        $compensationProvisional = $run->status==='draft' || $lines->flatten(1)->contains(
            fn($p)=>!$p->batch || !in_array($p->batch->status,['finalized','submitted_to_adp','paid'],true)
        );
        return [
            'label'=>trim((string)Setting::get(self::LABEL,'Inventory repurchase')) ?: 'Inventory repurchase',
            'shows'=>$included,'expected_shows'=>$showIds->count(),'problems'=>$problems,'problem_shows'=>$problemShows,
            'known_net'=>$knownNet,'known_cost'=>$knownCost,'known_pay'=>$knownPay,'estimated_net'=>$estimatedNet,
            'net'=>$knownNet ? round($net,2) : null,'product_cost'=>$knownCost ? round($cost,2) : null,'wages'=>round($wages,2),
            'share'=>round($share,2),'other'=>round($other,2),'pay'=>$pay,
            'burden'=>round($burden,2),'ledger'=>round($ledger,2),'marketplace_review_count'=>$marketplaceCount,
            'business_revenue'=>$problems ? null : $revenue,
            'transfer'=>$problems ? null : round($cost+$revenue,2),
            'provisional'=>$estimatedNet > 0 || $compensationProvisional,
            'compensation_provisional'=>$compensationProvisional,
        ];
    }

    /** Signed approved show corrections borne by the business, not personal payroll.
     * Marketplace earnings already incorporate ledger activity and are excluded.
     */
    private static function businessCorrectionsForShow(int $showId): array
    {
        $query = DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le', 'le.id', '=', 'a.whatnot_ledger_entry_id')
            ->where('a.status', 'approved')
            ->whereIn('a.category', LedgerChargeReport::CATEGORIES)
            ->where('a.show_id', $showId);
        $conflicts = VcxBusinessLedgerCorrections::marketplaceConflicts(clone $query)->distinct()->count('le.id');
        $rows = VcxBusinessLedgerCorrections::excludePersonalAndMarketplace($query)->get(['le.id','le.amount']);
        return [
            'amount' => round(-(float)$rows->unique('id')->sum('amount'), 2),
            'marketplace_conflicts' => $conflicts,
        ];
    }
}
