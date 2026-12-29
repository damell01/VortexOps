<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\WeeklyPayoutBatch;
use App\Support\InventoryRepurchaseTransfer;
use App\Support\ProfitShareFormula;
use App\Support\SharedWeeklyBurdenPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opt-in adapter for the existing shared inventory-repurchase arrangement.
 * The regular shift-share calculation continues to own wages, shipment pay,
 * profit share and tips; this service supplies just the weekly charge input
 * and one separately recorded positive personal-pay allowance.
 */
final class SharedWeeklyBurden
{
    public const ALLOWANCE = 'weekly_burden_allowance';
    private const ARRANGEMENT = 'inventory-repurchase';

    /**
     * Existing add-back settings remain dormant until an administrator actually
     * chooses an effective date for open payroll. One enabled recipient, shared group
     * membership, and a single payroll business are required.
     */
    private function policy(?int $businessId = null, ?int $memberId = null): ?array
    {
        $rawMembers = json_decode((string) Setting::query()->where('key', InventoryRepurchaseTransfer::IDS)->value('value'), true);
        $members = is_array($rawMembers) ? array_values(array_unique(array_filter(array_map('intval', $rawMembers)))) : [];
        if ($memberId !== null && !in_array($memberId, $members, true)) return null;
        if ($businessId !== null && !Streamer::whereIn('id', $members)->where('business_id', $businessId)->exists()) return null;
        if (!$members) return null;
        $active = [];
        foreach ($members as $id) {
            $config = json_decode((string) Setting::query()->where('key', 'payroll_addback_streamer_'.$id)->value('value'), true) ?: [];
            if (($config['enabled'] ?? false) && !empty($config['weekly_effective_from'])) {
                $active[$id] = $config;
            }
        }
        if (!$active) return null;
        if (count($active) !== 1) {
            throw new RuntimeException('Configure exactly one shared weekly burden allowance recipient.');
        }
        $recipientId = (int) array_key_first($active);
        $config = $active[$recipientId];
        $profiles = Streamer::whereIn('id', $members)->get();
        $businesses = $profiles->pluck('business_id')->unique();
        if ($profiles->count() !== count($members) || $businesses->count() !== 1 || !$businesses->first()) {
            throw new RuntimeException('Shared burden members must belong to one payroll business.');
        }

        return [
            'members' => $members, 'recipient' => $recipientId, 'business' => (int) $businesses->first(),
            'effective' => (string) $config['weekly_effective_from'],
            'amount' => (int) round((float) ($config['amount'] ?? 0) * 100),
            'max' => (int) ($config['max_per_month'] ?? 4),
            'cap' => (int) round((float) ($config['monthly_cap'] ?? 0) * 100),
            'offset' => (int) ($config['payday_offset_days'] ?? 2),
        ];
    }

    private function activeForRun(WeeklyPayoutBatch $run, ?array $policy): bool
    {
        return $policy !== null && $run->week_end->toDateString() >= $policy['effective']
            && ($run->business_id === null || (int) $run->business_id === $policy['business']);
    }

