<?php

namespace App\Console\Commands;

use App\Models\Payout;
use App\Models\Show;
use App\Models\WhatnotShowOrder;
use App\Services\PayoutService;
use Illuminate\Console\Command;

/**
 * Read-only: why one show pays what it pays. Prints the people on the show and
 * how each is paid, the report's figures, the saved pay lines, the envelope /
 * package split and which shipments stop it from being counted, and what each
 * person's pay would be if the draft run were recalculated now. Writes nothing.
 */
class ExplainShowPay extends Command
{
    protected $signature = 'payroll:explain-show {show : Show ID}';

    protected $description = 'Read-only: explain one show\'s pay, its report inputs and its envelope/package split';

    public function handle(PayoutService $pay): int
    {
        $show = Show::query()->with(['streamers', 'channel', 'streamerLogEntry'])->find((int) $this->argument('show'));
        if (! $show) {
            $this->error('No show with that ID.');
            return self::FAILURE;
        }

        $this->info("Show #{$show->id}: {$show->title}");
        $this->line('Date '.($show->show_date?->toDateString() ?? '—').' · channel '.($show->channel?->name ?? '—').' · status '.$show->status);
        $this->line('Gross $'.number_format((float) $show->gross_revenue, 2).' · Whatnot net '.($show->whatnot_net === null ? 'missing' : '$'.number_format((float) $show->whatnot_net, 2))
            .' · completed earnings '.($show->completed_earnings === null ? 'not set' : '$'.number_format((float) $show->completed_earnings, 2))
            .' · units sold '.($show->units_sold ?? 'not set'));

        $report = $show->streamerLogEntry;
        $this->newLine();
        $this->info('Show report');
        if (! $report) {
            $this->line('None filed.');
        } else {
            $this->line("#{$report->id} · {$report->status} · product cost ".($report->product_cost === null ? 'missing' : '$'.number_format((float) $report->product_cost, 2))
                .' · hours '.($report->hours_streamed ?? '—')
                .' · shipments '.($report->number_of_shipments ?? 'not set')
                .' · envelopes '.($report->pwe_count ?? 'not set').' · packages '.($report->label_count ?? 'not set'));
        }

        $this->newLine();
        $this->info('Envelope / package split');
        $shipments = $show->shipments()->get();
        $orders = WhatnotShowOrder::where('show_id', $show->id)->get(['whatnot_shipment_id', 'shipping_service']);
        $this->line($shipments->count().' shipment rows · '.$orders->count().' Whatnot order rows ('.$orders->whereNotNull('whatnot_shipment_id')->count().' linked to a shipment)');
        $noId = 0;
        $services = [];
        foreach ($shipments as $row) {
            $id = (string) (data_get($row->raw_payload, 'shipment_id') ?? data_get($row->raw_payload, 'whatnot_shipment_id') ?? '');
            if ($id === '') $noId++;
            $service = trim((string) data_get($row->raw_payload, 'shipping_service'));
            $services[$service === '' ? '(blank)' : $service] = ($services[$service === '' ? '(blank)' : $service] ?? 0) + 1;
        }
        if ($noId) $this->warn("{$noId} shipment rows have no Whatnot shipment ID.");
        arsort($services);
        $this->table(['Shipping service on the shipment', 'Rows', 'Counts as'], collect($services)->map(fn ($n, $service) => [
            $service, $n, PayoutService::classifyShippingService($service === '(blank)' ? '' : $service) ?? 'UNKNOWN',
        ])->values()->all());
        $split = $pay->importedShipmentSplit($show);
        $this->line($split === null
            ? 'Split from Whatnot: NOT available. Every shipment needs a Whatnot shipment ID and a known service; any UNKNOWN row above blocks it.'
            : "Split from Whatnot: {$split['pwe']} envelopes, {$split['labels']} packages.");
        $confirmed = $pay->confirmedShipmentSplit($show, $report);
        $this->line('Split pay uses: '.($confirmed === null ? 'none (shipment pay is left out)' : "{$confirmed['pwe']} envelopes, {$confirmed['labels']} packages"));

        foreach ($show->streamers as $streamer) {
            $this->newLine();
            $primary = (bool) ($streamer->pivot->is_primary ?? false);
            $this->info("{$streamer->name}".($primary ? ' (primary)' : ' (not primary)'));
            $this->line('Pay type '.($streamer->payout_type ?? '—').' · % '.($streamer->payout_percentage ?? '—')
                .' · hourly $'.($streamer->hourly_rate ?? '—').' · envelope $'.($streamer->pwe_rate ?? '—').' · package $'.($streamer->label_rate ?? '—')
                .' · burden '.($streamer->burden_rate_value ? $streamer->burden_rate_value.' ('.$streamer->burden_rate_type.')' : '—'));

            $lines = Payout::query()->where('show_id', $show->id)->where('streamer_id', $streamer->id)->with('batch')->get();
            if ($lines->isEmpty()) {
                $this->line('Saved pay lines: none');
            }
            foreach ($lines as $line) {
                $this->line("Saved line #{$line->id} · ".($line->batch ? "run #{$line->batch->id} ({$line->batch->status}, ".($line->batch->kind ?? 'all pay').')' : 'on no pay run').' · line '.$line->status.' · '
                    .$line->payout_type.' · $'.number_format((float) $line->calculated_payout, 2).' · saved '.$line->updated_at?->toDateTimeString());
                if ($line->calculation_notes) $this->line('  '.$line->calculation_notes);
            }

            $now = $pay->payForShow($show, $streamer, collect());
            $this->line('If recalculated now: '.($now === null ? 'no figure yet (waiting on Whatnot earnings)' : '$'.number_format((float) $now['amount'], 2)));
            if ($now && $now['notes']) $this->line('  '.$now['notes']);
        }

        $this->newLine();
        $this->comment('Nothing was changed.');

        return self::SUCCESS;
    }
}
