<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\Show;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Support\Carbon;

class PayRunReadinessService
{
    public function __construct(
        private readonly PayoutService $payouts,
        private readonly ShowWorkflowService $workflow,
    ) {}

    public function problems(WeeklyPayoutBatch $batch): array
    {
        return array_values(array_unique(array_map(fn (array $problem) => $problem[1], $this->problemsByShow($batch))));
    }

    /**
     * Every problem with the show it belongs to (null for the run as a whole).
     *
     * @return list<array{0: ?int, 1: string}>
     */
    public function problemsByShow(WeeklyPayoutBatch $batch): array
    {
        $problems = $this->payouts->signOffProblemsByShow($batch);

        $overlap = WeeklyPayoutBatch::overlapping(
            $batch->week_start->toDateString(),
            $batch->week_end->toDateString(),
            $batch->id,
            $batch->business_id,
            $batch->kind,
        );
        if ($overlap) {
            $problems[] = [null, 'This Pay Run overlaps Pay Run #' . $overlap->id
                . ' (' . $overlap->week_start->format('M j') . '–' . $overlap->week_end->format('M j, Y') . ').'];
        }

        $payouts = $batch->payouts()->with('streamer')->get();
        $showIds = $payouts->pluck('show_id')->filter()->unique()->values();

        $shows = Show::query()
            ->whereIn('id', $showIds)
            ->with([
                'streamers',
                'streamerLogEntry.streamer',
                'streamerLogEntry.items:id,streamer_log_entry_id,inventory_item_id,quantity,deducted_quantity,updated_at',
                'payouts.batch',
                'latestDeductionRequest.lines:id,deduction_request_id,inventory_item_id,quantity_approved,line_total,updated_at',
            ])
            ->get()
            ->keyBy('id');

        foreach ($showIds as $showId) {
            /** @var Show|null $show */
            $show = $shows->get($showId);

            if (! $show) {
                $problems[] = [(int) $showId, "Show #{$showId} — show record could not be loaded."];
                continue;
            }

            // Historical rows can remain attached to an older audit trail, but
            // they must never manufacture new readiness blockers. Draft sync
            // detaches them automatically from the current run.
            if (! (bool) $show->is_operational) {
                continue;
            }

            if ($show->payrollDate() < $batch->week_start->toDateString() || $show->payrollDate() > $batch->week_end->toDateString()) {
                $problems[] = [(int) $show->id, $show->title . ' — show date is outside this Pay Run period.'];
            }

            // Shipment-only fulfillment pay is independent of streamer report approval.
            // Its current source counts and amounts are checked by signOffProblemsByShow.
            if ($payouts->where('show_id', $showId)->every(fn ($line) => $line->payout_type === FulfillmentShipmentPayroll::TYPE)) {
                continue;
            }

            $state = $this->workflow->stateFor($show);
            foreach ($state['blockers'] ?? [] as $blocker) {
                $problems[] = [(int) $show->id, $show->title . ' — ' . $blocker];
            }
        }

        foreach ($payouts as $payout) {
            if ($payout->payout_type === OtherPayService::TYPE && $batch->business_id !== null
                && (int) $payout->streamer?->business_id !== (int) $batch->business_id) {
                $problems[] = [null, 'Other Pay for '.($payout->streamer?->name ?? 'an unassigned person').' needs review: their business differs from this Pay Run.'];
            }
            $person = $payout->streamer?->name ?? "Team member #{$payout->streamer_id}";
            $show = $payout->show_id ? $shows->get($payout->show_id) : null;
            $showTitle = $payout->show_id ? ($show?->title ?? "Show #{$payout->show_id}") : 'Manual payout';

            if ($show && ! (bool) $show->is_operational) {
                continue;
            }

            if ($payout->calculated_payout === null) {
                $problems[] = [$payout->show_id ? (int) $payout->show_id : null, "{$showTitle} — {$person} does not have a calculated payout amount."];
            }

            if (in_array($payout->payout_type, ['hourly', 'hybrid', 'show_hours', 'split_hourly'], true)
                && $payout->show_id
                && (float) ($payout->hours_worked ?? 0) <= 0) {
                $problems[] = [$payout->show_id ? (int) $payout->show_id : null, "{$showTitle} — {$person} is paid using hours, but no confirmed hours worked are available."];
            }

            if (in_array($payout->payout_type, ['profit_share', 'hybrid', 'shift_share'], true)
                && $show && \App\Support\ProfitShareFormula::earningsForShow($show) === null) {
                $problems[] = [$payout->show_id ? (int) $payout->show_id : null, "{$showTitle} — {$person}'s profit-based payout is missing earnings. Import earnings and recalculate the Pay Run."];
            }

            if (in_array($payout->payout_type, ['profit_share', 'hybrid', 'shift_share'], true)
                && $payout->show_id
                && $show?->streamerLogEntry?->product_cost === null) {
                $problems[] = [$payout->show_id ? (int) $payout->show_id : null, "{$showTitle} — {$person}'s profit-based payout does not have confirmed product cost."];
            }

            if ($show && $payout->payout_type !== FulfillmentShipmentPayroll::TYPE && $this->sourceChangedAfterPayout($show, $payout)) {
                $problems[] = [$payout->show_id ? (int) $payout->show_id : null, "{$showTitle} — {$person}'s payout is stale because show, report, inventory, fulfillment, or pay settings changed after it was calculated. Recalculate the Pay Run."];
            }
        }

        return $problems;
    }

