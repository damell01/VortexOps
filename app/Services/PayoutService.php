<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\WeeklyPayoutBatch;
use App\Support\ProfitShareFormula;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PayoutService
{
    /** Pay lines kept apart from a person's main line for a show: type => key on the computed result. */
    public const SPLIT_LINES = ['show_hours' => 'split_hourly', 'show_tips' => 'split_tips'];

    public function calculateForShow(Show $show, ?array $refreshExistingFor = null, array $refreshRunIds = [], ?int $scheduledRunId = null): array
    {
        $streamers = $show->streamers;

        if ($streamers->isEmpty()) {
            return [];
        }

        $payouts = [];

        $allExisting = Payout::with('batch')->where('show_id', $show->id)
            ->whereIn('streamer_id', $refreshExistingFor ?? $streamers->pluck('id'))
            ->where('payout_type', '!=', OtherPayService::TYPE)
            ->get();
        // Background refresh only touches existing eligible member formula lines
        // on the specific draft runs already locked by its caller.
        if ($refreshExistingFor !== null) {
            $members = $streamers->keyBy('id');
            $allExisting = $allExisting->filter(fn ($line) => in_array($line->payout_type, [
                $members->get($line->streamer_id)?->payout_type, ...array_keys(self::SPLIT_LINES),
            ], true));
        }
        // Opted-in scheduled setup must not indirectly recalculate a payout
        // attached to another (possibly skipped/manual) draft run. Unassigned
        // estimates and new lines can still be created for the current run.
        $editable = fn (?Payout $p) => $p && ! $p->isManualPayrollAmount() && $p->status === 'draft' && (! $p->batch || $p->batch->status === 'draft')
            && ($scheduledRunId === null || ! $p->weekly_payout_batch_id || (int) $p->weekly_payout_batch_id === $scheduledRunId)
            && ($refreshExistingFor === null || (in_array((int) $p->weekly_payout_batch_id, $refreshRunIds, true)
                && (float) $p->loan_repayment_deducted === 0.0 && (float) $p->ledger_charges_deducted === 0.0));
        foreach ($allExisting as $line) {
            if (! $line->isManualPayrollAmount() && (($refreshExistingFor === null && $scheduledRunId === null) || $editable($line))) app(OtherPayService::class)->preserveLegacy($line);
        }
        // Wages and profit share always remain separate pay lines, and so do
        // tips a business pays monthly. SPLIT_LINES names those extra lines.
        $existingPayouts = $allExisting->whereNotIn('payout_type', array_keys(self::SPLIT_LINES))->keyBy('streamer_id');
        $existingSplits = collect(self::SPLIT_LINES)->map(fn ($key, $type) => $allExisting->where('payout_type', $type)->keyBy('streamer_id'));

        foreach ($streamers as $index => $streamer) {
            if ($refreshExistingFor !== null && ! in_array((int) $streamer->id, $refreshExistingFor, true)) continue;
            $existing = $existingPayouts->get($streamer->id);
            // Background financial refresh does not create new payout lines or
            // move a member to a different compensation type. Normal pay-run
            // calculation remains responsible for attaching and creating lines.
            if ($refreshExistingFor !== null && (! $existing || $existing->payout_type !== $streamer->payout_type)) continue;
            // A calculation for a new wage/share run must never rewrite pay
            // already submitted, finalized or paid on another run.
            $protectedMain = $existing && ! $editable($existing);
            $hasSplit = $existingSplits->contains(fn ($lines) => $lines->has($streamer->id));
            // A different, open draft may have a protected main share and
            // still need a new wage/tip split for this opted-in schedule.
            $otherDraft = $scheduledRunId !== null && $existing && $existing->status === 'draft'
                && $existing->batch?->status === 'draft';
            if ($protectedMain && ! $hasSplit && ! $otherDraft) {
                $payouts[] = $existing;
                continue;
            }

            $isPrimary = $this->isPrimaryOnShow($streamers, $streamer, $index);

            $result = $this->computeStreamerPayout($streamer, $show, $streamers->count(), $isPrimary);
            $inputHash = $this->showInputFingerprint($show, $streamer);
            $splitLines = [];
            foreach (self::SPLIT_LINES as $type => $key) {
                $splitLines[$type] = $result[$key] ?? null;
                unset($result[$key]);
            }

            $payout = $existing
                ? ($protectedMain ? $existing : $existing->fill($result))
                : new Payout(array_merge($result, [
                    'show_id'     => $show->id,
                    'streamer_id' => $streamer->id,
                ]));

            if (! $protectedMain) {
                $this->retainCorrectionDeductions($payout);
                $payout->saveAutomaticCalculation('show_formula', $inputHash);
            }
            $payouts[] = $payout;

            foreach ($splitLines as $type => $line) {
                $splitPayout = $existingSplits[$type]->get($streamer->id);
                if ($refreshExistingFor !== null && (! $splitPayout || ! $line)) continue;
                if ($line) {
                    $splitPayout ??= new Payout(['show_id' => $show->id, 'streamer_id' => $streamer->id]);
                    if (! $splitPayout->exists || $editable($splitPayout)) {
                        $splitPayout->fill($line + [
                            'payout_type' => $type,
                            'gross_show_revenue' => 0,
                            'owner_fee_deducted' => 0,
                            'tips_included' => 0,
                            'routing_bank_label' => $result['routing_bank_label'] ?? null,
                            'status' => 'draft',
                        ]);
                        // Only align an unassigned wage line with a combined run
                        // when the show's canonical payroll date belongs to it.
                        $payrollDate = $show->payrollDate();
                        if ($refreshExistingFor === null && $type === 'show_hours' && ! $splitPayout->weekly_payout_batch_id
                            && $payout->batch && $payout->batch->kind === null
                            && $payout->batch->status === 'draft'
                            && ($scheduledRunId === null || (int) $payout->batch->id === $scheduledRunId)
                            && $payrollDate !== null
                            && $payrollDate >= $payout->batch->week_start->toDateString()
                            && $payrollDate <= $payout->batch->week_end->toDateString()) {
                            $splitPayout->weekly_payout_batch_id = $payout->weekly_payout_batch_id;
                        }
                        $this->retainCorrectionDeductions($splitPayout);
                        $splitPayout->saveAutomaticCalculation('show_formula', $inputHash);
                    }
                    $payouts[] = $splitPayout;
                } elseif ($editable($splitPayout)) {
                    $splitPayout->delete();
                }
            }
        }

        return $payouts;
    }

    /** Rate-independent fingerprint of the actual source inputs, not the saved payout amount. */
    public function showInputFingerprint(Show $show, Streamer $member): string
    {
        $report = $show->relationLoaded('streamerLogEntry') ? $show->streamerLogEntry : $show->streamerLogEntry()->first();
        return hash('sha256', json_encode([
            'gross' => $show->observedFinancialAmount('gross_revenue'),
            'net' => $show->observedFinancialAmount('whatnot_net'),
            'completed' => $show->completed_earnings === null ? null : (float) $show->completed_earnings,
            'tips' => $this->showTips($show), 'units' => $show->units_sold, 'duration' => $show->show_duration,
            'cost' => $report?->product_cost === null ? null : (float) $report->product_cost,
            'hours' => $this->workedHours($member, $show, $report),
            'shipments' => $report?->number_of_shipments ?? $show->shipments()->count(),
            'pwe' => $report?->pwe_count, 'labels' => $report?->label_count,
            'split' => $this->confirmedShipmentSplit($show, $report),
            'date' => $show->payrollDate(), 'channel' => $show->whatnot_channel_id,
            'members' => $show->streamers->map(fn ($s) => [(int) $s->id, (bool) ($s->pivot->is_primary ?? false)])->sortBy(fn ($v) => $v[0])->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Recalculate only positively identified, existing automatic lines whose
     * source changed. Caller holds the draft-run/payout locks. No row, amount
     * adjustment, manual override or deleted payout is created or removed.
     *
     * @return array{updated:int,reviews:array<int,list<string>>}
     */
    public function refreshExistingShowLines(Show $show, \Illuminate\Support\Collection $lines): array
    {
        $members = $show->streamers->values();
        $updated = 0;
        $reviews = [];
        foreach ($members as $index => $member) {
            $mine = $lines->where('streamer_id', $member->id);
            if ($mine->isEmpty()) continue;
            if (! $this->hasFinancialInputsForPay($show, $member)) continue;
            $inputHash = $this->showInputFingerprint($show, $member);
            $result = $this->computeStreamerPayout($member, $show, $members->count(), $this->isPrimaryOnShow($members, $member, $index));
            $candidates = [];
            foreach (self::SPLIT_LINES as $type => $key) {
                if ($result[$key] ?? null) $candidates[$type] = $result[$key] + [
                    'payout_type' => $type, 'gross_show_revenue' => 0, 'owner_fee_deducted' => 0,
                    'tips_included' => 0, 'routing_bank_label' => $result['routing_bank_label'] ?? null, 'status' => 'draft',
                ];
                unset($result[$key]);
            }
            $candidates[$member->payout_type] = $result;

            foreach ($mine as $line) {
                if ($line->status !== 'draft' || ! $line->weekly_payout_batch_id || $line->marketplace_order_id
                    || in_array($line->payout_type, [OtherPayService::TYPE, 'other_payment', FulfillmentShipmentPayroll::TYPE], true)) continue;
                $runId = (int) $line->weekly_payout_batch_id;
                $candidate = $candidates[$line->payout_type] ?? null;
                if (!$candidate) {
                    // A now-inapplicable calculation must not delete the saved
                    // payment or reinterpret a different pay type automatically.
                    $reviews[$runId][] = "Payout #{$line->id}: current source no longer supplies this line; saved payment kept.";
                    continue;
                }
                $differs = round((float) $candidate['calculated_payout'], 2) !== round((float) $line->calculated_payout, 2);
                if (! $line->isAutomaticPayrollAmount('show_formula')
                    || (float) $line->loan_repayment_deducted !== 0.0 || (float) $line->ledger_charges_deducted !== 0.0) {
                    if ($differs) $reviews[$runId][] = "Payout #{$line->id}: manual, legacy or posted amount differs from the current formula; saved payment kept.";
                    continue;
                }
                $savedCompensation = $line->compensation_snapshot['effective'] ?? null;
                if ($savedCompensation !== null && $savedCompensation != $member->effectiveCompensation()['effective']) {
                    if ($differs) $reviews[$runId][] = "Payout #{$line->id}: compensation settings changed; saved payment kept until review.";
                    continue;
                }
                if (! $line->automaticInputChanged('show_formula', $inputHash)) {
                    if ($differs) $reviews[$runId][] = "Payout #{$line->id}: formula differs but source data did not change; review saved compensation.";
                    continue;
                }
                $line->fill($candidate);
                $line->saveAutomaticCalculation('show_formula', $inputHash);
                $updated++;
            }
        }
        return ['updated' => $updated, 'reviews' => $reviews];
    }

    /**
     * Whether this person carries the revenue share on the show.
     *
     * Prefer the pivot's actual is_primary flag. Shows that predate that
     * flag (or where detectStreamers() never set one) have no streamer
     * flagged primary at all — fall back to treating the first attached
     * streamer as primary so solo-streamer shows and older data keep
     * computing exactly as before.
     */
    private function isPrimaryOnShow(\Illuminate\Support\Collection $streamers, Streamer $streamer, int $index): bool
    {
        $hasExplicitPrimary = $streamers->contains(fn (Streamer $s) => (bool) ($s->pivot->is_primary ?? false));

        return $hasExplicitPrimary
            ? (bool) ($streamer->pivot->is_primary ?? false)
            : $index === 0;
    }

    /**
     * The pay calculateForShow() works out for each person on a show, without
     * reading or writing a single payout — the Payroll Simulator's engine.
     *
     * It runs the same computeStreamerPayout() a pay run does, so a what-if
     * cannot drift from real payroll. The show, its report and its people
     * may be in-memory copies carrying edited values (see
     * App\Services\PayrollSimulation); nothing here saves them. Unlike
     * calculateForShow(), pay already locked on a finalized run is worked
     * out afresh rather than read back, since the question is what the
     * calculation gives for these inputs.
     *
     * Expects show.streamers (with pivot), show.streamerLogEntry and
     * show.channel loaded.
     *
     * @return array<int, array{streamer: Streamer, is_primary: bool, lines: array<int, array<string, mixed>>, total: float, error: ?string}>
     */
    public function previewForShow(Show $show): array
    {
        $streamers = $show->streamers->values();
        $rows = [];

        foreach ($streamers as $index => $streamer) {
            $isPrimary = $this->isPrimaryOnShow($streamers, $streamer, $index);

            try {
                $result = $this->computeStreamerPayout($streamer, $show, $streamers->count(), $isPrimary);
            } catch (\Throwable $e) {
                $rows[] = ['streamer' => $streamer, 'is_primary' => $isPrimary, 'lines' => [], 'total' => 0.0, 'error' => $e->getMessage()];
                continue;
            }

            $splits = [];
            foreach (self::SPLIT_LINES as $type => $key) {
                if ($result[$key] ?? null) {
                    $splits[] = $result[$key] + ['payout_type' => $type];
                }
                unset($result[$key]);
            }
            $lines = [$result, ...$splits];

            $rows[] = [
                'streamer' => $streamer,
                'is_primary' => $isPrimary,
                'lines' => $lines,
                'total' => round((float) collect($lines)->sum('calculated_payout'), 2),
                'error' => null,
            ];
        }

        return $rows;
    }

    /**
     * What a report's streamer is owed for that one show, for display.
     *
     * Pay already on a run is read back as it stands (draft, finalized or
     * paid); otherwise it is worked out with the same calculation the run
     * uses, without saving anything. Wages split onto their own line are
     * included, so this is the whole show.
     *
     * Expects show.streamers, show.channel and streamer loaded.
     *
     * @return array{amount:float, state:string, notes:string}|null  state: estimate|draft|final|paid
     */
    public function payForReport(StreamerLogEntry $entry, ?\Illuminate\Support\Collection $payouts = null): ?array
    {
        $show = $entry->show;
        $streamer = $entry->streamer;
        if (! $show || ! $streamer) {
            return null;
        }
        $show->setRelation('streamerLogEntry', $entry);

        return $this->payForShow($show, $streamer, $payouts);
    }

    /**
     * One streamer's pay for one show: read back from the pay run when it is
     * on one (draft, final or paid), otherwise worked out with the run's own
     * calculation without saving anything. Null while a share-based pay is
     * waiting on Whatnot's earnings.
     *
     * Expects show.streamers and show.channel loaded (and show.streamerLogEntry when there is one).
     *
     * @return array{amount:float, state:string, notes:string}|null  state: estimate|draft|final|paid
     */
    public function payForShow(Show $show, Streamer $streamer, ?\Illuminate\Support\Collection $payouts = null): ?array
    {
        $payouts ??= Payout::where('show_id', $show->id)->where('streamer_id', $streamer->id)->get();
        // A draft line that is not on a pay run (worked out when the show was
        // first calculated, or left behind by a deleted draft run) is only a
        // stale estimate: work the pay out fresh rather than report it as
        // "saved in a draft pay run".
        $batchIds = $payouts->pluck('weekly_payout_batch_id')->filter()->unique();
        $liveBatchIds = $batchIds->isEmpty() ? collect() : WeeklyPayoutBatch::whereKey($batchIds->all())->pluck('id');
        $payouts = $payouts->reject(fn (Payout $p) => $p->status === 'draft'
            && ! $liveBatchIds->contains($p->weekly_payout_batch_id))->values();
        if ($payouts->isNotEmpty()) {
            $state = $payouts->every(fn (Payout $p) => $p->status === 'paid') ? 'paid'
                : ($payouts->every(fn (Payout $p) => $p->status === 'draft') ? 'draft' : 'final');

            // If an open shared-arrangement draft has not prepared its weekly
            // wages yet, the saved share is not an authoritative estimate.
            // The report may display a provisional read-only calculation,
            // without overriding any posted corrections or closed pay.
            if ($state === 'draft' && $streamer->payout_type === 'shift_share'
                && $payouts->every(fn ($line) => (float) $line->loan_repayment_deducted === 0.0 && (float) $line->ledger_charges_deducted === 0.0)) {
                $members = $show->streamers;
                $index = $members->search(fn ($member) => (int) $member->id === (int) $streamer->id);
                if ($index !== false) {
                    try {
                        app(SharedWeeklyBurden::class)->amountFor($show, $streamer, $this->isPrimaryOnShow($members, $streamer, $index) || $members->count() <= 1);
                    } catch (\App\Exceptions\WeeklyWagesNotPrepared) {
                        $runs = WeeklyPayoutBatch::whereKey($batchIds->all())->get();
                        if ($runs->isNotEmpty() && $runs->every(fn ($run) => $this->allowsAutomaticFinancialRefresh($run))) {
                            return $this->estimatePayForShow($show, $streamer);
                        }
                    } catch (\Throwable) {
                        // An existing draft remains recorded pay if its current
                        // arrangement configuration needs separate review.
                    }
                }
            }
            $amount = round((float) $payouts->sum('calculated_payout'), 2);
            if ($state === 'draft' && $amount === 0.0 && ! $this->hasFinancialInputsForPay($show, $streamer)) return null;
            return [
                'amount' => $amount,
                'state' => $state,
                'notes' => $payouts->pluck('calculation_notes')->filter()->implode(' · '),
            ];
        }

        return $this->estimatePayForShow($show, $streamer);
    }

    private function estimatePayForShow(Show $show, Streamer $streamer): ?array
    {
        if (! $this->hasFinancialInputsForPay($show, $streamer)) return null;
        $streamers = $show->streamers;
        $hasPrimary = $streamers->contains(fn (Streamer $s) => (bool) ($s->pivot->is_primary ?? false));
        $member = $streamers->firstWhere('id', $streamer->id);
        $isPrimary = $hasPrimary ? (bool) ($member?->pivot->is_primary ?? false) : $streamers->first()?->id === $streamer->id;

        try {
            $result = $this->computeStreamerPayout($streamer, $show, max(1, $streamers->count()), $isPrimary, readOnlyEstimate: true);
        } catch (\Throwable) {
            return null;
        }

        $splits = collect(self::SPLIT_LINES)->map(fn ($key) => $result[$key] ?? null)->filter();

        $notes = trim(collect([$result['calculation_notes']])->merge($splits->pluck('calculation_notes'))->implode(' · '));
        return [
            'amount' => round((float) $result['calculated_payout'] + (float) $splits->sum('calculated_payout'), 2),
            'state' => 'estimate',
            'notes' => $notes,
            'provisional' => str_contains($notes, 'PROVISIONAL:'),
        ];
    }

    /** A safe explanation when a requested report pay preview is unavailable. */
    public function estimateWaitReason(Show $show, Streamer $streamer, StreamerLogEntry $report): string
    {
        if (! $this->hasFinancialInputsForPay($show, $streamer)) return 'Waiting for Whatnot financial data';
        if ($streamer->payout_type !== 'shift_share') return 'Pay calculation needs review';
        if ($report->product_cost === null) return 'Product cost needed for estimate';
        if ($show->hasPayrollDateConflict()) return 'Show date needs review';
        $members = $show->streamers;
        $index = $members->search(fn ($member) => (int) $member->id === (int) $streamer->id);
        if ($index === false) return 'Streamer assignment needs review';
        try {
            app(SharedWeeklyBurden::class)->amountForEstimate($show, $streamer,
                $this->isPrimaryOnShow($members, $streamer, $index) || $members->count() <= 1);
        } catch (\App\Exceptions\WeeklyWagesNotPrepared $e) {
            // These are explicit, user-facing validation messages, not raw
            // database errors or internal diagnostics.
            return $e->getMessage();
        } catch (\Throwable) {
            return 'Shared weekly wage setup needs review';
        }
        return 'Pay calculation needs review';
    }

    /** Historical correction drafts must use their dedicated posting workflow. */
    public function allowsAutomaticFinancialRefresh(WeeklyPayoutBatch $run): bool
    {
        return $run->status === 'draft'
            && ! $this->preservedPostingDraft($run)
            && ! $run->payouts()->where(fn ($q) => $q->where('loan_repayment_deducted', '!=', 0)
                ->orWhere('ledger_charges_deducted', '!=', 0))->exists();
    }

    /** Is the revenue input for this member's existing compensation formula recorded? */
    public function hasFinancialInputsForPay(Show $show, Streamer $streamer): bool
    {
        return match ($streamer->payout_type) {
            'profit_share', 'hybrid', 'shift_share' => ProfitShareFormula::earningsForShow($show) !== null,
            'sales_split' => $streamer->sales_split_basis === 'gross' ? $show->observedFinancialAmount('gross_revenue') !== null : ProfitShareFormula::earningsForShow($show) !== null,
            'custom_formula' => (! preg_match('/\b(?:gross_revenue)\b/i', (string) $streamer->custom_payout_formula) || $show->observedFinancialAmount('gross_revenue') !== null)
                && (! preg_match('/\b(?:whatnot_net|streamer_share_net)\b/i', (string) $streamer->custom_payout_formula) || ProfitShareFormula::earningsForShow($show) !== null),
            default => true,
        };
    }

    private function computeStreamerPayout(Streamer $streamer, Show $show, int $streamerCount, bool $isPrimary = false, bool $readOnlyEstimate = false): array
    {
        $netRevenue    = $show->observedFinancialAmount('whatnot_net') ?? (float) ($show->completed_earnings ?? 0);
        $grossRevenue  = (float) $show->gross_revenue;
        $tips          = $this->showTips($show);
        // On a collab show, the primary streamer keeps the full revenue share
        // for profit-share-based calculations (profit_share, hybrid's profit
        // component, custom_formula's streamer_share_net) — splitting with
        // collaborators is handled manually outside the system, not by
        // dividing it automatically. Non-primary streamers' other payout
        // components (hourly, PWE/labels, package, flat rate) are unaffected,
        // since none of those read $streamerShare.
        $streamerShare = ($isPrimary || $streamerCount <= 1) ? $netRevenue : 0.0;
        $tipShare      = $streamerCount > 0 ? round($tips / $streamerCount, 2) : 0;
        // Give any sub-cent rounding remainder to the primary streamer (e.g. $10 ÷ 3 = $3.33×3 = $9.99; primary gets $3.34)
        if ($isPrimary && $streamerCount > 1 && $tips > 0) {
            $tipShare = round($tips - round($tips / $streamerCount, 2) * ($streamerCount - 1), 2);
        }

        $calculatedPayout = 0;
        $calculationNotes = '';

        $pweCount   = 0;
        $labelCount = 0;
        $burdenRateApplied = null;

        // A show has exactly one report — streamer_log_entries.show_id is
        // unique — so on a collab both people's payouts read the same product
        // cost and hours. That is the schema's decision, not this method's.
        $logEntry = $show->relationLoaded('streamerLogEntry')
            ? $show->getRelation('streamerLogEntry')
            : $show->streamerLogEntry()->first();

        // Hours Worked, never the show's length on Whatnot: the report's
        // figure, else the time this person clocked against the show. With
        // neither, the hours are missing — no hourly pay, and the pay run's
        // sign-off names the show.
        $workedHours = $this->workedHours($streamer, $show, $logEntry);
        $hours = $workedHours ?? 0.0;
        $hoursMissingNote = $workedHours === null ? ' · Hours missing' : '';

        $share = null;
        $shiftWages = null;

        switch ($streamer->payout_type) {
            case 'profit_share':
                $share            = $this->profitShareWorking($show, $streamer, $logEntry, $hours, $isPrimary || $streamerCount <= 1);
                $calculatedPayout = $share['earnings'];
                $notPrimaryNote   = $streamerCount > 1 && ! $isPrimary
                    ? ' — non-primary on collab show, revenue share goes to the primary streamer; split manually outside VortexOps'
                    : '';

                $calculationNotes = $share['note'] . $notPrimaryNote . $hoursMissingNote;

                if ($streamer->include_tips) {
                    $calculatedPayout = round($calculatedPayout + $tipShare, 2);
                    $calculationNotes .= " + \${$tipShare} tips";
                }
                break;

            case 'sales_split':
                // Estill Distribution's arrangement: the business keeps a set
                // share of what the streamer's show earned and the streamer
                // gets the rest. Like profit share, on a collab the primary
                // streamer carries the split.
                $basisKey  = $streamer->sales_split_basis === 'gross' ? 'gross' : 'net';
                $basis     = ($isPrimary || $streamerCount <= 1) ? ($basisKey === 'gross' ? $grossRevenue : $netRevenue) : 0.0;
                // A special show can set its own %, overriding the streamer's.
                $showCut   = $show->house_cut_override;
                $houseCut  = min(100.0, max(0.0, (float) ($showCut ?? $streamer->house_cut_percentage ?? 0)));
                $calculatedPayout = round($basis * (100 - $houseCut) / 100, 2);
                $basisLabel = $basisKey === 'gross' ? 'gross sales' : ($show->observedFinancialAmount('whatnot_net') !== null ? 'estimated net earnings' : 'net earnings');
                $calculationNotes = 'Sales split: $' . number_format($basis, 2) . " {$basisLabel} − {$houseCut}% kept by the business"
                    . ($showCut !== null ? ' (this show\'s %)' : '');
                if ($streamerCount > 1 && ! $isPrimary) {
                    $calculationNotes .= ' — non-primary on collab show, the split goes to the primary streamer';
                }
                if ($streamer->include_tips) {
                    $calculatedPayout = round($calculatedPayout + $tipShare, 2);
                    $calculationNotes .= " + \${$tipShare} tips";
                }
                $share = ['columns' => ['net_revenue_basis' => $basis]];
                break;

            case 'shift_share':
                // Estill Distribution's hourly streamers: paid for their hours,
                // for each shipment (envelopes and packages at their own
                // rates), and a share of what is left of the show once those,
                // the product and any burden are paid for:
                //   (net sales − product cost − burden − hourly − shipment pay) × share %
                //
                // Hours and shipments are wages, on a line of their own; this
                // line is the profit share. An all-pay run pays both (Estill,
                // weekly); separate wage and profit-share runs can pay them on
                // different schedules, as VCX does.
                $shift = $this->shiftShareWorking($show, $streamer, $logEntry, $hours, $isPrimary || $streamerCount <= 1, $readOnlyEstimate);
                $calculatedPayout = $shift['columns']['share'];
                $calculationNotes = $shift['note'] . $hoursMissingNote;
                $shiftWages = $shift['columns']['hourly_pay'] + $shift['columns']['shipment_pay'] > 0 ? [
                    'calculated_payout' => round($shift['columns']['hourly_pay'] + $shift['columns']['shipment_pay'], 2),
                    'hours_worked' => $hours,
                    'pwe_count' => $shift['pwe'],
                    'label_count' => $shift['packages'],
                    'calculation_notes' => 'Hourly and shipments for this show: $' . number_format($shift['columns']['hourly_pay'], 2) . ' hourly + $'
                        . number_format($shift['columns']['shipment_pay'], 2) . ' shipments. The profit share is its own line.',
                ] : null;
                $pweCount = $shift['pwe'];
                $labelCount = $shift['packages'];
                if ($streamer->include_tips) {
                    $calculatedPayout = round($calculatedPayout + $tipShare, 2);
                    $calculationNotes .= " + \${$tipShare} tips";
                }
                $share = ['columns' => $shift['columns']];
                break;

            case 'package':
                $calculatedPayout = (float) $streamer->package_rate;
                $calculationNotes = "Package rate \${$streamer->package_rate}";
                if ($streamer->include_tips) {
                    $calculatedPayout += $tipShare;
                    $calculationNotes .= " + \${$tipShare} tips";
                }
                break;

            case 'hourly':
                $calculatedPayout = round((float) $streamer->hourly_rate * $hours, 2);
                $calculationNotes = "Hourly rate \${$streamer->hourly_rate}/hr × {$hours}hrs worked" . $hoursMissingNote;
                if ($streamer->include_tips) {
                    $calculatedPayout = round($calculatedPayout + $tipShare, 2);
                    $calculationNotes .= " + tips ($" . number_format($tipShare, 2) . ")";
                }
                break;

            case 'flat_rate':
                if ($streamer->package_rate === null) {
                    throw new \RuntimeException("Streamer #{$streamer->id} ({$streamer->name}) has payout_type=flat_rate but package_rate is not set.");
                }
                $calculatedPayout = (float) $streamer->package_rate;
                $calculationNotes = "Flat rate \${$calculatedPayout}";
                if ($streamer->include_tips) {
                    $calculatedPayout = round($calculatedPayout + $tipShare, 2);
                    $calculationNotes .= " + tips ($" . number_format($tipShare, 2) . ")";
                }
                break;

            case 'pwe_labels':
                // Per-package (PWE) + per-label model, with optional hourly component.
                // Never treat units sold as either shipment category. Missing counts
                // remain incomplete until fulfillment records the actual split.
                $counts = $this->confirmedShipmentSplit($show, $logEntry);
                $countsAreActual = $counts !== null;
                $pweCount = $counts['pwe'] ?? (int) ($logEntry?->pwe_count ?? 0);
                $labelCount = $counts['labels'] ?? (int) ($logEntry?->label_count ?? 0);
                $pweEarned    = round((float) ($streamer->pwe_rate ?? 0) * $pweCount, 2);
                $labelEarned  = round((float) ($streamer->label_rate ?? 0) * $labelCount, 2);
                $hourlyEarned = $hours > 0 ? round((float) ($streamer->hourly_rate ?? 0) * $hours, 2) : 0;
                $calculatedPayout = $pweEarned + $labelEarned + $hourlyEarned;
                $calculationNotes = "\${$streamer->pwe_rate}/PWE × {$pweCount} + \${$streamer->label_rate}/label × {$labelCount}";
                if (! $countsAreActual) {
                    $calculationNotes .= ' (incomplete fulfillment counts — missing categories excluded pending review)';
                } elseif (! empty($counts['assumed'])) {
                    $calculationNotes .= " ({$counts['assumed']} with no known shipping service counted as packages)";
                }
                if ($hourlyEarned > 0) {
                    $calculationNotes .= " + \${$streamer->hourly_rate}/hr × {$hours}hrs";
                } elseif ((float) ($streamer->hourly_rate ?? 0) > 0) {
                    $calculationNotes .= $hoursMissingNote;
                }
                if ($streamer->include_tips) {
                    $calculatedPayout += $tipShare;
                    $calculationNotes .= " + \${$tipShare} tips";
                }
                break;

            case 'hybrid':
                // Hourly base + tips share + profit share component, with optional burden rate.
                //
                // The profit component reads the same basis as a plain
                // profit_share payout. It used to be worked out off whatnot_net
                // while profit_share used the calculations sheet, so the same
                // words on two people's records paid two different formulas.
                $hourlyBase   = $hours > 0 ? round((float) ($streamer->hourly_rate ?? 0) * $hours, 2) : 0;
                $share        = $this->profitShareWorking($show, $streamer, $logEntry, $hours, $isPrimary || $streamerCount <= 1);
                $profitComp   = $share['earnings'];
                $base         = $hourlyBase + $profitComp + ($streamer->include_tips ? $tipShare : 0);

                if ($streamer->burden_rate_type && (float) ($streamer->burden_rate_value ?? 0) > 0) {
                    $burdenRateApplied = $streamer->burden_rate_type === 'percentage'
                        ? round($base * ((float) $streamer->burden_rate_value / 100), 4)
                        : (float) $streamer->burden_rate_value;
                    $base += $burdenRateApplied;
                }

                $calculatedPayout = round($base, 2);
                $calculationNotes = "Hybrid: \${$hourlyBase} hourly ({$hours}hrs){$hoursMissingNote} + {$streamer->payout_percentage}% profit (\${$profitComp})";
                if ($streamer->include_tips) {
                    $calculationNotes .= " + \${$tipShare} tips";
                }
                if ($burdenRateApplied) {
                    $calculationNotes .= " + \${$burdenRateApplied} burden";
                }
                break;

            case 'custom_formula':
                $formula = trim((string) $streamer->custom_payout_formula);
                $calculatedPayout = $formula !== ''
                    ? round(\App\Support\PayoutFormula::evaluate($formula, [
                        'gross_revenue'         => $grossRevenue,
                        'whatnot_net'           => $netRevenue,
                        'streamer_share_net'    => $streamerShare,
                        'product_cost'          => (float) ($logEntry?->product_cost ?? 0),
                        'shipments_count'       => (float) ($logEntry?->number_of_shipments ?? $show->shipments()->count()),
                        'pwe_count'             => (float) ($logEntry?->pwe_count ?? 0),
                        'label_count'           => (float) ($logEntry?->label_count ?? 0),
                        'units_sold'            => (float) $show->units_sold,
                        'show_duration_hours'   => $show->show_duration ? round($show->show_duration / 60, 2) : 0,
                        'show_duration_minutes' => (float) ($show->show_duration ?? 0),
                        'hours_worked'          => $hours,
                        'tips'                  => $tips,
                        'tip_share'             => $tipShare,
                        'payout_percentage'     => (float) ($streamer->payout_percentage ?? 0),
                        'package_rate'          => (float) ($streamer->package_rate ?? 0),
                        'hourly_rate'           => (float) ($streamer->hourly_rate ?? 0),
                        'pwe_rate'              => (float) ($streamer->pwe_rate ?? 0),
                        'label_rate'            => (float) ($streamer->label_rate ?? 0),
                    ]), 2)
                    : 0;
                $calculationNotes = "Custom formula: {$formula}";
                // If the formula explicitly references tips or tip_share, it owns that
                // component; never add it a second time. Otherwise the standard
                // include_tips setting adds the attributed show tip share.
                if ($streamer->include_tips && ! preg_match('/\\b(?:tips|tip_share)\\b/i', $formula)) {
                    $calculatedPayout = round($calculatedPayout + $tipShare, 2);
                    $calculationNotes .= " + tips ($" . number_format($tipShare, 2) . ")";
                }
                break;
        }

        // A business that pays tips monthly takes them off this line onto
        // their own, which only the monthly Tips run pays.
        $splitTips = null;
        $tipsIncluded = $streamer->include_tips ? $tipShare : 0;
        if ($tipsIncluded > 0 && $this->tipsPaidMonthly($streamer)) {
            $calculatedPayout = round($calculatedPayout - $tipsIncluded, 2);
            $calculationNotes .= " − \${$tipsIncluded} tips (paid monthly)";
            $splitTips = [
                'calculated_payout' => $tipsIncluded,
                'tips_included' => $tipsIncluded,
                'calculation_notes' => "Tips for this show: \${$tipsIncluded} (paid on the monthly tips run)",
            ];
            $tipsIncluded = 0;
        }

        // Owner fee — calculated against the gross payout before deduction.
        // A streamer's own fee override always wins; if they don't have one
        // set, fall back to the global default from Settings so the owner
        // doesn't have to configure the same fee on every streamer by hand.
        [$feeType, $feeValue, $feeDeductFromPayout] = $streamer->owner_fee_type
            ? [$streamer->owner_fee_type, (float) $streamer->owner_fee_value, $streamer->owner_fee_deduct_from_payout]
            : $this->defaultOwnerFee();

        $ownerFeeDeducted = 0;
        // Workbook arrangement's normal shift-share already accounts for the
        // weekly burden; the Vortex fee belongs to independent streams only.
        if (!($share['columns']['shared_weekly_burden'] ?? false) && $feeType && $feeValue > 0) {
            $ownerFeeDeducted = $feeType === 'percentage'
                ? round($calculatedPayout * ($feeValue / 100), 2)
                : $feeValue;

            if ($feeDeductFromPayout) {
                $calculatedPayout = max(0, round($calculatedPayout - $ownerFeeDeducted, 2));
                $calculationNotes .= " − \${$ownerFeeDeducted} owner fee";
            }
        }

        // In-house streamers are also paid by the hour. Added after the owner
        // fee, which is a cut of the streamer's share, not of their wages.
        // Hours are the ones the share was worked out from (the streamer's
        // report, falling back to the show's length).
        $hourlyPay = 0.0;
        $splitHourly = $shiftWages ?? null;
        $hourlyRate = $streamer->paidHourlyRate();
        if ($hourlyRate !== null) {
            $paidHours = (float) ($share['columns']['hours_worked'] ?? $hours);
            if ($paidHours > 0) {
                $hourlyPay = round($hourlyRate * $paidHours, 2);
                if (\App\Support\PayRunSchedules::kindOfType($streamer->payout_type) === 'share') {
                    // Profit share is paid on its own schedule; the hours go
                    // on the wage run as their own line.
                    $splitHourly = [
                        'calculated_payout' => $hourlyPay,
                        'hours_worked' => $paidHours,
                        'calculation_notes' => "Hourly for this show: \${$hourlyRate}/hr × {$paidHours}hrs (separate wage line)",
                    ];
                } else {
                    $calculatedPayout = round($calculatedPayout + $hourlyPay, 2);
                    $calculationNotes .= " + \${$hourlyPay} hourly (\${$hourlyRate}/hr × {$paidHours}hrs)";
                }
            } elseif ($workedHours === null) {
                $calculationNotes .= ' · Hours missing — no hourly pay';
            }
        }

        return [
            'payout_type'          => $streamer->payout_type,
            'gross_show_revenue'   => $grossRevenue,
            // The inputs the share was worked out from, so the payout can show
            // its working without anybody reopening the report to re-do it.
            'product_cost'         => $share['columns']['product_cost']      ?? null,
            'hours_worked'         => $workedHours === null ? null : ($share['columns']['hours_worked'] ?? ($hourlyPay > 0 ? $paidHours : $workedHours)),
            'shipments_count'      => $share['columns']['shipments_count']   ?? null,
            'burden_amount'        => $share['columns']['burden_amount']     ?? null,
            'net_revenue_basis'    => $share['columns']['net_revenue_basis'] ?? null,
            'owner_fee_deducted'   => $ownerFeeDeducted,
            'tips_included'        => $tipsIncluded,
            'pwe_count'            => $pweCount > 0 || $logEntry?->pwe_count !== null ? $pweCount : null,
            'label_count'          => $labelCount > 0 || $logEntry?->label_count !== null ? $labelCount : null,
            'burden_rate_applied'  => $burdenRateApplied,
            'calculated_payout'    => $calculatedPayout,
            'calculation_notes'    => $calculationNotes,
            'routing_bank_label'   => $this->resolveRoutingLabel($streamer, $show),
            'status'               => 'draft',
            'split_hourly'         => $splitHourly,
            'split_tips'           => $splitTips,
        ];
    }

    /**
     * The global owner-fee fallback, set once in Settings instead of on every
     * streamer. Returns [type, value, deductFromPayout]; type is null when no
     * default is configured.
     *
     * @return array{0: ?string, 1: float, 2: bool}
     */
    /**
     * A profit-share payout, worked out the way the calculations sheet does.
     *
     * Until this existed the payout engine paid `whatnot_net × percentage` —
     * Whatnot's own net, with no product cost and no burden — while every
     * streamer filled in a sheet that subtracts both. The two disagreed by
     * about 15% on the show the formula was lifted from, and payroll corrected
     * it by hand every week.
     *
     * The inputs come from the streamer's own show report, because that is
     * where a person actually establishes what a show cost and how long it
     * ran. Hours fall back to the show's recorded length and shipments to its
     * shipment list, which is what the report pre-fills them from anyway.
     *
     * @param  bool  $countsTowardShare  False for a non-primary streamer on a
     *                                   collab show — the revenue share goes to
     *                                   the primary and is split outside here.
     * @return array{earnings:float,note:string,columns:array<string,float|int|null>}
     */
    private function profitShareWorking(
        Show $show,
        Streamer $streamer,
        ?StreamerLogEntry $logEntry,
        float $hours,
        bool $countsTowardShare,
    ): array {
        $percentage = (float) ($streamer->payout_percentage ?? 0);

        if (! $countsTowardShare) {
            return [
                'earnings' => 0.0,
                'note'     => "Profit share {$percentage}% of \$0.00",
                'columns'  => [],
            ];
        }

        // One formula, the sheet's, whatever the report does or does not say.
        // There was a second path here that valued an unreported show off
        // whatnot_net instead — safer-looking, but it meant two shows in the
        // same pay run could be worked out different ways with nothing on the
        // screen to say which was which.
        //
        // A blank cell on the sheet is a zero, so a missing product cost is a
        // zero here too. That reads as a show whose stock cost nothing, which
        // is exactly what an unreported show looks like until somebody files
        // it — and the sign-off gate names it before the run can be finalised.
        $productCost = (float) ($logEntry?->product_cost ?? 0);
        $hoursWorked = $hours;
        $shipments   = $logEntry?->number_of_shipments !== null
            ? (int) $logEntry->number_of_shipments
            : (array_key_exists('shipments_count', $show->getAttributes())
                ? (int) $show->shipments_count // preloaded with withCount() by list pages
                : (int) $show->shipments()->count());

        $working = ProfitShareFormula::forShow(
            grossRevenue: \App\Support\ProfitShareFormula::earningsForShow($show) ?? 0.0,
            productCost:  $productCost,
            hours:        $hoursWorked,
            shipments:    $shipments,
            percentage:   $percentage,
        );

        return [
            'earnings' => $working['earnings'],
            'note'     => ProfitShareFormula::explain($working)
                . ($logEntry ? '' : ' No show report filed, so product cost counted as $0.00.'),
            'columns'  => [
                'product_cost'      => $working['product_cost'],
                'hours_worked'      => $working['hours'],
                'shipments_count'   => (int) $working['shipments'],
                'burden_amount'     => $working['burden'],
                'net_revenue_basis' => $working['net_revenue'],
            ],
        ];
    }

    /**
     * A show's tips for pay: the show's own figure (from Whatnot) or the
     * tips approved to it in the ledger, whichever is larger. The two are the
     * same money seen twice, so they are never added together; the ledger is
     * often the only place a tip was recorded at all.
     */
    public function showTips(Show $show): float
    {
        $own = round((float) $show->tips, 2);
        if (! $show->getKey()) return $own;
        $ledger = round((float) \Illuminate\Support\Facades\DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as le', 'le.id', '=', 'a.whatnot_ledger_entry_id')
            ->where('a.show_id', $show->getKey())->where('a.status', 'approved')
            ->where(fn ($q) => $q->where('a.category', 'tips')->orWhereRaw('LOWER(TRIM(le.transaction_type)) IN (?, ?)', ['tip', 'tips']))
            ->sum('le.amount'), 2);

        return max($own, $ledger);
    }

    /** @var array<int, bool> business id => pays tips monthly, for this request */
    private array $tipsMonthlyMemo = [];

    /** Whether this person's business pays tips on a monthly run of their own. */
    public function tipsPaidMonthly(Streamer $streamer): bool
    {
        $businessId = (int) $streamer->getRawOriginal('business_id');
        if ($businessId === 0) {
            return false;
        }

        return $this->tipsMonthlyMemo[$businessId] ??= (bool) \App\Models\Business::whereKey($businessId)->value('tips_monthly');
    }

    /**
     * Hourly + shipments + profit share, worked out in full.
     *
     * Shipments are split into envelopes (PWE) and packages (labels), each at
     * its own rate. Counts come from the show report; with no split entered,
     * every shipment counts as a package and the note says so.
     *
     * The burden is the person's flat $ per show, or a % of net sales.
     * The share is never negative: a show that does not cover its costs pays
     * the hours and shipments only, and the note says the share was $0.
     *
     * @return array{earnings:float,note:string,pwe:int,packages:int,columns:array<string,float|int|null>}
     */
    public function shiftShareWorking(Show $show, Streamer $streamer, ?StreamerLogEntry $logEntry, float $hours, bool $countsTowardShare, bool $readOnlyEstimate = false): array
    {
        $rate = (float) ($streamer->hourly_rate ?? 0);
        $pweRate = (float) ($streamer->pwe_rate ?? 0);
        $packageRate = (float) ($streamer->label_rate ?? 0);
        $pct = (float) ($streamer->payout_percentage ?? 0);

        $counts = $this->confirmedShipmentSplit($show, $logEntry);
        $split = $counts !== null;
        $pwe = $counts['pwe'] ?? 0;
        $packages = $counts['labels'] ?? 0;

        $hourly = round($rate * $hours, 2);
        $shipping = round($pwe * $pweRate + $packages * $packageRate, 2);
        $netSales = round($show->observedFinancialAmount('whatnot_net') ?? (float) ($show->completed_earnings ?? 0), 2);
        $recordedCost = $logEntry?->product_cost;
        if ($recordedCost === null && $countsTowardShare) {
            $inventory = $show->profitAndLoss();
            if ($inventory['cogs_recorded'] ?? false) {
                $recordedCost = $inventory['cogs'];
            }
        }
        $productCost = round((float) ($recordedCost ?? 0), 2);
        $burdenValue = (float) ($streamer->burden_rate_value ?? 0);
        $burdenService = app(SharedWeeklyBurden::class);
        $decision = $readOnlyEstimate ? $burdenService->amountForEstimate($show, $streamer, $countsTowardShare)
            : ['amount' => $burdenService->amountFor($show, $streamer, $countsTowardShare), 'provisional' => false];
        $weeklyBurden = $decision['amount'];
        if ($weeklyBurden !== null) {
            $earnings = ProfitShareFormula::earningsForShow($show);
            if ($earnings === null || $logEntry?->product_cost === null) {
                throw new \RuntimeException('Shared weekly burden requires imported earnings and a recorded show product cost.');
            }
            $netSales = round($earnings, 2);
        }
        $burden = $weeklyBurden ?? ($burdenValue > 0
            ? round($streamer->burden_rate_type === 'percentage' ? $netSales * $burdenValue / 100 : $burdenValue, 2)
            : 0.0);

        $left = round($netSales - $productCost - $burden - $hourly - $shipping, 2);
        $share = $countsTowardShare ? max(0.0, round($left * $pct / 100, 2)) : 0.0;

        $money = fn (float $v) => '$' . number_format($v, 2);
        $note = "Hourly {$money($rate)}/hr × {$hours}hrs = {$money($hourly)}"
            . " + shipments {$pwe} envelopes × {$money($pweRate)} + {$packages} packages × {$money($packageRate)} = {$money($shipping)}"
            . ($split ? (! empty($counts['assumed']) ? " ({$counts['assumed']} with no known shipping service counted as packages)" : '') : ' (PROVISIONAL: shipment split unknown; shipment compensation excluded pending confirmation)')
            . ". Share: ({$money($netSales)} net − {$money($productCost)} product"
            . ($burden > 0 ? " − {$money($burden)} burden" : '')
            . " − {$money($hourly)} hourly − {$money($shipping)} shipments) = {$money($left)} × {$pct}% = {$money($share)}"
            . (! $countsTowardShare ? ' (non-primary on a collab show — the share goes to the primary)' : '')
            . ($countsTowardShare && $left < 0 ? ' (show did not cover its costs, so no share)' : '')
            . ($recordedCost !== null ? '' : '. PROVISIONAL: product cost missing; $0.00 placeholder is not confirmed cost')
            . ($weeklyBurden !== null && $show->completed_earnings === null ? '. PROVISIONAL: Whatnot completed earnings are not yet recorded' : '')
            . ($decision['provisional'] ? '. PROVISIONAL: projected shared weekly burden; final amount depends on weekly wage preparation' : '');

        return [
            'earnings' => round($hourly + $shipping + $share, 2), // the whole show; paid as a wage line + a share line
            'note' => $note,
            'pwe' => $split ? $pwe : null,
            'packages' => $split ? $packages : null,
            'columns' => [
                'product_cost' => $productCost,
                'hours_worked' => $hours,
                'shipments_count' => $pwe + $packages,
                'burden_amount' => $burden,
                'shared_weekly_burden' => $weeklyBurden !== null,
                'net_revenue_basis' => $left,
                'hourly_pay' => $hourly,
                'shipment_pay' => $shipping,
                'share' => $share,
            ],
        ];
    }

    /**
     * The Hours Worked payroll pays for one person on one show, or null when
     * there are none: the report's figure (as an admin settled it, if they
     * did), else the time this person clocked against the show.
     */
    public function confirmedShipmentSplit(Show $show, ?StreamerLogEntry $report): ?array
    {
        // Fully classified, deduplicated Whatnot shipments take precedence
        // over manually entered totals.
        $imported = $this->importedShipmentSplit($show);
        if ($imported !== null) return $imported;

        $total = $report?->number_of_shipments;
        if ($report?->pwe_count !== null && $report?->label_count !== null) {
            $pwe = (int) $report->pwe_count;
            $labels = (int) $report->label_count;
            if ($pwe >= 0 && $labels >= 0 && ($total === null || $pwe + $labels === (int) $total)) {
                return ['pwe' => $pwe, 'labels' => $labels];
            }
        }

        // No usable split on the report, but the show has shipments: count
        // them rather than paying for none. Ones whose service can't be told
        // apart count as packages, and the pay note says how many.
        return $this->shipmentCounts($show, false);
    }

    /** Imported counts for reconciliation, independent of report totals; null unless every shipment's service is known. */
    public function importedShipmentSplit(Show $show): ?array
    {
        return $this->shipmentCounts($show, true);
    }

    /** Envelope (PWE) or package (label) for a Whatnot shipping service, null when it can't be told. */
    public static function classifyShippingService(?string $service): ?string
    {
        $s = ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $service))) . ' ';
        if (trim($s) === '' || trim($s) === 'unknown') return null;
        if (preg_match('/ (priority|ground|express|parcel|package|packages|media|ups|fedex|dhl) /', $s)) return 'labels';
        if (preg_match('/ (letter|letters|envelope|envelopes|pwe|flat|flats|stamp|stamped) /', $s)) return 'pwe';
        if (preg_match('/ (label|box|standard|mail|usps) /', $s)) return 'labels';

        return null;
    }

    /**
     * One count per distinct shipment on the show. Strict: null unless every
     * shipment's service is recognised. Otherwise unrecognised ones count as
     * packages and 'assumed' says how many; null only with no shipments.
     *
     * @return array{pwe:int,labels:int,assumed?:int}|null
     */
    private function shipmentCounts(Show $show, bool $strict): ?array
    {
        if (! $show->id) return null;
        $rows = $show->shipments()->get();

        $orders = \App\Models\WhatnotShowOrder::where('show_id', $show->id)
            ->whereNotNull('whatnot_shipment_id')
            ->get(['whatnot_shipment_id', 'shipping_service'])
            ->groupBy(fn ($order) => (string) $order->whatnot_shipment_id);
        if ($rows->isEmpty() && ($strict || $orders->isEmpty())) return null;

        $services = [];
        foreach ($rows as $row) {
            $id = (string) (data_get($row->raw_payload, 'shipment_id')
                ?? data_get($row->raw_payload, 'whatnot_shipment_id') ?? '');
            if ($id === '') {
                if ($strict) return null;
                $id = 'row:' . $row->id;
            }
            $services[$id] = array_merge($services[$id] ?? [], [data_get($row->raw_payload, 'shipping_service')]);
        }
        foreach ($orders as $id => $group) {
            if ($strict && ! isset($services[$id])) return null;
            $services[$id] = array_merge($services[$id] ?? [], $group->pluck('shipping_service')->all());
        }

        $pwe = $labels = $assumed = 0;
        foreach ($services as $list) {
            $types = collect($list)->map(fn ($v) => self::classifyShippingService($v))->filter()->unique()->values();
            if ($types->count() > 1) {
                if ($strict) return null;
                $labels++; // conflicting services: the package rate
            } elseif ($types->isEmpty()) {
                if ($strict) return null;
                $labels++;
                $assumed++;
            } elseif ($types->first() === 'pwe') {
                $pwe++;
            } else {
                $labels++;
            }
        }

        return $assumed > 0 ? ['pwe' => $pwe, 'labels' => $labels, 'assumed' => $assumed] : ['pwe' => $pwe, 'labels' => $labels];
    }

    public function workedHours(Streamer $streamer, Show $show, ?StreamerLogEntry $logEntry): ?float
    {
        if ($logEntry?->hours_streamed !== null) {
            return round((float) $logEntry->hours_streamed, 2);
        }

        // Raw clock minutes are useful in the attendance review, but only
        // approved/payable minutes can become an hourly payroll fallback.
        $minutes = $streamer->user_id && $show->id
            ? (int) \App\Models\TimeEntry::where('show_id',$show->id)->where('user_id',$streamer->user_id)
                ->whereNotNull('clocked_out_at')->get()->sum(fn ($entry)=>$entry->payableMinutes())
            : 0;

        return $minutes > 0 ? round($minutes / 60, 2) : null;
    }

    private function defaultOwnerFee(): array
    {
        $type = Setting::get('default_owner_fee_type', '');

        if (! in_array($type, ['percentage', 'flat'], true)) {
            return [null, 0.0, false];
        }

        return [
            $type,
            (float) Setting::get('default_owner_fee_value', 0),
            (bool) Setting::get('default_owner_fee_deduct_from_payout', true),
        ];
    }

    private function resolveRoutingLabel(Streamer $streamer, Show $show): ?string
    {
        $rules = $streamer->channel_routing_rules;

        if (empty($rules) || ! is_array($rules)) {
            return null;
        }

        $channelName = $show->relationLoaded('channel')
            ? $show->channel?->name
            : $show->channel()->value('name');

        if (! $channelName) {
            return null;
        }

        foreach ($rules as $rule) {
            if (isset($rule['channel'], $rule['bank_label'])
                && strcasecmp((string) $rule['channel'], $channelName) === 0) {
                return (string) $rule['bank_label'];
            }
        }

        return null;
    }

    public function createWeeklyBatch(string $weekStart, ?int $businessId = null): WeeklyPayoutBatch
    {
        [$start, $end] = \App\Support\PaySchedule::periodFor($weekStart, $businessId);

        return DB::transaction(function () use ($start, $end, $businessId) {
            $batch = WeeklyPayoutBatch::create([
                'business_id' => $businessId,
                'week_start' => $start->toDateString(),
                'week_end'   => $end->toDateString(),
                'status'     => 'draft',
                'created_by' => Auth::id(),
            ]);

            Payout::whereNull('weekly_payout_batch_id')
                ->where('status', 'draft')
                ->whereHas('show', fn ($q) => $q->inPayrollPeriod($start, $end))
                ->when($businessId !== null, fn ($q) => $q->whereHas('streamer', fn ($s) => $s->where('business_id', $businessId)))
                ->update(['weekly_payout_batch_id' => $batch->id]);

            $batch->recalculateTotal();

            return $batch;
        });
    }

    /**
     * Create a manual pay run for specific streamers.
     *
     * For each streamer, existing draft show-based payouts in the date range are
     * attached first. If none exist, a $0 manual placeholder payout is created so
     * the amount can be set on the view page.
     *
     * @param array<int> $streamerIds
     */
    public function createManualBatch(string $weekStart, array $streamerIds, ?string $notes = null, ?int $businessId = null): WeeklyPayoutBatch
    {
        [$start, $end] = \App\Support\PaySchedule::periodFor($weekStart, $businessId);

        return DB::transaction(function () use ($start, $end, $streamerIds, $notes, $businessId) {
            $batch = WeeklyPayoutBatch::create([
                'business_id' => $businessId,
                'week_start' => $start->toDateString(),
                'week_end'   => $end->toDateString(),
                'status'     => 'draft',
                'notes'      => $notes,
                'created_by' => Auth::id(),
            ]);

            foreach ($streamerIds as $streamerId) {
                $attached = Payout::where('streamer_id', $streamerId)
                    ->whereNull('weekly_payout_batch_id')
                    ->where('status', 'draft')
                    ->whereHas('show', fn ($q) => $q->inPayrollPeriod($start, $end))
                    ->update(['weekly_payout_batch_id' => $batch->id]);

                if ($attached === 0) {
                    $streamer = Streamer::find($streamerId);
                    if ($streamer) {
                        Payout::create([
                            'streamer_id'            => $streamerId,
                            'weekly_payout_batch_id' => $batch->id,
                            'payout_type'            => $streamer->payout_type ?? 'flat_rate',
                            'calculated_payout'      => 0,
                            'gross_show_revenue'     => 0,
                            'owner_fee_deducted'     => 0,
                            'tips_included'          => 0,
                            'calculation_notes'      => 'Manual entry',
                            'status'                 => 'draft',
                        ]);
                    }
                }
            }

            $batch->recalculateTotal();
            return $batch;
        });
    }

    /**
     * Read-only dry run of what finalizing this batch will pay each streamer,
     * including the loan repayments that would be deducted — without mutating any
     * payout or loan. Mirrors applyLoanRepayments() exactly (deduction applies to
     * a streamer's first payout by id and is capped at that payout's amount) so
     * the preview matches what finalizing will actually do.
     *
     * @return array{rows: array<int, array{streamer: string, gross: float, loan: float, net: float}>, gross: float, loan: float, net: float}
     */
    public function previewFinalization(WeeklyPayoutBatch $batch): array
    {
        $payouts = $batch->payouts()->with('streamer.loans')->orderBy('id')->get();

        if ($this->preservedPostingDraft($batch)) {
            $rows = $payouts->groupBy('streamer_id')->map(function ($lines, $sid) {
                $loan = (float) $lines->sum('loan_repayment_deducted');
                $ledger = (float) $lines->sum('ledger_charges_deducted');
                $net = (float) $lines->sum('calculated_payout');
                return ['streamer_id' => $sid, 'streamer' => $lines->first()->streamer?->name ?? 'Unknown streamer',
                    'gross' => round($net + $loan + $ledger, 2), 'loan' => $loan, 'ledger' => $ledger, 'net' => $net];
            })->values();
            return ['rows' => $rows->all(), 'gross' => round($rows->sum('gross'), 2),
                'loan' => round($rows->sum('loan'), 2), 'ledger' => round($rows->sum('ledger'), 2),
                'net' => round($rows->sum('net'), 2), 'ledger_plan' => []];
        }

        $byStreamer = [];   // streamer_id => [streamer, gross, loan]
        $loanApplied = [];  // streamer_id => already computed loan deduction

        foreach ($payouts as $payout) {
            $sid = $payout->streamer_id;

            if (! isset($byStreamer[$sid])) {
                $byStreamer[$sid] = [
                    'streamer_id' => $sid,
                    'streamer' => $payout->streamer?->name ?? 'Unknown streamer',
                    'gross'    => 0.0,
                    'loan'     => 0.0,
                ];
            }

            $byStreamer[$sid]['gross'] += (float) $payout->calculated_payout;

            // Loan repayment is realised against the first payout only (id order),
            // capped at that payout's amount — same as applyLoanRepayments().
            if (! isset($loanApplied[$sid])) {
                $totalDeducted = 0.0;
                foreach ($this->loanRepaymentPlan($batch, $payout, ($payout->streamer?->loans ?? collect())->where('status', 'active')) as $entry) {
                    $totalDeducted += $entry['amount'];
                }
                $realised = min($totalDeducted, max(0, (float) $payout->calculated_payout));
                $byStreamer[$sid]['loan'] = round($realised, 2);
                $loanApplied[$sid] = true;
            }
        }

        // Ledger chargebacks come off what is left after loans, never past zero.
        $charges = app(PayRunLedgerChargeService::class);
        $ledgerPlan = $charges->appliesTo($batch) ? $charges->plan($charges->rows($batch),
            array_map(fn ($row) => max(0, round($row['gross'] - $row['loan'], 2)), $byStreamer)) : [];

        $rows = [];
        $gross = $loan = $ledger = $net = 0.0;

        foreach ($byStreamer as $sid => $row) {
            $rowLedger = (float) ($ledgerPlan[$sid]['total'] ?? 0);
            $rowNet = max(0, round($row['gross'] - $row['loan'] - $rowLedger, 2));
            $rows[] = [
                'streamer_id' => $row['streamer_id'],
                'streamer' => $row['streamer'],
                'gross'    => round($row['gross'], 2),
                'loan'     => $row['loan'],
                'ledger'   => $rowLedger,
                'net'      => $rowNet,
            ];
            $gross  += $row['gross'];
            $loan   += $row['loan'];
            $ledger += $rowLedger;
            $net    += $rowNet;
        }

        usort($rows, fn ($a, $b) => strcmp($a['streamer'], $b['streamer']));

        return [
            'rows'  => $rows,
            'gross' => round($gross, 2),
            'loan'  => round($loan, 2),
            'ledger' => round($ledger, 2),
            'ledger_plan' => $ledgerPlan,
            'net'   => round($net, 2),
        ];
    }

    /**
     * What is not signed off yet in the shows this pay run covers.
     *
     * Finalizing approves every payout in the batch and moves the money into
     * each streamer's balance, and it cannot be undone — so it is the last
     * point at which an unapproved report can still be looked at. It used to
     * check only that the batch was a draft, which meant a week could be
     * signed off and paid while its reports were still being argued about.
     *
     * A list rather than a refusal, because whoever runs payroll has to be
     * able to close a week a streamer never filed for. finalizeBatch() blocks
     * on it unless it is told to go ahead anyway.
     *
     * @return array<int,string>
     */
    public function signOffProblems(WeeklyPayoutBatch $batch): array
    {
        return array_map(fn (array $problem) => $problem[1], $this->signOffProblemsByShow($batch));
    }

    /**
     * signOffProblems() with the show each one belongs to (null for the pay
     * run as a whole), so the pay run can group them by show even when two
     * shows share a title.
     *
     * @return list<array{0: ?int, 1: string}>
     */
    public function signOffProblemsByShow(WeeklyPayoutBatch $batch): array
    {
        $showIds = $batch->payouts()->whereNotNull('show_id')->where(fn ($q) => $q->whereNull('payout_type')->orWhere('payout_type', '!=', FulfillmentShipmentPayroll::TYPE))->pluck('show_id')->unique();
        $entries = StreamerLogEntry::query()
            ->whereIn('show_id', $showIds)
            ->with(['show', 'streamer'])
            ->get();

        $problems = array_map(fn ($warning) => [null, $warning], app(FulfillmentShipmentPayroll::class)->sync($batch, true));

        foreach ($showIds->diff($entries->pluck('show_id')) as $showId) {
            $show = Show::with('streamers')->find($showId);
            if ($show && !(bool)$show->is_operational) continue;
            $state = $show ? app(ShowWorkflowService::class)->stateFor($show) : null;
            $needsCost = $batch->payouts()->where('show_id',$showId)->whereIn('payout_type',['profit_share','hybrid','shift_share'])->exists();
            // The operational workflow already recognizes remote and explicitly
            // report-exempt members. Do not invent a second report requirement.
            if (!$needsCost && $show && in_array($state['key'] ?? null,['payroll_ready','payroll','paid'],true) && empty($state['blockers'])) continue;
            $title = $show?->title ?? "Show #{$showId}";
            $problems[] = [(int) $showId, "{$title} — ".($needsCost ? 'no show report was ever filed; confirmed product costs require a show report.' : 'no show report was ever filed.')];
        }

        foreach ($entries as $entry) {
            if ($entry->show && app(ShowWorkflowService::class)->mayIgnoreDraftReport($entry->show)
                && !$batch->payouts()->where('show_id',$entry->show_id)->whereIn('payout_type',['profit_share','hybrid','shift_share','custom_formula','hourly','show_hours'])->exists()) {
                continue;
            }
            $title = $entry->show?->title ?? "Show #{$entry->show_id}";

            if ($entry->hasPendingRevisionRequest()) {
                $problems[] = [(int) $entry->show_id, "{$title} — the streamer has asked to reopen this report."];
                continue;
            }

            if ($entry->status !== 'admin_approved') {
                $problems[] = [(int) $entry->show_id, "{$title} — the report is "
                    . (StreamerLogEntry::statusLabels()[$entry->status] ?? $entry->status)
                    . ', not approved.'];
                continue;
            }

            if ($entry->needsFulfillmentReview()) {
                $problems[] = [(int) $entry->show_id, "{$title} — still waiting on fulfillment review."];
            }
        }

        // Shipment categories are independent; an explicit zero is valid.
        foreach ($batch->payouts()->whereIn('payout_type', ['pwe_labels', 'shift_share'])->whereNotNull('show_id')->get() as $line) {
            $entry = $entries->first(fn ($entry) => (int) $entry->show_id === (int) $line->show_id
                && (int) $entry->streamer_id === (int) $line->streamer_id);
            $show = $entry?->show ?? Show::find($line->show_id);
            if ($show && $this->confirmedShipmentSplit($show, $entry) !== null) continue;
            $title = $entry?->show?->title ?? "Show #{$line->show_id}";
            $problems[] = [(int) $line->show_id, "{$title} — PWE and label counts must both be confirmed (zero is valid). Review fulfillment and recalculate payroll."];
        }

        // Hours Worked an admin has not settled: missing, clock and report disagree, or unusual report hours.
        $time = app(TimeTrackingService::class);
        foreach ($time->showHoursIssues(null, $showIds->all()) as $issue) {
            $title = $issue['entry']->show?->title ?? "Show #{$issue['entry']->show_id}";
            $problems[] = [(int) $issue['entry']->show_id, "{$title} — Hours Worked: " . TimeTrackingService::issueLabel($issue['kind']) . ($issue['reason'] ? " ({$issue['reason']})" : '') . '. Settle it on Time & Attendance.'];
        }

        // Clocked time someone edited, added by hand, or left open is not paid until reviewed.
        $userIds = Streamer::whereIn('id', $batch->payouts()->pluck('streamer_id')->unique())->pluck('user_id')->filter();
        $flagged = \App\Models\TimeEntry::needsReview()->whereIn('user_id', $userIds)
            ->whereBetween('clocked_in_at', [$batch->week_start->copy()->startOfDay(), $batch->week_end->copy()->endOfDay()])
            ->count();
        if ($flagged > 0) {
            $problems[] = [null, "{$flagged} time " . \Illuminate\Support\Str::plural('entry', $flagged) . ' in this period ' . ($flagged === 1 ? 'waits' : 'wait') . ' for review on Time & Attendance.'];
        }

        return $problems;
    }

    public function finalizeBatch(WeeklyPayoutBatch $batch, bool $force = false): void
    {
        $problems = $this->signOffProblems($batch);

        if ($problems !== [] && ! $force) {
            throw new \RuntimeException(
                'This pay run is not signed off yet: ' . implode(' ', $problems),
            );
        }

        DB::transaction(function () use ($batch, $problems, $force) {
            $locked = WeeklyPayoutBatch::lockForUpdate()->findOrFail($batch->id);
            if ($locked->status !== 'draft') {
                throw new \RuntimeException('Only draft batches can be finalized.');
            }

            // Fulfillment compensation integrity is not a report sign-off override.
            $fulfillmentWarnings = app(FulfillmentShipmentPayroll::class)->sync($locked, true);
            if ($fulfillmentWarnings !== []) throw new \RuntimeException(implode(' ', $fulfillmentWarnings));

            // Date integrity is not a report sign-off override.
            $shows = Show::whereIn('id', $locked->payouts()->whereNotNull('show_id')->pluck('show_id'))->get();
            foreach ($shows as $show) {
                if ($show->hasPayrollDateConflict()) {
                    throw new \RuntimeException('Resolve Whatnot show date conflict for show #'.$show->id.' before finalizing payroll.');
                }
                if ($locked->kind === null && ($show->payrollDate() < $locked->week_start->toDateString()
                    || $show->payrollDate() > $locked->week_end->toDateString())) {
                    throw new \RuntimeException('Show #'.$show->id.' belongs to a different payroll period.');
                }
            }

            // A shared weekly charge cannot be altered behind the draft preview.
            app(SharedWeeklyBurden::class)->validate($locked);
            $preserved = $this->preservedPostingDraft($locked);

            // Refresh linked marketplace amounts under the same run lock before closing.
            $marketplaceWarnings = app(MarketplacePayroll::class)->sync($locked);
            if ($marketplaceWarnings !== []) throw new \RuntimeException(implode(' ', $marketplaceWarnings));
            $locked->recalculateTotal();

            // Recorded on the batch rather than only in the activity log: a
            // week closed over open reports is the one somebody asks about
            // months later, and the answer should be on the pay run itself.
            if ($problems !== [] && $force) {
                $batch->notes = trim(($batch->notes ? $batch->notes . "\n" : '')
                    . 'Finalized with ' . count($problems) . ' report(s) not signed off: '
                    . implode(' ', $problems));
            }

            // Lock each configured recipient while enforcing the monthly cap at finalization.
            $addbacks = $locked->payouts()->where('calculation_notes', 'like', '%[BURDEN_ADDBACK:%')->get();
            foreach ($addbacks as $adjustment) {
                if (!preg_match('/\[BURDEN_ADDBACK:(\d+):(\d{4}-\d{2})\]/', (string) $adjustment->calculation_notes, $match)) continue;
                $streamer = Streamer::query()->lockForUpdate()->findOrFail((int) $match[1]);
                $config = json_decode((string) \App\Models\Setting::get('payroll_addback_streamer_' . $streamer->id), true) ?: [];
                $limit = max(1, (int) ($config['max_per_month'] ?? 4));
                $marker = '[BURDEN_ADDBACK:' . $streamer->id . ':' . $match[2] . ']';
                $prior = Payout::query()->where('streamer_id', $streamer->id)
                    ->where(function ($q) use ($marker, $streamer, $match) {
                        $q->where('calculation_notes', 'like', '%' . $marker . '%');
                        if ($streamer->name === 'Ty Ramirez') $q->orWhere('calculation_notes', 'like', '%[TY_BURDEN_ADDBACK:' . $match[2] . ']%');
                    })->whereHas('batch', fn ($q) => $q->where('status', '!=', 'draft'))->count();
                if ($prior >= $limit) throw new \RuntimeException($streamer->name . ' already reached the monthly burden add-back limit for ' . $match[2] . '.');
            }

            // Monthly add-backs are manually selected per run. Serialize Ty's
            // finalizations so two draft runs cannot both become a fifth payment.
            $ty = Streamer::query()->where('name', 'Ty Ramirez')->lockForUpdate()->first();
            if ($ty) {
                $adjustments = $locked->payouts()->where('streamer_id', $ty->id)
                    ->where('calculation_notes', 'like', '%[TY_BURDEN_ADDBACK:%')->get();
                foreach ($adjustments as $adjustment) {
                    if (preg_match('/\[TY_BURDEN_ADDBACK:(\d{4}-\d{2})\]/', (string) $adjustment->calculation_notes, $match)) {
                        $prior = Payout::query()->where('streamer_id', $ty->id)
                            ->where('calculation_notes', 'like', '%[TY_BURDEN_ADDBACK:' . $match[1] . ']%')
                            ->whereHas('batch', fn ($q) => $q->where('status', '!=', 'draft'))->count();
                        if ($prior >= 4) {
                            throw new \RuntimeException('Ty Ramirez already has four finalized burden payments for ' . $match[1] . '. Remove this draft adjustment before finalizing.');
                        }
                    }
                }
            }

            if ($preserved) {
                $current = $locked->payouts()->lockForUpdate()->get();
                $baseline = collect(data_get($preserved->properties, 'lines', []))->keyBy('id');
                if ($baseline->isEmpty() || $baseline->keys()->diff($current->pluck('id'))->isNotEmpty()) {
                    throw new \RuntimeException('Correction draft payout lines changed; restore the original lines before finalizing.');
                }
                foreach ($current as $line) {
                    $prior = $baseline->get($line->id);
                    if (! $prior) {
                        if ((float) $line->loan_repayment_deducted !== 0.0
                            || (float) $line->ledger_charges_deducted !== 0.0
                            || (float) $line->calculated_payout < 0
                            || ! $line->show_id
                            || ! $this->eligibleCorrectionAddition($line, $locked)
                            || ! $baseline->contains(fn ($original) => (int) $original['streamer_id'] === (int) $line->streamer_id)) {
                            throw new \RuntimeException('New correction draft lines must be verified show payouts without deductions.');
                        }
                        Streamer::query()->whereKey($line->streamer_id)->increment('total_earnings_due', round((float) $line->calculated_payout, 2));
                        continue;
                    }
                    if ((int) $prior['streamer_id'] !== (int) $line->streamer_id
                        || abs((float) $prior['loan_repayment_deducted'] - (float) $line->loan_repayment_deducted) > 0.001
                        || abs((float) $prior['ledger_charges_deducted'] - (float) $line->ledger_charges_deducted) > 0.001
                        || (float) $line->calculated_payout < 0) {
                        throw new \RuntimeException('Previously posted deductions must remain unchanged in a correction draft.');
                    }
                    $deductions = (float) $prior['loan_repayment_deducted'] + (float) $prior['ledger_charges_deducted'];
                    if ($line->show_id && $deductions > 0 && ! str_contains((string) $line->calculation_notes, '[Preserved deductions applied:')
                        && abs((float) $line->calculated_payout - (float) $prior['calculated_payout']) > 0.001) {
                        throw new \RuntimeException('Recalculate the correction draft before finalizing: preserved deductions must be applied to gross pay.');
                    }
                    Streamer::query()->whereKey($line->streamer_id)->increment('total_earnings_due',
                        round((float) $line->calculated_payout - (float) $prior['calculated_payout'], 2));
                }
                activity('pay_run')->causedBy(Auth::user())->performedOn($locked)
                    ->withProperties(['pay_run_id' => $locked->id])
                    ->log('Pay run correction draft finalized with preserved postings');
            } else {
                $this->applyLoanRepayments($locked);
                app(PayRunLedgerChargeService::class)->apply($locked);
            }

            $batch->recalculateTotal();
            $batch->update([
                'status'       => 'finalized',
                'finalized_by' => Auth::id(),
                'finalized_at' => now(),
            ]);

            $batch->payouts()->update(['status' => 'approved']);

            if (! $preserved) $this->updateStreamerBalances($batch);
            app(PayRunReport::class)->snapshot($batch, 'finalized');
        });
    }

    public function undoFinalization(WeeklyPayoutBatch $batch, string $reason): void
    {
        abort_unless($batch->canUndoFinalization(Auth::user()), 403);
        if (trim($reason) === '') {
            throw new \RuntimeException('Enter a reason for reopening this pay run.');
        }

        DB::transaction(function () use ($batch, $reason) {
            $run = WeeklyPayoutBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($run->status !== 'finalized') {
                throw new \RuntimeException('Only finalized pay runs awaiting ADP submission can be reopened.');
            }

            $lines = $run->payouts()->lockForUpdate()->get();
            $snapshots = \App\Models\PayRunReportSnapshot::query()->where('weekly_payout_batch_id', $run->id);
            if ($lines->contains(fn (Payout $line) => $line->status !== 'approved') || (clone $snapshots)->where('stage', 'paid')->exists()) {
                throw new \RuntimeException('This run has payment activity or inconsistent payout statuses.');
            }

            $loanPayments = \App\Models\StreamerLoanPayment::query()->where('source', 'payroll')
                ->where('note', 'like', 'Pay Run #'.$run->id.' · payout #%')->orderBy('id')->lockForUpdate()->get();
            $loanRestorations = [];
            $loanTotals = [];
            foreach ($loanPayments as $payment) {
                $loan = \App\Models\StreamerLoan::query()->lockForUpdate()->findOrFail($payment->streamer_loan_id);
                $audit = \Spatie\Activitylog\Models\Activity::query()
                    ->where('log_name', 'pay_run')->where('description', 'Payroll loan repayment posted')
                    ->where('subject_type', $loan->getMorphClass())->where('subject_id', $loan->id)
                    ->where('properties->payment_id', $payment->id)->latest('id')->first();
                $prior = data_get($audit?->properties, 'prior_loan_state');
                $postedState = data_get($audit?->properties, 'posted_loan_state');
                $line = $lines->firstWhere('id', data_get($audit?->properties, 'payout_id'));
                // Legacy payroll payments predate the posting audit. Reconstruct only
                // when the complete payment ledger and prior payroll periods agree.
                if (! $audit && preg_match('/^Pay Run #(\d+) · payout #(\d+)$/u', $payment->note, $match)
                    && (int) $match[1] === (int) $run->id) {
                    $line = $lines->firstWhere('id', (int) $match[2]);
                    $history = $loan->payments()->reorder('id')->lockForUpdate()->get();
                    $balance = round((float) $loan->original_amount - (float) $history->sum('amount'), 2);
                    $period = fn ($date) => $loan->repayment_frequency === 'monthly'
                        ? \Illuminate\Support\Carbon::parse($date)->startOfMonth()->toDateString()
                        : \Illuminate\Support\Carbon::parse($date)->startOfWeek(\Illuminate\Support\Carbon::MONDAY)->toDateString();
                    $previousPeriod = null;
                    $valid = $line && (int) $line->streamer_id === (int) $loan->streamer_id
                        && in_array($loan->repayment_frequency, ['weekly', 'monthly'], true)
                        && (float) $payment->amount > 0 && $balance >= 0
                        && abs($balance - (float) $loan->remaining_balance) < 0.001
                        && $loan->status === ($balance <= 0 ? 'paid_off' : 'active')
                        && $loan->last_repayment_period?->toDateString() === $period($run->week_end)
                        && (int) $history->last()?->id === (int) $payment->id
                        && ! isset($loanRestorations[$loan->id]);
                    foreach ($history->where('id', '<', $payment->id)->where('source', 'payroll') as $earlier) {
                        if (! preg_match('/^Pay Run #(\d+) · payout #(\d+)$/u', $earlier->note, $earlierMatch)) {
                            $valid = false;
                            break;
                        }
                        $earlierRun = WeeklyPayoutBatch::find((int) $earlierMatch[1]);
                        if (! $earlierRun || $earlierRun->status === 'draft' || $period($earlierRun->week_end) >= $period($run->week_end)) {
                            $valid = false;
                            break;
                        }
                        $earlierPeriod = $period($earlierRun->week_end);
                        $previousPeriod = max($previousPeriod ?? $earlierPeriod, $earlierPeriod);
                    }
                    if ($valid) {
                        $loanRestorations[$loan->id] = [$loan, $payment, [
                            'balance' => round($balance + (float) $payment->amount, 2),
                            'period' => $previousPeriod,
                            'status' => 'active',
                        ]];
                        $loanTotals[$line->id] = ($loanTotals[$line->id] ?? 0) + (float) $payment->amount;
                        continue;
                    }
                }
                if (! $prior || ! $postedState || ! $line
                    || (int) data_get($audit->properties, 'pay_run_id') !== (int) $run->id
                    || (int) $line->streamer_id !== (int) $loan->streamer_id
                    || abs((float) data_get($audit->properties, 'repayment') - (float) $payment->amount) > 0.001
                    || abs((float) $loan->remaining_balance - (float) $postedState['balance']) > 0.001
                    || $loan->last_repayment_period?->toDateString() !== $postedState['period']
                    || $loan->status !== $postedState['status']
                    || $loan->payments()->where('id', '>', $payment->id)->exists()
                    || isset($loanRestorations[$loan->id])) {
                    // A legacy posting may be irreversible without historical evidence.
                    // Preserve all financial postings and open a correction draft.
                    $this->openPreservedPostingDraft($run, $lines, $reason);
                    return;
                }
                $loanRestorations[$loan->id] = [$loan, $payment, $prior];
                $loanTotals[$line->id] = ($loanTotals[$line->id] ?? 0) + (float) $payment->amount;
            }
            foreach ($lines as $line) {
                if (abs((float) $line->loan_repayment_deducted - ($loanTotals[$line->id] ?? 0)) > 0.001) {
                    throw new \RuntimeException('Loan deductions do not reconcile for payout #'.$line->id.'.');
                }
            }

            $charges = \App\Models\PayRunLedgerCharge::query()
                ->where('weekly_payout_batch_id', $run->id)
                ->whereIn('status', ['deducted', 'carried'])->lockForUpdate()->get();
            if ($charges->isNotEmpty() && \App\Models\PayRunLedgerCharge::query()
                ->where('weekly_payout_batch_id', '!=', $run->id)
                ->whereIn('whatnot_ledger_entry_id', $charges->pluck('whatnot_ledger_entry_id'))
                ->whereIn('status', ['pending', 'deducted', 'removed', 'carried'])->exists()) {
                throw new \RuntimeException('A charge from this run is also recorded on another pay run. Reconcile that dependency first.');
            }
            // Match posted deductions to their charge records per person,
            // not merely the existence of any charge on the run.
            $posted = $charges->where('status', 'deducted')->groupBy('streamer_id');
            foreach ($lines->groupBy('streamer_id') as $streamerId => $streamerLines) {
                $expected = max(0, round((float) ($posted->get($streamerId)?->sum('deducted_amount') ?? 0), 2));
                $actual = round((float) $streamerLines->sum('ledger_charges_deducted'), 2);
                if (abs($expected - $actual) > 0.001) {
                    throw new \RuntimeException('Ledger deductions do not reconcile for streamer #'.$streamerId.'.');
                }
            }
            if ($posted->keys()->diff($lines->pluck('streamer_id'))->isNotEmpty()) {
                throw new \RuntimeException('Posted ledger charges have no matching payout recipient.');
            }

            foreach ($lines->groupBy('streamer_id')->sortKeys() as $streamerId => $streamerLines) {
                Streamer::query()->whereKey($streamerId)->decrement('total_earnings_due', $streamerLines->sum('calculated_payout'));
            }

            // The authorized reopening has passed all reconciliation checks.
            // Restore draft status atomically before adjusting financial fields.
            $previous = $run->only(['finalized_at', 'finalized_by', 'total_payout']);
            $run->update(['status' => 'draft', 'finalized_at' => null, 'finalized_by' => null]);
            $run->payouts()->update(['status' => 'draft']);
            $lines = $run->payouts()->lockForUpdate()->get();

            // Preserve the selected charge amounts, edits and waiver reasons.
            // Restore gross pay before the next finalization applies them again.
            foreach ($lines as $line) {
                $deducted = (float) $line->ledger_charges_deducted;
                if ($deducted === 0.0) continue;
                $suffix = ' − $'.number_format($deducted, 2).' ledger chargebacks';
                $notes = (string) $line->calculation_notes;
                $run->payouts()->whereKey($line->id)->update([
                    'calculated_payout' => round((float) $line->calculated_payout + $deducted, 2),
                    'ledger_charges_deducted' => 0,
                    'calculation_notes' => str_ends_with($notes, $suffix) ? substr($notes, 0, -strlen($suffix)) : $notes,
                ]);
            }
            foreach ($charges as $charge) {
                $charge->update(['status' => 'pending', 'deducted_amount' => 0]);
            }

            $lines = $run->payouts()->lockForUpdate()->get();
            foreach ($loanRestorations as [$loan, $payment, $prior]) {
                activity('pay_run')->causedBy(Auth::user())->performedOn($loan)
                    ->withProperties(['pay_run_id' => $run->id, 'payment' => $payment->toArray(), 'restored_state' => $prior])
                    ->log('Payroll loan repayment reversed');
                $loan->update(['remaining_balance' => $prior['balance'], 'last_repayment_period' => $prior['period'], 'status' => $prior['status']]);
                $payment->delete();
            }
            foreach ($lines as $line) {
                $deducted = (float) $line->loan_repayment_deducted;
                if ($deducted === 0.0) continue;
                $notes = (string) $line->calculation_notes;
                $prefix = ' − $'.number_format($deducted, 2).' loan (';
                $position = strrpos($notes, $prefix);
                $run->payouts()->whereKey($line->id)->update([
                    'calculated_payout' => round((float) $line->calculated_payout + $deducted, 2),
                    'loan_repayment_deducted' => 0,
                    'calculation_notes' => $position !== false && str_ends_with($notes, ')') ? substr($notes, 0, $position) : $notes,
                ]);
            }

            $run->recalculateTotal();
            $snapshots->where('stage', 'finalized')->delete();

            activity('pay_run')->causedBy(Auth::user())->performedOn($run)
                ->withProperties(['reason' => trim($reason), 'previous' => $previous])
                ->log('Pay run finalization undone');
        });
    }

    // Called only after a fresh gross calculation, never on an already-net amount.
    /** Targeted repair of the December 2026 correction draft; no historical backfill. */
    public function repairDecemberShowPeriods(): void
    {
        DB::transaction(function () {
            $runs = WeeklyPayoutBatch::whereIn('id', [73, 81, 84])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $runs->get(84);
            $event = $source ? $this->preservedPostingDraft($source) : null;
            if ($runs->count() !== 3 || ! $event || $runs->contains(fn ($run) => $run->status !== 'draft' || $run->kind !== null || (int) $run->business_id !== 2)
                || $this->preservedPostingDraft($runs->get(73)) || $this->preservedPostingDraft($runs->get(81))) {
                throw new \RuntimeException('Expected three compatible draft runs and original posting evidence.');
            }
            $baseline = collect(data_get($event->properties, 'lines', []))->keyBy('id');
            $prior = $baseline->get(1766);
            if (! $prior || (int) $prior['streamer_id'] !== 8 || (float) $prior['calculated_payout'] !== 152.51
                || (float) $prior['loan_repayment_deducted'] !== 0.0 || (float) $prior['ledger_charges_deducted'] !== 0.0
                || $baseline->has(1758) || $baseline->has(1815)) {
                throw new \RuntimeException('Unexpected original posting baseline.');
            }
            $show = \App\Models\Show::lockForUpdate()->findOrFail(3337);
            $meta = $show->raw_import_payload;
            if ($show->payrollDate() !== '2026-12-09' || ($meta['_whatnot_api_state'] ?? null) !== 'ended'
                || ($meta['_whatnot_ended_at'] ?? null) !== '2026-11-11T13:08:52-06:00') {
                throw new \RuntimeException('Unexpected Whatnot event evidence.');
            }
            $show->show_date = '2026-11-11';
            $show->save();
            foreach ([1758 => [25055, 81, 'shift_share', 1011.89], 1815 => [25055, 81, 'show_hours', 93.50], 1766 => [3337, 73, 'shift_share', 152.51]] as $id => [$showId, $destination, $type, $amount]) {
                $line = Payout::lockForUpdate()->findOrFail($id);
                $target = $runs->get($destination);
                $date = $line->show?->payrollDate();
                if ((int) $line->weekly_payout_batch_id !== 84 || $line->status !== 'draft' || (int) $line->streamer_id !== 8
                    || (int) $line->show_id !== $showId || $line->payout_type !== $type || (float) $line->calculated_payout !== $amount
                    || (float) $line->loan_repayment_deducted !== 0.0 || (float) $line->ledger_charges_deducted !== 0.0
                    || ! $date || $date < $target->week_start->toDateString() || $date > $target->week_end->toDateString()
                    || Payout::where('show_id', $showId)->where('streamer_id', 8)->where('payout_type', $type)->where('id', '!=', $id)->exists()) {
                    throw new \RuntimeException('Unexpected payout state: '.$id);
                }
                $line->weekly_payout_batch_id = $destination;
                $line->save();
                activity('pay_run')->performedOn($line)->withProperties(['source_run_id' => 84, 'destination_run_id' => $destination, 'payroll_date' => $date])->log('Draft payout reassigned to canonical payroll period');
            }
            $streamer = Streamer::lockForUpdate()->findOrFail(8);
            if ((int) $streamer->business_id !== 2 || (float) $streamer->total_earnings_due - (float) $streamer->total_earnings_paid < 152.51) {
                throw new \RuntimeException('Insufficient outstanding earnings for posting reversal.');
            }
            $streamer->decrement('total_earnings_due', 152.51);
            activity('pay_run')->performedOn($source)->withProperties([
                'pay_run_id' => 84, 'reason' => 'Correct verified show periods; reverse posting 1766 before destination finalization',
                'previous_baseline_id' => $event->id, 'reversed_earnings' => 152.51,
                'lines' => $baseline->forget(1766)->values()->all(),
            ])->log('Pay run correction draft opened with preserved postings');
            foreach ($runs as $run) $run->recalculateTotal();
        });
    }

    public function reassignDraftShiftShare(int $payoutId, int $sourceId, int $destinationId): void
    {
        DB::transaction(function () use ($payoutId, $sourceId, $destinationId) {
            $runs = WeeklyPayoutBatch::whereIn('id', [$sourceId, $destinationId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $runs->get($sourceId);
            $destination = $runs->get($destinationId);
            $line = Payout::lockForUpdate()->findOrFail($payoutId);
            $date = $line->show?->payrollDate();
            if (! $source || ! $destination || $sourceId === $destinationId
                || $source->status !== 'draft' || $destination->status !== 'draft'
                || $source->kind !== null || $destination->kind !== null
                || ! $source->business_id || $source->business_id !== $destination->business_id
                || (int) $line->streamer?->business_id !== (int) $source->business_id
                || (int) $line->weekly_payout_batch_id !== $sourceId || $line->status !== 'draft'
                || $line->payout_type !== 'shift_share' || ! $date
                || ($date >= $source->week_start->toDateString() && $date <= $source->week_end->toDateString())
                || $date < $destination->week_start->toDateString() || $date > $destination->week_end->toDateString()
                || (float) $line->loan_repayment_deducted !== 0.0 || (float) $line->ledger_charges_deducted !== 0.0
                || (float) $line->calculated_payout < 0 || $this->preservedPostingDraft($source)
                || Payout::where('show_id', $line->show_id)->where('streamer_id', $line->streamer_id)
                    ->where('payout_type', 'shift_share')->where('id', '!=', $line->id)->exists()) {
                throw new \RuntimeException('Draft payout reassignment failed safety checks.');
            }
            // Never move a line with evidence of a prior preserved posting.
            if (\Spatie\Activitylog\Models\Activity::query()->where('log_name', 'pay_run')
                ->where('description', 'Pay run correction draft opened with preserved postings')
                ->get()->contains(fn ($event) => collect(data_get($event->properties, 'lines', []))->contains('id', $line->id))) {
                throw new \RuntimeException('Payout has prior posting evidence.');
            }
            $baseline = collect(data_get($this->preservedPostingDraft($destination)?->properties, 'lines', []));
            if ($this->preservedPostingDraft($destination) && ! $baseline->contains(fn ($prior) => (int) $prior['streamer_id'] === (int) $line->streamer_id)) {
                throw new \RuntimeException('Streamer is absent from destination posting baseline.');
            }
            $line->weekly_payout_batch_id = $destinationId;
            $line->save();
            activity('pay_run')->performedOn($line)->withProperties([
                'source_run_id' => $sourceId, 'destination_run_id' => $destinationId, 'payroll_date' => $date,
            ])->log('Draft payout reassigned to canonical payroll period');
            $source->recalculateTotal();
            $destination->recalculateTotal();
        });
    }

    private function eligibleCorrectionAddition(Payout $line, WeeklyPayoutBatch $batch): bool
    {
        if (! $line->show_id || (float) $line->loan_repayment_deducted !== 0.0
            || (float) $line->ledger_charges_deducted !== 0.0
            || (float) $line->calculated_payout < 0) return false;

        if (in_array($line->payout_type, array_keys(self::SPLIT_LINES), true)) return true;

        // Newly discovered sales-split shows may join a correction only when
        // no previous posting evidence exists and their ownership is unambiguous.
        if ($line->payout_type === 'sales_split') {
            $show = $line->show;
            $date = $show?->payrollDate();
            if (! $line->exists || $line->status !== 'draft' || $batch->kind !== null
                || $batch->status !== 'draft' || ! $batch->business_id
                || (int) $line->weekly_payout_batch_id !== (int) $batch->id
                || (int) $line->streamer?->business_id !== (int) $batch->business_id
                || ! $date || $show->hasPayrollDateConflict()
                || $date < $batch->week_start->toDateString() || $date > $batch->week_end->toDateString()
                || ! $show->streamers()->whereKey($line->streamer_id)->exists()
                || Payout::where('show_id', $line->show_id)->where('streamer_id', $line->streamer_id)
                    ->whereNotIn('payout_type', array_keys(self::SPLIT_LINES))->where('id', '!=', $line->id)->exists()) return false;
            $events = \Spatie\Activitylog\Models\Activity::query()->where('log_name', 'pay_run')
                ->where('description', 'Pay run correction draft opened with preserved postings')->cursor();
            foreach ($events as $event) {
                if (collect(data_get($event->properties, 'lines', []))->contains(fn ($prior) => (int) $prior['id'] === (int) $line->id)) return false;
            }
            return true;
        }

        // A transferred main line must be explicitly audited by the repair workflow.
        if ($line->payout_type !== 'shift_share' || $batch->kind !== null
            || $batch->status !== 'draft' || ! $batch->business_id
            || (int) $line->streamer?->business_id !== (int) $batch->business_id) return false;
        $date = $line->show?->payrollDate();
        if (! $date || $date < $batch->week_start->toDateString()
            || $date > $batch->week_end->toDateString()) return false;
        return ! Payout::where('show_id', $line->show_id)->where('streamer_id', $line->streamer_id)
            ->where('payout_type', 'shift_share')->where('id', '!=', $line->id)->exists()
            && \Spatie\Activitylog\Models\Activity::query()
                ->where('log_name', 'pay_run')->where('description', 'Draft payout reassigned to canonical payroll period')
                ->where('subject_type', $line->getMorphClass())->where('subject_id', $line->id)
                ->where('properties->destination_run_id', $batch->id)->exists();
    }

    private function retainCorrectionDeductions(Payout $line): void
    {
        if (! $line->exists || ! $line->weekly_payout_batch_id) return;
        $batch = $line->batch;
        if (! $batch || $batch->status !== 'draft' || ! $this->preservedPostingDraft($batch)) return;
        $baseline = collect(data_get($this->preservedPostingDraft($batch)->properties, 'lines', []))->firstWhere('id', $line->id);
        if (! $baseline) {
            if ($this->eligibleCorrectionAddition($line, $batch)) return;
            throw new \RuntimeException('Correction draft line has no posting baseline.');
        }
        $line->loan_repayment_deducted = $baseline['loan_repayment_deducted'];
        $line->ledger_charges_deducted = $baseline['ledger_charges_deducted'];
        $deductions = round((float) $line->loan_repayment_deducted + (float) $line->ledger_charges_deducted, 2);
        if ($deductions <= 0) return;
        $line->calculated_payout = round((float) $line->calculated_payout - $deductions, 2);
        $line->calculation_notes .= ' [Preserved deductions applied: $'.number_format($deductions, 2).']';
    }

    private function openPreservedPostingDraft(WeeklyPayoutBatch $run, $lines, string $reason): void
    {
        // Keep the finalized snapshot as the immutable posting baseline.
        // Do not change loan balances, ledger records or earnings due here.
        activity('pay_run')->causedBy(Auth::user())->performedOn($run)
            ->withProperties(['reason' => trim($reason), 'pay_run_id' => $run->id,
                'lines' => $lines->map(fn ($line) => $line->only(['id', 'streamer_id', 'calculated_payout', 'loan_repayment_deducted', 'ledger_charges_deducted']))->values()->all()])
            ->log('Pay run correction draft opened with preserved postings');
        $run->update(['status' => 'draft', 'finalized_at' => null, 'finalized_by' => null]);
        $run->payouts()->update(['status' => 'draft']);
    }

    private function preservedPostingDraft(WeeklyPayoutBatch $run): ?\Spatie\Activitylog\Models\Activity
    {
        $event = \Spatie\Activitylog\Models\Activity::query()
            ->where('log_name', 'pay_run')
            ->whereIn('description', ['Pay run correction draft opened with preserved postings', 'Pay run correction draft finalized with preserved postings'])
            ->where('subject_type', $run->getMorphClass())->where('subject_id', $run->id)->latest('id')->first();
        return $event?->description === 'Pay run correction draft opened with preserved postings' ? $event : null;
    }

    public function markBatchPaid(WeeklyPayoutBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $locked = WeeklyPayoutBatch::lockForUpdate()->findOrFail($batch->id);
            if ($locked->status === 'draft' && $this->preservedPostingDraft($locked)) {
                throw new \RuntimeException('Finalize the correction draft before marking it paid.');
            }
            if ($locked->status === 'paid') {
                return;
            }

            if (! in_array($locked->status, ['finalized', 'submitted_to_adp'], true)) {
                throw new \RuntimeException('Only finalized or submitted pay runs can be marked paid.');
            }

            $locked->update(['status' => 'paid']);
            $locked->payouts()->where('status', '!=', 'paid')->lockForUpdate()->get()
                ->each(function (Payout $payout) {
                    $payout->update(['status' => 'paid']);
                    Streamer::where('id', $payout->streamer_id)
                        ->increment('total_earnings_paid', (float) $payout->calculated_payout);
                });
            app(PayRunReport::class)->snapshot($locked, 'paid');
            $batch->refresh();
        });
    }

    /**
     * Increment each streamer's total_earnings_due by their finalized payout amount.
     * Call after payouts are approved so the running balance stays accurate.
     */
    private function updateStreamerBalances(WeeklyPayoutBatch $batch): void
    {
        $batch->payouts()
            ->where('status', 'approved')
            ->with('streamer')
            ->get()
            ->groupBy('streamer_id')
            ->each(function ($payouts, $streamerId) {
                $total = $payouts->sum('calculated_payout');
                \App\Models\Streamer::where('id', $streamerId)
                    ->increment('total_earnings_due', $total);
            });
    }

    /**
     * Call when a payout is marked as paid to keep total_earnings_paid in sync.
     */
    public function markPayoutPaid(\App\Models\Payout $payout): void
    {
        DB::transaction(function () use ($payout) {
            // Re-read under a lock and stop if it is already paid. This runs
            // off a button; a second press used to increment the streamer's
            // paid total again, and outstanding is (due − paid), so the second
            // press wrote off money that was never sent. markBatchPaid() has
            // always filtered on status for the same reason.
            $locked = \App\Models\Payout::lockForUpdate()->find($payout->getKey());

            if (! $locked || $locked->status === 'paid') {
                return;
            }

            $locked->update(['status' => 'paid']);

            \App\Models\Streamer::where('id', $locked->streamer_id)
                ->increment('total_earnings_paid', (float) $locked->calculated_payout);
        });
    }

    private function loanPeriodDue(\App\Models\StreamerLoan $loan, WeeklyPayoutBatch $batch): bool
    {
        $end=\Illuminate\Support\Carbon::parse($batch->week_end);
        $start=$loan->repayment_frequency==='monthly' ? $end->copy()->startOfMonth() : $end->copy()->startOfWeek(\Illuminate\Support\Carbon::MONDAY);
        return !$loan->last_repayment_period || $loan->last_repayment_period->toDateString() < $start->toDateString();
    }

    /**
     * Per-run amounts are independent of the regular loan schedule. Manual
     * amounts take priority over automatic deductions; both use the same
     * first-payout cap as before. Preview and finalization share this plan.
     */
    private function loanRepaymentPlan(WeeklyPayoutBatch $batch, Payout $payout, \Illuminate\Support\Collection $loans): array
    {
        $overrides = $batch->loan_deduction_overrides ?? [];
        $available = max(0, (float) $payout->calculated_payout);
        $plan = [];
        foreach ($loans->sortBy(fn ($loan) => [array_key_exists($loan->id, $overrides) ? 0 : 1, $loan->id]) as $loan) {
            $manual = array_key_exists($loan->id, $overrides);
            if (! $manual && (! $loan->deduct_from_payout || ! $this->loanPeriodDue($loan, $batch))) continue;
            $requested = $manual ? (float) $overrides[$loan->id]['amount'] : (float) $loan->weekly_repayment;
            $amount = max(0, round(min($requested, (float) $loan->remaining_balance, $available), 2));
            if ($amount <= 0) continue;
            $available = max(0, round($available - $amount, 2));
            $plan[] = ['loan' => $loan, 'amount' => $amount, 'manual' => $manual, 'reason' => $manual ? $overrides[$loan->id]['reason'] : null];
        }
        return $plan;
    }

    /** Save one person's draft-only overrides; blank amounts restore automatic mode. */
    public function saveLoanDeductionOverrides(WeeklyPayoutBatch $batch, int $streamerId, array $amounts, string $reason): void
    {
        DB::transaction(function () use ($batch, $streamerId, $amounts, $reason) {
            $run = WeeklyPayoutBatch::query()->lockForUpdate()->findOrFail($batch->id);
            abort_unless($run->status === 'draft', 403);
            $payout = $run->payouts()->where('streamer_id', $streamerId)->orderBy('id')->lockForUpdate()->firstOrFail();
            $loans = \App\Models\StreamerLoan::query()->where('streamer_id', $streamerId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reason = trim($reason);
            $fail = fn ($message) => throw \Illuminate\Validation\ValidationException::withMessages(['reason' => $message]);
            if ($reason === '' || mb_strlen($reason) > 500) $fail('Enter a reason of up to 500 characters.');
            $before = $run->loan_deduction_overrides ?? [];
            $after = $before;
            $total = 0;
            foreach ($amounts as $id => $value) {
                if (! $loans->has($id)) $fail('Choose an active loan belonging to this person.');
                if ($value === null || $value === '') { unset($after[$id]); continue; }
                if (! is_numeric($value) || (float) $value < 0 || (float) $value > (float) $loans[$id]->remaining_balance || round((float) $value, 2) != (float) $value) $fail('Use a valid amount up to the outstanding balance, with at most two decimal places.');
                $after[$id] = ['amount' => round((float) $value, 2), 'reason' => $reason];
            }
            foreach ($loans as $id => $loan) {
                if (isset($after[$id])) $total += (float) $after[$id]['amount'];
            }
            if (round($total, 2) > max(0, (float) $payout->calculated_payout)) $fail('Manual deductions exceed the available first payout for this person.');
            $run->forceFill(['loan_deduction_overrides' => $after])->save();
            activity('pay_run')->causedBy(auth()->user())->performedOn($run)
                ->withProperties(['streamer_id' => $streamerId, 'before' => $before, 'after' => $after, 'reason' => $reason])
                ->log('Draft loan deductions updated');
        });
        $batch->refresh();
    }

    private function applyLoanRepayments(WeeklyPayoutBatch $batch): void
    {
        $processedStreamers = [];

        $payouts = $batch->payouts()
            ->with('streamer.loans')
            ->orderBy('id')
            ->get();

        foreach ($payouts as $payout) {
            if (in_array($payout->streamer_id, $processedStreamers)) {
                continue;
            }

            $activeLoans = \App\Models\StreamerLoan::query()
                ->where('streamer_id',$payout->streamer_id)->where('status','active')->orderBy('id')->lockForUpdate()->get();

            // What is actually there to withhold. Repaying more than the
            // payout is not possible, and a balance written down by more than
            // was collected is debt the business quietly forgives.
            $available     = max(0.0, (float) $payout->calculated_payout);
            $totalDeducted = 0.0;
            $loanNotes     = [];

            foreach ($this->loanRepaymentPlan($batch, $payout, $activeLoans) as $entry) {
                $loan = $entry['loan'];
                $repayment = $entry['amount'];
                $periodEnd = \Illuminate\Support\Carbon::parse($batch->week_end);
                $periodStart = $loan->repayment_frequency === 'monthly'
                    ? $periodEnd->copy()->startOfMonth()
                    : $periodEnd->copy()->startOfWeek(\Illuminate\Support\Carbon::MONDAY);

                $newBalance = max(0, round((float) $loan->remaining_balance - $repayment, 2));

                $priorLoanState = [
                    'balance' => (string) $loan->remaining_balance,
                    'period' => $loan->last_repayment_period?->toDateString(),
                    'status' => $loan->status,
                ];

                $loan->update([
                    'remaining_balance' => $newBalance,
                    'last_repayment_period' => $this->loanPeriodDue($loan, $batch) ? $periodStart->toDateString() : $loan->last_repayment_period,
                    'status'            => $newBalance <= 0 ? 'paid_off' : 'active',
                ]);

                $payment = $loan->payments()->create([
                    'amount'=>$repayment,'payment_date'=>now()->toDateString(),
                    'source'=>'payroll','note'=>'Pay Run #'.$batch->id.' · payout #'.$payout->id.($entry['manual'] ? ' · Manual deduction: '.$entry['reason'] : ''),
                    'recorded_by'=>Auth::id(),
                ]);
                activity('pay_run')->causedBy(Auth::user())->performedOn($loan)
                    ->withProperties(['pay_run_id' => $batch->id, 'payout_id' => $payout->id,
                        'payment_id' => $payment->id,
                        'prior_loan_state' => $priorLoanState,
                        'posted_loan_state' => [
                            'balance' => (string) $loan->remaining_balance,
                            'period' => $loan->last_repayment_period?->toDateString(),
                            'status' => $loan->status,
                        ],
                        'repayment' => $repayment])
                    ->log('Payroll loan repayment posted');

                $available     -= $repayment;
                $totalDeducted += $repayment;
                $loanNotes[]    = '$' . number_format($repayment, 2) . ' ' . $loan->label;
            }

            if ($totalDeducted > 0) {
                $newPayout = max(0, round((float) $payout->calculated_payout - $totalDeducted, 2));
                $notes     = $payout->calculation_notes . ' − $' . number_format($totalDeducted, 2) . ' loan (' . implode(', ', $loanNotes) . ')';

                $payout->update([
                    'loan_repayment_deducted' => $totalDeducted,
                    'calculated_payout'       => $newPayout,
                    'calculation_notes'       => $notes,
                ]);
            }

            $processedStreamers[] = $payout->streamer_id;
        }
    }
}
