<?php

namespace App\Services;

use App\Exceptions\WeeklyWagesNotPrepared;
use App\Models\Payout;
use App\Models\Show;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Show-report estimates read fresh analytics on demand. Pay already attached
 * to an open draft needs an explicit refresh when Whatnot's figures arrive.
 * This never approves a report, makes a pay run, or alters a closed payout.
 */
final class WhatnotDraftPayrollRefresh
{
    public function __construct(private readonly PayoutService $payouts) {}

    public function onShowUpdated(Show $changed): void
    {
        if (! $changed->is_operational || $changed->status === 'cancelled') return;

        // A zero may go from pending to explicitly recorded without changing
        // the decimal column. Compare the evidence as well as the values.
        $previous = new Show;
        $previous->setRawAttributes($changed->getRawOriginal(), true);
        $financialChange = collect(['gross_revenue', 'whatnot_net', 'completed_earnings'])->contains(
            fn ($field) => $previous->observedFinancialAmount($field) !== $changed->observedFinancialAmount($field)
        );
        $key = "whatnot-draft-pay-refresh:{$changed->id}";
        $importRetry = $changed->wasChanged(['last_analytics_synced_at', 'last_synced_at', 'raw_import_payload']) && Cache::has($key);
        if (! $financialChange && ! $importRetry && ! $changed->wasChanged(['tips', 'total_tips', 'units_sold', 'show_duration'])) return;
        $showId = (int) $changed->id;
        DB::afterCommit(fn () => $this->onInputsChanged($showId));
    }

    public function onInputsChanged(int $showId, bool $force = false, array $excludedRunIds = []): void
    {
        if (!$force && ! \App\Models\Setting::getBool('payroll_auto_recalculate_drafts', true)) return;
        $key = "whatnot-draft-pay-refresh:{$showId}";

        try {
            $this->refresh((int) $showId, $excludedRunIds);
            Cache::forget($key);
        } catch (WeeklyWagesNotPrepared $e) {
            // Preparing the weekly shared burden belongs to the regular
            // wages/combined run. Do not create or move that claim here.
            Cache::put($key, true, now()->addDays(2));
            logger()->info('Deferred Whatnot draft pay refresh until weekly wages are prepared.', ['show_id' => $showId]);
        } catch (\Throwable $e) {
            // Analytics remain recorded. Retry on a subsequent import rather
            // than rolling back Whatnot data for a payroll configuration issue.
            Cache::put($key, true, now()->addDays(2));
            report($e);
        }
    }

    public function refreshOpenDrafts(array $excludedRunIds = []): void
    {
        // One show at a time; the shared refresh locks all affected runs
        // in a stable order. Existing manual/legacy schedules are untouched.
        Payout::query()->where('status', 'draft')->whereNotNull('show_id')
            ->whereHas('batch', fn ($q) => $q->where('status', 'draft'))
            ->whereNotIn('weekly_payout_batch_id', $excludedRunIds)->distinct()->pluck('show_id')->each(fn ($id) => $this->onInputsChanged((int) $id, force: true, excludedRunIds: $excludedRunIds));
        WeeklyPayoutBatch::query()->where('status', 'draft')->whereNotIn('id', $excludedRunIds)->orderBy('id')->pluck('id')->each(function ($id) {
            DB::transaction(function () use ($id) {
                $run = WeeklyPayoutBatch::query()->lockForUpdate()->find($id);
                if (!$run || !$this->payouts->allowsAutomaticFinancialRefresh($run)) return;
                $fulfillmentWarnings = [];
                $clockWarnings = [];
                if (in_array($run->kind, [null,'wages'], true)) {
                    $fulfillmentWarnings = app(FulfillmentShipmentPayroll::class)->sync($run, existingOnly: true);
                    $clockWarnings = app(PayRunAutomationService::class)->syncClockedTime($run, $run->week_start, $run->week_end, $run->business_id, existingOnly: true);
                }
                $warnings = app(MarketplacePayroll::class)->sync($run, existingOnly: true);
                app(PayRunLedgerChargeService::class)->sync($run);
                $review = $run->auto_refresh_review ?? [];
                unset($review['marketplace'], $review['fulfillment'], $review['clocked_time']);
                if ($clockWarnings !== []) $review['clocked_time'] = $clockWarnings;
                if ($fulfillmentWarnings !== []) $review['fulfillment'] = $fulfillmentWarnings;
                if ($warnings !== []) $review['marketplace'] = $warnings;
                if ($review !== ($run->auto_refresh_review ?? [])) $run->update(['auto_refresh_review' => $review]);
                $run->recalculateTotal();
            }, 3);
        });
    }

    public function refresh(int $showId, array $excludedRunIds = []): void
    {
        $batchIds = Payout::query()->where('show_id', $showId)->where('status', 'draft')
            ->whereNotNull('weekly_payout_batch_id')->whereNotIn('weekly_payout_batch_id', $excludedRunIds)->where('payout_type', '!=', OtherPayService::TYPE)
            ->whereHas('batch', fn ($q) => $q->where('status', 'draft'))
            ->distinct()->pluck('weekly_payout_batch_id');
        if ($batchIds->isEmpty()) return;

        DB::transaction(function () use ($showId, $batchIds) {
            // Same lock order as building/finalizing a run: lock the pay runs
            // before touching their payout rows, and recheck current status.
            $runs = WeeklyPayoutBatch::query()->whereKey($batchIds->all())->orderBy('id')
                ->lockForUpdate()->get()->filter(fn ($run) => $this->payouts->allowsAutomaticFinancialRefresh($run));
            if ($runs->isEmpty()) return;

            $show = Show::query()->with(['streamers', 'streamerLogEntry', 'channel'])->find($showId);
            // A saved draft can legitimately include an aired show whose
            // report is incomplete or exempt. Only its existing formula
            // lines are refreshed; approval/readiness/finalization are not
            // changed by this operation.
            if (! $show || ! $show->is_operational || $show->status === 'cancelled') return;

            $drafts = Payout::query()->where('show_id', $showId)->where('status', 'draft')
                ->whereIn('weekly_payout_batch_id', $runs->modelKeys())
                ->where('payout_type', '!=', OtherPayService::TYPE)
                ->orderBy('id')->lockForUpdate()->get();
            $result = $this->payouts->refreshExistingShowLines($show, $drafts);
            foreach ($runs as $run) {
                $review = $run->auto_refresh_review ?? [];
                $key = 'show_' . $showId;
                unset($review[$key]);
                if (!empty($result['reviews'][$run->id])) $review[$key] = $result['reviews'][$run->id];
                if ($review !== ($run->auto_refresh_review ?? [])) $run->update(['auto_refresh_review' => $review]);
                $run->recalculateTotal();
            }
        }, 3);
    }
}