    /**
     * Called in the run's transaction BEFORE ordinary show calculation.
     * The stable settings row serializes all claims for this arrangement,
     * including overlapping wage/share run attempts. Unique period and
     * allowance identities are a second backstop.
     */
    public function prepare(WeeklyPayoutBatch $run): void
    {
        $policy = $this->policy($run->business_id);
        if (!$this->activeForRun($run, $policy)) return;
        $this->lockArrangement();
        $policy = $this->policy($run->business_id);
        if (!$this->activeForRun($run, $policy)) {
            throw new RuntimeException('Shared burden configuration changed; recalculate the pay run.');
        }
        // The weekly wages (or combined) run owns the allowance. Share/tips
        // runs consume the existing claim, never create another allowance.
        if (!in_array($run->kind, [null, 'wages'], true) || $run->week_start->toDateString() < $policy['effective']) return;
        if (!$this->hasArrangementActivity($run, $policy)) return;
        $this->assertSupportedRun($run, $policy);
        $claim = DB::table('shared_weekly_burdens')->where('weekly_payout_batch_id', $run->id)->first();
        if (!$claim && self::hasClosedPayrollForPeriod($policy['members'], $policy['business'], $run->week_start->toDateString(), $run->week_end->toDateString())) {
            throw new RuntimeException('This weekly period has finalized payroll. A new shared burden cannot be applied.');
        }
        $expected = $this->expected($run, $policy);
        if ($claim && Payout::where('show_id', $claim->show_id)->where('streamer_id', $claim->streamer_id)
            ->where('payout_type', 'shift_share')->whereHas('batch', fn ($q) => $q->where('status', '!=', 'draft'))->exists()
            && (!$expected || (int) $claim->amount_cents !== $expected['amount_cents'] || (int) $claim->show_id !== $expected['show_id']
                || (int) $claim->streamer_id !== $expected['streamer_id'] || (int) $claim->recipient_id !== $policy['recipient'])) {
            throw new RuntimeException('A finalized profit share references this weekly burden. Reconcile without changing historical pay.');
        }
        if ($expected === null) {
            if ($claim && $claim->allowance_payout_id) {
                DB::table('shared_weekly_burdens')->where('id', $claim->id)->update(['allowance_payout_id' => null]);
                $run->payouts()->whereKey($claim->allowance_payout_id)->where('status', 'draft')->delete();
            }
            if ($claim) DB::table('shared_weekly_burdens')->where('id', $claim->id)->delete();
            return;
        }
        if ($claim && $claim->period_start !== $expected['period_start']) {
            throw new RuntimeException('A draft burden claim has changed pay periods. Review before recalculating.');
        }
        $allowance = $claim ? $run->payouts()->whereKey($claim->allowance_payout_id)->first() : null;
        if ($allowance && ($allowance->status !== 'draft' || $allowance->payout_type !== self::ALLOWANCE)) {
            throw new RuntimeException('Existing weekly burden allowance is not an editable draft.');
        }
        if ($expected['amount_cents'] === 0) {
            if ($allowance) {
                DB::table('shared_weekly_burdens')->where('id', $claim->id)->update(['allowance_payout_id' => null]);
                $allowance->delete();
            }
            $allowance = null;
        } else {
            $allowance ??= new Payout;
            $allowance->fill([
            'weekly_payout_batch_id' => $run->id, 'streamer_id' => $policy['recipient'],
            'show_id' => null, 'payout_type' => self::ALLOWANCE,
            'calculated_payout' => $expected['amount_cents'] / 100,
            'gross_show_revenue' => 0, 'tips_included' => 0, 'owner_fee_deducted' => 0,
            'loan_repayment_deducted' => 0, 'ledger_charges_deducted' => 0,
            'calculation_notes' => 'Shared weekly burden allowance (separate personal payroll line)',
            'status' => 'draft',
            ])->save();
        }
        $values = [
            'arrangement_key' => self::ARRANGEMENT, 'period_start' => $expected['period_start'],
            'period_end' => $expected['period_end'], 'payday' => $expected['payday'],
            'show_id' => $expected['show_id'], 'streamer_id' => $expected['streamer_id'],
            'recipient_id' => $policy['recipient'], 'member_ids' => json_encode($policy['members']), 'amount_cents' => $expected['amount_cents'],
            'monthly_cap_cents' => $policy['cap'], 'monthly_max_weeks' => $policy['max'],
            'weekly_payout_batch_id' => $run->id, 'allowance_payout_id' => $allowance?->id,
            'updated_at' => now(),
        ];
        if ($claim) DB::table('shared_weekly_burdens')->where('id', $claim->id)->update($values);
        else DB::table('shared_weekly_burdens')->insert($values + ['created_at' => now()]);
    }

