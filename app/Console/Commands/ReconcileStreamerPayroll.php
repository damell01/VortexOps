<?php

namespace App\Console\Commands;

use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Services\ShowLedgerSummary;
use App\Support\ProfitShareFormula;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReconcileStreamerPayroll extends Command
{
    protected $signature = 'payroll:reconcile-streamer {streamer : Verified streamer profile ID} {from : First payroll date (YYYY-MM-DD)} {through : Last payroll date (YYYY-MM-DD)}';

    protected $description = 'Read recorded show, ledger, and payout evidence for a streamer and payroll date range';

    public function handle(ShowLedgerSummary $ledger): int
    {
        $from = $this->argument('from');
        $through = $this->argument('through');
        $validation = Validator::make([
            'streamer' => $this->argument('streamer'),
            'from' => $from,
            'through' => $through,
        ], [
            'streamer' => 'required|integer|min:1',
            'from' => 'required|date_format:Y-m-d',
            'through' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);

        if ($validation->fails()) {
            $this->error($validation->errors()->first());

            return self::INVALID;
        }

        $streamer = Streamer::with(['aliases', 'business'])->find($this->argument('streamer'));
        if (! $streamer) {
            $this->error('Streamer profile not found.');

            return self::FAILURE;
        }

        $this->info("Profile #{$streamer->id} {$streamer->name} | {$from} through {$through}");
        $this->line('Recorded aliases: '.$streamer->aliases->pluck('alias')->implode(', '));
        $this->line('Current business: '.($streamer->business?->name ?? 'Unavailable'));
        $shows = Show::query()->inPayrollPeriod($from, $through)->with('streamers', 'channel')
            ->orderBy('show_date')->orderBy('id')->get();
        $assigned = $shows->filter(fn (Show $show) => $show->streamers->contains($streamer));

        $this->table(['Show', 'Payroll date', 'Channel', 'Status', 'Assigned IDs', 'Gross', 'Fees', 'Estimated net', 'Completed earnings', 'Tips', 'Coverage'],
            $assigned->map(fn (Show $show) => [
                "#{$show->id} {$show->title}", $show->payrollDate(), $show->channel?->name, $show->status,
                implode(', ', $show->streamers->modelKeys()),
                $show->gross_revenue ?? 'Unavailable', $show->whatnot_fees ?? 'Unavailable',
                $show->whatnot_net ?? 'Unavailable', $show->completed_earnings ?? 'Unavailable',
                $show->tips ?? 'Unavailable', $show->analyticsCoverageStatus(),
            ])->all());

        $eligible = $assigned->where('status', '!=', 'cancelled');
        $this->info('Post-fee show earnings evidence, before payroll');
        $this->table(['Assignment', 'Completed earnings', 'Estimated earnings', 'Shows without earnings'], collect([
            'Sole streamer' => $eligible->filter(fn (Show $show) => $show->streamers->count() === 1),
            'Shared show (whole show amount)' => $eligible->filter(fn (Show $show) => $show->streamers->count() > 1),
        ])->map(function ($group, string $label) {
            $completed = $group->filter(fn (Show $show) => $show->completed_earnings !== null);
            $estimated = $group->diff($completed)->filter(fn (Show $show) => ProfitShareFormula::earningsForShow($show) !== null);
            $format = static fn ($shows) => $shows->isEmpty() ? 'Unavailable' : number_format(
                $shows->sum(fn (Show $show) => (int) round(ProfitShareFormula::earningsForShow($show) * 100)) / 100, 2
            );

            return [$label, $format($completed), $format($estimated), $group->count() - $completed->count() - $estimated->count()];
        })->values()->all());

        $identities = collect([$streamer->name])->merge($streamer->aliases->pluck('alias'))->filter();
        $candidates = $shows->diff($assigned)->filter(fn (Show $show) => $identities->contains(
            fn (string $identity) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($identity, '/').'(?![\p{L}\p{N}])/iu', (string) $show->title) === 1
        ));
        $this->info('Title matches requiring attribution review');
        $this->table(['Show', 'Payroll date', 'Assigned IDs'], $candidates->map(fn (Show $show) => [
            "#{$show->id} {$show->title}", $show->payrollDate(), implode(', ', $show->streamers->modelKeys()) ?: 'Unassigned',
        ])->all());

        $this->info('Show ledger evidence (includes shared shows and corrections recorded after the show)');
        foreach ($assigned as $show) {
            $this->line("Show #{$show->id}");
            $this->table(['Entry', 'Date', 'Order', 'Category', 'Attribution status', 'Amount'], collect($ledger->for($show)['lines'])
                ->map(fn (array $line) => [$line['id'], $line['at']?->toDateTimeString(), $line['order'], $line['category'], $line['status'], $line['amount']])->all());
        }

        $standaloneLedger = DB::table('ledger_attributions as a')
            ->join('whatnot_ledger_entries as e', 'e.id', '=', 'a.whatnot_ledger_entry_id')
            ->where('a.streamer_id', $streamer->id)
            ->where(fn ($query) => $query->whereNull('a.show_id')->orWhereNotIn('a.show_id', $assigned->modelKeys()))
            ->whereRaw('DATE(COALESCE(e.completed_date, e.created_date)) BETWEEN ? AND ?', [$from, $through])
            ->orderBy('e.created_date')->orderBy('e.id')
            ->get(['e.id', 'e.created_date', 'e.completed_date', 'e.whatnot_order_id', 'e.amount', 'a.show_id', 'a.category', 'a.status']);

        $this->info('Other ledger entries attributed to this streamer in the requested date range');
        $this->table(['Entry', 'Date', 'Show', 'Order', 'Category', 'Attribution status', 'Amount'],
            $standaloneLedger->map(fn ($row) => [
                $row->id, $row->completed_date ?? $row->created_date, $row->show_id,
                $row->whatnot_order_id, $row->category, $row->status, $row->amount,
            ])->all());

        $payouts = Payout::query()->where('streamer_id', $streamer->id)->with(['batch.business', 'channel'])
            ->where(fn ($query) => $query->whereIn('show_id', $assigned->modelKeys())
                ->orWhereHas('batch', fn ($batch) => $batch->whereDate('week_start', '<=', $through)->whereDate('week_end', '>=', $from)))
            ->orderBy('id')->get();

        $this->info('Recorded payout lines (overlapping runs can include activity outside the requested range)');
        $this->table(['Payout', 'Show', 'Run', 'Business', 'Channel', 'Run status', 'Line status', 'Type', 'Saved basis', 'Tips', 'Ledger deduction', 'Loan deduction', 'Saved payout'],
            $payouts->map(fn (Payout $line) => [
                $line->id, $line->show_id, $line->batch?->id, $line->batch?->business?->name ?? 'Unavailable',
                $line->channel?->name, $line->batch?->status, $line->status, $line->payout_type, $line->net_revenue_basis,
                $line->tips_included, $line->ledger_charges_deducted, $line->loan_repayment_deducted, $line->calculated_payout,
            ])->all());
        foreach ($payouts as $line) {
            $snapshot = $line->compensation_snapshot;
            $this->line("Payout #{$line->id} compensation snapshot: ".($snapshot ? json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) : 'Unavailable'));
        }

        $this->warn('Marketplace ownership evidence requires separate reconciliation. Show totals, ledger entries, and payout lines are separate evidence and must never be added together.');

        return self::SUCCESS;
    }
}
