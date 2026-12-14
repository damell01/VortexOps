<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class AccountingSalesWorkbook
{
    public static function totals(Collection $rows): array
    {
        $shows = $rows->filter(fn ($row) => isset($row->show_id));
        $totals = ['shows' => $shows->count()];

        foreach (['fees', 'sales_revenue', 'tips', 'hours'] as $key) {
            $source = $key === 'hours' ? $shows : $rows;
            $known = $source->pluck($key)->filter(fn ($amount) => $amount !== null);
            $totals[$key] = $known->count() === $source->count() && $source->isNotEmpty() ? $known->sum() : null;
        }

        $showRevenue = $shows->pluck('sales_revenue');
        $totals['sales_hour'] = $totals['hours'] > 0 && ! $showRevenue->containsStrict(null)
            ? $showRevenue->sum() / $totals['hours']
            : null;

        return $totals;
    }

    public static function groups(Collection $rows, array $levels): array
    {
        if ($levels === []) {
            return $rows->map(fn ($row) => ['row' => $row])->all();
        }

        $level = array_shift($levels);

        return $rows->groupBy(fn ($row) => match ($level) {
            'streamer' => $row->streamer_id ?? 0,
            'month' => substr($row->date, 0, 7),
            'week' => Carbon::parse($row->date)->startOfWeek(Carbon::MONDAY)->toDateString(),
            'day' => $row->date,
        })->map(function ($group, $key) use ($level, $levels) {
            $label = match ($level) {
                'streamer' => $group->first()->streamer ?? 'Unassigned / House Sales',
                'month' => Carbon::parse($key.'-01')->format('F Y'),
                'week' => Carbon::parse($key)->format('M j').' – '.Carbon::parse($key)->addDays(6)->format('M j'),
                'day' => Carbon::parse($key)->format('M j, Y'),
            };

            return ['label' => $label, 'totals' => self::totals($group), 'children' => self::groups($group, $levels)];
        })->values()->all();
    }
}