    private function hasArrangementActivity(WeeklyPayoutBatch $run, array $policy): bool
    {
        return DB::table('shared_weekly_burdens')->where('weekly_payout_batch_id', $run->id)->exists()
            || $run->payouts()->whereIn('streamer_id', $policy['members'])->exists()
            || Show::query()->where('is_operational', true)->where('status','!=','cancelled')
                ->inPayrollPeriod($run->week_start, $run->week_end)
                ->whereHas('streamers', fn ($q) => $q->whereIn('streamers.id', $policy['members'])->where('streamers.payout_type','shift_share'))
                ->whereHas('streamerLogEntry')->exists();
    }

    private function assertSupportedRun(WeeklyPayoutBatch $run, array $policy): void
    {
        if (!in_array($run->kind, [null, 'wages'], true) || $run->week_start->copy()->addDays(6)->toDateString() !== $run->week_end->toDateString()
            || (int) $run->business_id !== $policy['business']) {
            throw new RuntimeException('Shared weekly burden requires its business’s seven-day wages or combined payroll run.');
        }
    }

    /** A historical week cannot acquire a new allowance once payroll for it has closed. */
    public static function hasClosedPayrollForPeriod(array $members, int $businessId, string $start, string $end): bool
    {
        return WeeklyPayoutBatch::query()
            ->where('status', '!=', 'draft')
            ->whereDate('week_start', '<=', $end)->whereDate('week_end', '>=', $start)
            ->where(fn ($q) => $q->whereHas('payouts', fn ($pay) => $pay->whereIn('streamer_id', $members))
                ->orWhere(fn ($weekly) => $weekly->where(fn ($business) => $business->where('business_id', $businessId)->orWhereNull('business_id'))
                    ->where(fn ($kind) => $kind->whereNull('kind')->orWhere('kind', 'wages'))))
            ->exists()
            || Payout::query()->whereIn('streamer_id', $members)
                ->whereIn('status', ['approved', 'paid'])
                ->whereHas('show', fn ($show) => $show->inPayrollPeriod($start, $end))
                ->exists();
    }

    private function closedWithoutClaimForShow(Show $show, array $members, int $businessId): bool
    {
        [$start, $end] = \App\Support\PayRunSchedules::periodFor('wages', $show->payrollDate(), $businessId);
        return self::hasClosedPayrollForPeriod($members, $businessId, $start->toDateString(), $end->toDateString());
    }

    private function lockArrangement(): void
    {
        Setting::query()->where('key', InventoryRepurchaseTransfer::IDS)->lockForUpdate()->firstOrFail();
        Setting::flushMemo();
    }

