<?php

namespace App\Http\Controllers;

use App\Filament\Pages\AccountingReports;
use App\Models\Streamer;
use App\Services\AccountingCenter;
use Illuminate\Http\Request;

/** CSV of one streamer's show lines, with the columns of their workbook tab. */
class AccountingStreamerController extends Controller
{
    public const COLUMNS = [
        'show_date' => 'Date', 'channel' => 'Channel', 'title' => 'Show', 'hours_worked' => 'Hours Streamed',
        'shipments' => 'Shipments', 'gross_show_revenue' => 'Gross Rev', 'product_cost' => 'Product Cost',
        'burden_amount' => 'Burden Rate', 'net_revenue_basis' => 'Net Rev', 'compensation' => 'Compensation',
        'business' => 'Bus Rev', 'status' => 'Status',
    ];

    public function download(Request $request, int $streamer, AccountingCenter $center)
    {
        abort_unless(AccountingReports::canAccess(), 403);
        $businesses = $center->businesses($request->user());
        abort_if($request->filled('business') && ! $businesses->has((int) $request->query('business')), 403);
        abort_if($businesses->isEmpty(), 403);
        $filters = $center->filters($request, $businesses);
        $person = Streamer::query()->findOrFail($streamer);
        $record = $center->streamer($filters['business'], $person, $filters['from'], $filters['until'], $request);
        abort_unless((int) $person->business_id === $filters['business'] || $record['lines']->isNotEmpty(), 404);

        $name = 'streamer-'.$person->id.'-'.$filters['from'].'-to-'.$filters['until'].'.csv';

        return response()->streamDownload(function () use ($record) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_values(self::COLUMNS), escape: '');
            foreach ($record['lines'] as $line) {
                $values = (array) $line + ['shipments' => $line->snapshot?->shipments, 'status' => $line->incomplete ? 'Incomplete: '.implode('; ', $line->incomplete) : 'Complete'];
                fputcsv($out, array_map(function ($key) use ($values) {
                    $value = $values[$key] ?? null;

                    return is_string($value) && ! is_numeric($value) && preg_match('/^(?:\s*[=+@-]|[\t\r\n])/u', $value) ? "'".$value : $value;
                }, array_keys(self::COLUMNS)), escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
