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
        if (($changed->import_source !== 'auto_whatnot' && blank($changed->whatnot_show_id))
            || ! $changed->is_operational || $changed->status === 'cancelled') return;

        // A zero may go from pending to explicitly recorded without changing
        // the decimal column. Compare the evidence as well as the values.
        $previous = new Show;
        $previous->setRawAttributes($changed->getRawOriginal(), true);
        $financialChange = collect(['gross_revenue', 'whatnot_net', 'completed_earnings'])->contains(
            fn ($field) => $previous->observedFinancialAmount($field) !== $changed->observedFinancialAmount($field)
        );
        $key = "whatnot-draft-pay-refresh:{$changed->id}";
        $importRetry = $changed->wasChanged(['last_analytics_synced_at', 'last_synced_at', 'raw_import_payload']) && Cache::has($key);
        if (! $financialChange && ! $importRetry) return;

        try {
            $this->refresh((int) $changed->id);
            Cache::forget($key);
        } catch (WeeklyWagesNotPrepared $e) {
            // Preparing the weekly shared burden belongs to the regular
            // wages/combined run. Do not create or move that claim here.
            Cache::put($key, true, now()->addDays(2));
            logger()->info('Deferred Whatnot draft pay refresh until weekly wages are prepared.', ['show_id' => $changed->id]);
        } catch (\Throwable $e) {
            // Analytics remain recorded. Retry on a subsequent import rather
            // than rolling back Whatnot data for a payroll configuration issue.
            Cache::put($key, true, now()->addDays(2));
            report($e);
        }
    }

    private function refresh(int $showId): void
    {
        $batchIds = Payout::query()->where('show_id', $showId)->where('status', 'draft')
            ->whereNotNull('weekly_payout_batch_id')->where('payout_type', '!=', OtherPayService::TYPE)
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
            if (! $show || ! $show->is_operational || $show->status === 'cancelled'
                || ! in_array($show->streamerLogEntry?->status, ['streamer_reviewed', 'admin_approved'], true)) return;

            $drafts = Payout::query()->where('show_id', $showId)->where('status', 'draft')
                ->whereIn('weekly_payout_batch_id', $runs->modelKeys())
                ->where('payout_type', '!=', OtherPayService::TYPE)
                ->orderBy('id')->lockForUpdate()->get();
            $members = $show->streamers->filter(fn ($member) => $drafts->contains('streamer_id', $member->id)
                && $this->payouts->hasFinancialInputsForPay($show, $member));
            if ($members->isEmpty()) return;

            $this->payouts->calculateForShow($show, $members->pluck('id')->map(fn ($id) => (int) $id)->all(),
                array_map('intval', $runs->modelKeys()));
            $runs->each->recalculateTotal();
        }, 3);
    }
}