    /**
     * The same problems as problems(), grouped for the pay run's "Resolve
     * blockers" modal: one entry per show in the run that has at least one
     * problem, plus the problems that belong to no show (an overlapping run,
     * Other Pay for another business). Grouped by show id, so two shows that
     * share a title keep their own issues.
     *
     * @return array{shows: list<array{show: Show, issues: list<string>, payouts: \Illuminate\Support\Collection, stale: bool}>, general: list<string>}
     */
    public function breakdown(WeeklyPayoutBatch $batch): array
    {
        $byShow = [];
        $general = [];
        foreach ($this->problemsByShow($batch) as [$showId, $text]) {
            if ($showId === null) {
                $general[] = $text;
            } else {
                $byShow[$showId][] = $text;
            }
        }

        $payouts = $batch->payouts()->with('streamer')->whereIn('show_id', array_keys($byShow))->get();
        $shows = Show::query()->whereIn('id', array_keys($byShow))
            ->with(['channel', 'streamers', 'streamerLogEntry'])
            ->orderBy('show_date')->orderBy('id')->get();

        $cards = [];
        foreach ($shows as $show) {
            // The text leads with the show's title; the card already shows it.
            $issues = array_values(array_unique(array_map(function (string $text) use ($show) {
                foreach ([trim((string) $show->title).' — ', "Show #{$show->id} — "] as $prefix) {
                    if ($prefix !== ' — ' && str_starts_with($text, $prefix)) return substr($text, strlen($prefix));
                }
                return $text;
            }, $byShow[$show->id])));
            $cards[] = [
                'show' => $show,
                'issues' => $issues,
                'payouts' => $payouts->where('show_id', $show->id)->values(),
                'stale' => collect($issues)->contains(fn ($issue) => str_contains($issue, 'stale')),
            ];
            unset($byShow[$show->id]);
        }
        // A show that could not be loaded still gets its problems shown.
        foreach ($byShow as $texts) array_push($general, ...$texts);

        return ['shows' => $cards, 'general' => array_values(array_unique($general))];
    }

    public function ready(WeeklyPayoutBatch $batch): bool
    {
        return $this->problems($batch) === [];
    }

    private function sourceChangedAfterPayout(Show $show, Payout $payout): bool
    {
        if (! $payout->updated_at) return true;

        $timestamps = collect([
            $show->updated_at,
            $payout->streamer?->updated_at,
            \App\Models\Setting::whereIn('key', ['payroll_burden_per_shipment', 'payroll_burden_per_hour', 'default_owner_fee_type', 'default_owner_fee_value', 'default_owner_fee_deduct_from_payout'])->max('updated_at'),
            $show->streamerLogEntry?->updated_at,
            $show->latestDeductionRequest?->updated_at,
        ]);

        foreach ($show->streamerLogEntry?->items ?? collect() as $item) $timestamps->push($item->updated_at);
        foreach ($show->latestDeductionRequest?->lines ?? collect() as $line) $timestamps->push($line->updated_at);

        $latestSourceUpdate = $timestamps
            ->filter()
            ->map(fn ($value) => $value instanceof Carbon ? $value : Carbon::parse($value))
            ->sortDesc()
            ->first();

        return $latestSourceUpdate?->gt($payout->updated_at) ?? false;
    }
}