    /** Build the complete month of potential weeks, using this run's actual anchor. */
    private function expected(WeeklyPayoutBatch $run, array $policy): ?array
    {
        $start = CarbonImmutable::parse($run->week_start->toDateString(), 'UTC');
        $payday = $start->addDays(6 + $policy['offset']);
        $monthStart = $payday->startOfMonth();
        $monthEnd = $payday->endOfMonth();
        $week = $start;
        while ($week->subDays(7)->addDays(6 + $policy['offset'])->gte($monthStart)) {
            $week = $week->subDays(7);
        }
        $candidates = [];
        while ($week->addDays(6 + $policy['offset'])->lte($monthEnd)) {
            $end = $week->addDays(6);
            // Closed historical weeks without a claim neither acquire a new
            // allowance nor consume a theoretical slot in the monthly cap.
            if ($week->toDateString() >= $policy['effective']
                && ($week->equalTo($start) || !self::hasClosedPayrollForPeriod($policy['members'], $policy['business'], $week->toDateString(), $end->toDateString()))) {
                $shows = Show::query()->where('is_operational', true)
                    ->whereNotIn('status', ['cancelled'])->whereDate('show_date', '<=', \App\Support\BusinessTime::local()->toDateString())->inPayrollPeriod($week, $end)
                    ->whereHas('streamers', fn ($q) => $q->whereIn('streamers.id', $policy['members']))
                    ->whereHas('streamerLogEntry')->with(['streamers', 'streamerLogEntry'])->get();
                foreach ($shows as $show) {
                    $primary = $show->streamers->firstWhere('pivot.is_primary', true)
                        ?? ($show->streamers->count() === 1 ? $show->streamers->first() : null);
                    if (!$primary || !in_array((int) $primary->id, $policy['members'], true)
                        || $primary->payout_type !== 'shift_share' || $show->hasPayrollDateConflict()
                        || ProfitShareFormula::earningsForShow($show) === null || $show->streamerLogEntry?->product_cost === null
                        || $show->streamers->contains(fn ($s) => !in_array((int) $s->id, $policy['members'], true))) continue;
                    $candidates[] = [
                        'period_start' => $week->toDateString(), 'period_end' => $end->toDateString(),
                        'show_date' => $show->payrollDate(), 'show_id' => (int) $show->id, 'streamer_id' => (int) $primary->id,
                    ];
                }
            }
            $week = $week->addDays(7);
        }
        // Keep all other allocations fixed, including other existing drafts.
        // A late backdated report may not displace a selected or paid week.
        $reservations = DB::table('shared_weekly_burdens')->where('arrangement_key', self::ARRANGEMENT)
            ->whereBetween('payday', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->when($run->exists, fn ($q) => $q->where('weekly_payout_batch_id', '!=', $run->id))->get();
        $locked = $reservations->map(fn ($row) => [
            'period_start' => $row->period_start, 'period_end' => $row->period_end, 'payday' => $row->payday,
            'show_id' => (int) $row->show_id, 'streamer_id' => (int) $row->streamer_id,
            'amount_cents' => (int) $row->amount_cents,
        ])->all();
        // Old note markers are not reliable enough to infer a prior shared
        // charge or move money. Require explicit reconciliation before rollout.
        if (Payout::whereIn('streamer_id', $policy['members'])
            ->whereHas('batch', fn ($q) => $q->whereBetween('week_end', [
                $monthStart->subDays($policy['offset'])->toDateString(), $monthEnd->subDays($policy['offset'])->toDateString(),
            ]))->where(fn ($q) => $q->where('calculation_notes', 'like', '%[BURDEN_ADDBACK:%')
                ->orWhere('calculation_notes', 'like', '%[TY_BURDEN_ADDBACK:%'))->exists()) {
            throw new RuntimeException('Historical burden add-backs exist in this payday month. Reconcile them before activating shared burden.');
        }

        $plan = SharedWeeklyBurdenPlan::allocate($candidates, $locked, $policy['effective'], $policy['amount'], $policy['max'], $policy['cap'], $policy['offset']);
        $selected = collect($plan)->firstWhere('period_start', $start->toDateString());
        if ($selected) return $selected;
        // Store a zero decision only for a real otherwise eligible week whose
        // payday-month cap is reached. This distinguishes it from an unplanned
        // week and prevents a direct single-show recalc from silently using $0.
        $first = collect($candidates)->where('period_start', $start->toDateString())
            ->sortBy([['show_date','asc'], ['show_id','asc'], ['streamer_id','asc']])->first();
        return $first ? [
            'period_start' => $first['period_start'], 'period_end' => $first['period_end'],
            'payday' => $payday->toDateString(), 'show_id' => $first['show_id'], 'streamer_id' => $first['streamer_id'],
            'amount_cents' => 0,
        ] : null;
    }

    /** Null = ordinary burden policy, zero = active group but no charge on this show. */
    public function amountFor(Show $show, Streamer $streamer, bool $countsTowardShare): ?float
    {
        if (!$show->payrollDate()) return null;
        $claim = DB::table('shared_weekly_burdens')->where('arrangement_key', self::ARRANGEMENT)
            ->where('period_start', '<=', $show->payrollDate())->where('period_end', '>=', $show->payrollDate())->first();
        $recordedMembers = $claim ? (json_decode($claim->member_ids, true) ?: []) : [];
        if ($claim && in_array((int) $streamer->id, $recordedMembers, true)) {
            // Closed weekly wages remain authoritative even if the current
            // profile configuration was later edited or disabled.
            if (!$countsTowardShare) return 0.0;
            if ($show->streamers->contains(fn ($s) => !in_array((int) $s->id, $recordedMembers, true))) {
                throw new RuntimeException('Shared burden show has mixed arrangement ownership; review its compensation before finalizing.');
            }
            return (int) $claim->show_id === (int) $show->id && (int) $claim->streamer_id === (int) $streamer->id
                ? ((int) $claim->amount_cents) / 100 : 0.0;
        }
        $policy = $this->policy(null, (int) $streamer->id);
        if (!$policy || $show->payrollDate() < $policy['effective']) return null;
        // A previously closed week without a shared claim keeps its legacy
        // basis, even if a separate share run is still open.
        if (!$claim && $this->closedWithoutClaimForShow($show, $policy['members'], $policy['business'])) return null;
        if (!$countsTowardShare) return 0.0;
        throw new \App\Exceptions\WeeklyWagesNotPrepared('Prepare the shared arrangement’s weekly wages or combined pay run before recalculating this profit share.');
    }

    /**
     * Read-only estimate for a show before the weekly wage run has been prepared.
     * Uses the same month allocator as prepare(), with all recorded reservations
     * intact. No claim, allowance, payout or run is created by this method.
     *
     * @return array{amount:?float,provisional:bool}
     */
    public function amountForEstimate(Show $show, Streamer $streamer, bool $countsTowardShare): array
    {
        try {
            return ['amount' => $this->amountFor($show, $streamer, $countsTowardShare), 'provisional' => false];
        } catch (\App\Exceptions\WeeklyWagesNotPrepared) {
            $policy = $this->policy(null, (int) $streamer->id);
            $date = $show->payrollDate();
            if (!$policy || !$date || !$show->is_operational || $show->status === 'cancelled'
                || $show->hasPayrollDateConflict() || $show->show_date?->toDateString() > \App\Support\BusinessTime::local()->toDateString()
                || $show->streamers->contains(fn ($s) => !in_array((int) $s->id, $policy['members'], true))
                || ProfitShareFormula::earningsForShow($show) === null || $show->streamerLogEntry?->product_cost === null) {
                throw new \App\Exceptions\WeeklyWagesNotPrepared('Shared weekly burden estimate requires a verified show date, ownership, earnings and recorded product cost.');
            }

            // Use an existing covering wage/combined draft when present.
            // Otherwise project a regular wage period, respecting a uniquely
            // configured schedule anchor, without creating the actual run.
            // A recorded claim for different membership is not a missing
            // reservation we are allowed to hypothetically replace.
            if (DB::table('shared_weekly_burdens')->where('arrangement_key', self::ARRANGEMENT)
                ->where('period_start', '<=', $date)->where('period_end', '>=', $date)->exists()) {
                throw new \App\Exceptions\WeeklyWagesNotPrepared('Recorded weekly burden membership needs review before estimating pay.');
            }
            $covering = WeeklyPayoutBatch::query()->sharingPeopleWith($policy['business'])->sharingKindWith('wages')
                ->whereDate('week_start', '<=', $date)->whereDate('week_end', '>=', $date)->get();
            if ($covering->count() > 1) {
                throw new \App\Exceptions\WeeklyWagesNotPrepared('Shared weekly wage periods overlap; review before estimating the burden.');
            }
            $run = $covering->first();
            if (!$run) {
                $types = \App\Models\PayRunType::query()->where('active', true)
                    ->where(fn ($q) => $q->where('kind', 'wages')->orWhereNull('kind'))->get();
                // Pay-run types are global, not business-specific. Prefer the
                // business's own last typed wage/combined run. With no such
                // evidence, dedicated wage types take priority over combined
                // types that may serve a different business.
                $priorType = WeeklyPayoutBatch::query()->where('business_id', $policy['business'])
                    ->sharingKindWith('wages')->whereDate('week_end', '<', $date)
                    ->whereNotNull('pay_run_type_id')->orderByDesc('week_end')->orderByDesc('id')->value('pay_run_type_id');
                if ($priorType && $types->contains('id', $priorType)) {
                    $types = $types->where('id', $priorType);
                } elseif ($types->where('kind', 'wages')->isNotEmpty()) {
                    $types = $types->where('kind', 'wages');
                }
                $periods = $types->map(fn ($type) => \App\Support\PayRunSchedules::standardPeriod($type->kind ?? 'wages', $date, $type->scheduleConfig()))
                    ->unique(fn ($period) => $period[0]->toDateString().'|'.$period[1]->toDateString())->values();
                if ($periods->count() > 1) {
                    throw new \App\Exceptions\WeeklyWagesNotPrepared('Shared weekly wage schedules differ; choose the wage period before estimating the burden.');
                }
                [$start, $end] = $periods->first() ?? \App\Support\PayRunSchedules::periodFor('wages', $date, $policy['business']);
                if (WeeklyPayoutBatch::overlapping($start->toDateString(), $end->toDateString(), null, $policy['business'], 'wages')) {
                    throw new \App\Exceptions\WeeklyWagesNotPrepared('Shared weekly wage period overlaps an existing run.');
                }
                $run = new WeeklyPayoutBatch([
                    'business_id' => $policy['business'], 'kind' => 'wages', 'status' => 'draft',
                    'week_start' => $start->toDateString(), 'week_end' => $end->toDateString(),
                ]);
            }
            if ($run->status !== 'draft' || $run->week_start->toDateString() < $policy['effective']) {
                throw new \App\Exceptions\WeeklyWagesNotPrepared('Shared weekly wage period is not available for a new burden estimate.');
            }
            $this->assertSupportedRun($run, $policy);
            $expected = $this->expected($run, $policy);
            if (!$expected) {
                throw new \App\Exceptions\WeeklyWagesNotPrepared('No eligible shared weekly burden show is recorded yet.');
            }
            return [
                'amount' => (int) $expected['show_id'] === (int) $show->id && (int) $expected['streamer_id'] === (int) $streamer->id
                    ? ((int) $expected['amount_cents']) / 100 : 0.0,
                'provisional' => true,
            ];
        }
    }

    /** At finalization, never create/change a burden behind the preview. */
    public function validate(WeeklyPayoutBatch $run): void
    {
        $policy = $this->policy($run->business_id);
        if ($run->kind === 'share') {
            $claims = DB::table('shared_weekly_burdens as b')->join('weekly_payout_batches as r','r.id','=','b.weekly_payout_batch_id')
                ->where('b.period_start','<=',$run->week_end->toDateString())
                ->where('b.period_end','>=',$run->week_start->toDateString())
                ->when($run->business_id !== null, fn ($q) => $q->where('r.business_id',$run->business_id))
                ->get(['b.member_ids','b.period_start']);
            if ($claims->isNotEmpty() || $this->activeForRun($run, $policy)) {
                $members = collect($policy['members'] ?? []);
                foreach ($claims as $recorded) $members = $members->merge(json_decode($recorded->member_ids,true) ?: []);
                $policy = [
                    'members' => $members->unique()->values()->all(),
                    'effective' => collect([$policy['effective'] ?? null, ...$claims->pluck('period_start')->all()])->filter()->min(),
                ];
                $this->lockArrangement();
                $this->validateShareRun($run, $policy);
            }
            return;
        }
        $claim = DB::table('shared_weekly_burdens')->where('weekly_payout_batch_id', $run->id)->first();
        if (!$this->activeForRun($run, $policy)) {
            if ($claim || $run->payouts()->where('payout_type', self::ALLOWANCE)->exists()) {
                throw new RuntimeException('Shared burden policy changed. Reconcile this draft before finalizing.');
            }
            return;
        }
        if (!in_array($run->kind, [null, 'wages'], true) || $run->week_start->toDateString() < $policy['effective']) return;
        $this->lockArrangement();
        $policy = $this->policy($run->business_id);
        if (!$this->activeForRun($run, $policy)) throw new RuntimeException('Shared burden configuration changed; recalculate the draft.');
        if (!$this->hasArrangementActivity($run, $policy)) return;
        $this->assertSupportedRun($run, $policy);
        if (!$claim && self::hasClosedPayrollForPeriod($policy['members'], $policy['business'], $run->week_start->toDateString(), $run->week_end->toDateString())) {
            throw new RuntimeException('This weekly period has finalized payroll. A new shared burden cannot be applied.');
        }
        $expected = $this->expected($run, $policy);
        if (($expected === null) !== ($claim === null)
            || ($claim && ((int) $claim->show_id !== $expected['show_id']
                || (int) $claim->streamer_id !== $expected['streamer_id']
                || (int) $claim->recipient_id !== $policy['recipient']
                || (int) $claim->amount_cents !== $expected['amount_cents']
                || $claim->payday !== $expected['payday']))) {
            throw new RuntimeException('Weekly burden plan is stale; recalculate the entire draft pay run.');
        }
        // Wage runs own the allowance but their corresponding profit share
        // may be waiting unattached or already assigned to a separate run.
        $lines = $run->kind === 'wages'
            ? Payout::whereIn('streamer_id', $policy['members'])->where('payout_type', 'shift_share')
                ->whereHas('show', fn ($q) => $q->inPayrollPeriod($run->week_start, $run->week_end))->get()
            : $run->payouts()->whereIn('streamer_id', $policy['members'])->where('payout_type', 'shift_share')->get();
        $lines->loadMissing('show.streamerLogEntry');
        foreach ($lines as $line) {
            if ($line->show?->completed_earnings === null || $line->show?->streamerLogEntry?->product_cost === null) {
                throw new RuntimeException('Shared weekly burden requires completed Whatnot earnings and recorded product cost before finalizing.');
            }
        }
        $charged = $lines->filter(fn ($p) => (float) $p->burden_amount !== 0.0);
        $allowances = $run->payouts()->where('payout_type', self::ALLOWANCE)->get();
        if (!$claim || (int) $claim->amount_cents === 0) {
            if ($charged->isNotEmpty() || $allowances->isNotEmpty()) {
                throw new RuntimeException('Unexpected shared weekly burden; recalculate the draft.');
            }
            return;
        }
        $line = $charged->first();
        $allowance = $allowances->first();
        if ($charged->count() !== 1 || (int) $line->show_id !== (int) $claim->show_id
            || (int) $line->streamer_id !== (int) $claim->streamer_id
            || (int) round($line->burden_amount * 100) !== (int) $claim->amount_cents
            || $allowances->count() !== 1 || (int) $allowance->id !== (int) $claim->allowance_payout_id
            || (int) $allowance->streamer_id !== (int) $claim->recipient_id
            || (int) round($allowance->calculated_payout * 100) !== (int) $claim->amount_cents) {
            throw new RuntimeException('Weekly burden charge and allowance do not reconcile; recalculate the draft.');
        }
    }

    /**
     * A split share run may span several weekly wage settlements. Every
     * arrangement show in it requires an actual prepared weekly decision,
     * and charged weeks must already be finalized on the wage side.
     */
    private function validateShareRun(WeeklyPayoutBatch $run, array $policy): void
    {
        if ($run->payouts()->where('payout_type', self::ALLOWANCE)->exists()) {
            throw new RuntimeException('Weekly burden allowances belong on weekly wages, not profit-share runs.');
        }
        $shows = Show::query()->where('is_operational', true)->whereNotIn('status', ['cancelled'])
            ->inPayrollPeriod($run->week_start, $run->week_end)->whereHas('streamerLogEntry')
            ->whereHas('streamers', fn ($q) => $q->whereIn('streamers.id', $policy['members']))
            ->with(['streamers','streamerLogEntry'])->get();
        foreach ($shows as $show) {
            if ($show->payrollDate() < $policy['effective']) continue;
            $primary = $show->streamers->firstWhere('pivot.is_primary', true)
                ?? ($show->streamers->count() === 1 ? $show->streamers->first() : null);
            if (!$primary || !in_array((int) $primary->id, $policy['members'], true) || $primary->payout_type !== 'shift_share') continue;
            $claim = DB::table('shared_weekly_burdens')->where('arrangement_key', self::ARRANGEMENT)
                ->where('period_start','<=',$show->payrollDate())->where('period_end','>=',$show->payrollDate())->first();
            if (!$claim && $this->closedWithoutClaimForShow($show, $policy['members'], (int) $primary->business_id)) continue;
            if ($show->completed_earnings === null || $show->streamerLogEntry?->product_cost === null) {
                throw new RuntimeException('Shared profit share requires completed Whatnot earnings and recorded product cost before finalizing.');
            }
            if (!$claim || !WeeklyPayoutBatch::whereKey($claim->weekly_payout_batch_id)->where('status','!=','draft')->exists()) {
                throw new RuntimeException('Finalize the shared arrangement’s weekly wage settlement before its profit share.');
            }
            $pay = $run->payouts()->where('show_id', $show->id)->where('streamer_id', $primary->id)->where('payout_type', 'shift_share')->get();
            $expected = (int) $claim->show_id === (int) $show->id && (int) $claim->streamer_id === (int) $primary->id
                ? (int) $claim->amount_cents : 0;
            if ($pay->count() !== 1 || (int) round($pay->first()->burden_amount * 100) !== $expected) {
                throw new RuntimeException('A shared profit share has not been calculated against its weekly burden. Recalculate this run.');
            }
        }
    }

    /** Read-only summary from the recorded allocation; never infer payment from a note. */
    public function summary(WeeklyPayoutBatch $run): ?array
    {
        $claim = DB::table('shared_weekly_burdens')->where('weekly_payout_batch_id', $run->id)->first();
        if (!$claim) return null;
        $date = CarbonImmutable::parse($claim->payday, 'UTC');
        $monthClaims = DB::table('shared_weekly_burdens as b')
            ->join('weekly_payout_batches as r', 'r.id', '=', 'b.weekly_payout_batch_id')
            ->where('b.arrangement_key', $claim->arrangement_key)
            ->whereBetween('b.payday', [$date->startOfMonth()->toDateString(), $date->endOfMonth()->toDateString()])
            ->where('b.amount_cents', '>', 0)->get(['b.amount_cents','r.status']);
        $recorded = $monthClaims->whereIn('status', ['finalized','submitted_to_adp','paid']);
        return [
            'month' => $date->format('F Y'), 'payday' => $date->toDateString(),
            'current_cents' => (int) $claim->amount_cents,
            'finalized_cents' => (int) $recorded->sum('amount_cents'), 'finalized_weeks' => $recorded->count(),
            'allocated_cents' => (int) $monthClaims->sum('amount_cents'), 'allocated_weeks' => $monthClaims->count(),
            'remaining_cents' => max(0, (int) $claim->monthly_cap_cents - (int) $monthClaims->sum('amount_cents')),
            'remaining_weeks' => max(0, (int) $claim->monthly_max_weeks - $monthClaims->count()),
            'cap_cents' => (int) $claim->monthly_cap_cents, 'max_weeks' => (int) $claim->monthly_max_weeks,
            'draft' => $run->status === 'draft',
            'show_id' => (int) $claim->show_id, 'recipient_id' => (int) $claim->recipient_id,
        ];
    }
}
