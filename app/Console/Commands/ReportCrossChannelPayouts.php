<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\WhatnotChannel;
use App\Services\CrossChannelPayoutReport;
use Illuminate\Console\Command;

class ReportCrossChannelPayouts extends Command
{
    protected $signature = 'report:cross-channel-payouts
        {business : Business ID, such as the Vortex Collects payroll business}
        {from : First show payroll date (YYYY-MM-DD)}
        {until : Last show payroll date (YYYY-MM-DD, inclusive)}
        {--channel=* : Include this Whatnot channel ID; repeat for each channel}
        {--json : Return integer cents and rows as JSON}';

    protected $description = 'Read-only paid payout and approved ledger reconciliation by show channel';

    public function handle(CrossChannelPayoutReport $report): int
    {
        $from = (string) $this->argument('from');
        $until = (string) $this->argument('until');
        $valid = static function (string $value): bool {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
            return $date !== false && $date->format('Y-m-d') === $value;
        };
        $businessId = (string) $this->argument('business');
        $raw = (array) $this->option('channel');
        if (! $valid($from) || ! $valid($until) || $from > $until
            || (! ctype_digit($businessId)) || $raw === [] || ! collect($raw)->every(fn ($id) => ctype_digit((string) $id))) {
            $this->error('Use valid inclusive dates, a numeric business ID and at least one numeric channel ID.');

            return self::INVALID;
        }
        $channels = array_values(array_unique(array_map('intval', $raw)));
        $channelNames = WhatnotChannel::whereIn('id', $channels)->pluck('name', 'id');
        $business = Business::find((int) $businessId);
        if (! $business || $channelNames->count() !== count($channels)) {
            $this->error('One or more selected businesses or channels do not exist.');

            return self::INVALID;
        }

        $result = $report->between($business->id, $channels, $from, $until);
        if ($this->option('json')) {
            $this->line(json_encode([
                'business_id' => $business->id, 'from' => $from, 'until' => $until, 'channel_ids' => $channels,
                'period_basis' => 'show payroll date', 'ledger_totals_added_to_paid' => false,
            ] + $result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $money = fn (int $cents) => '$'.number_format($cents / 100, 2);
        $format = fn ($row) => array_map($money, array_values(array_intersect_key($row, $result['totals'])));
        $table = array_map(fn ($row) => [$channelNames[$row['channel_id']], $row['streamer'], ...$format($row)], $result['rows']);
        $this->info($business->name.' · show payroll dates '.$from.' to '.$until);
        $this->line('Recorded paid lines only for net pay. Tips and deductions on paid lines are already reflected. Unpaid tips and approved show-linked ledger amounts are separate.');
        $this->table(['Channel', 'Streamer', 'Net paid', 'Tips on paid lines', 'Deductions on paid lines', 'Tips on unpaid lines', 'Approved ledger tips', 'Approved ledger corrections'], [
            ...$table, ['Selected channels', 'Total', ...$format($result['totals'])],
        ]);

        return self::SUCCESS;
    }
}
