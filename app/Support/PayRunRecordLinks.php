<?php

namespace App\Support;

use App\Filament\Resources\ShowResource;
use App\Filament\Resources\StreamerLogResource;
use Illuminate\Support\Collection;

/** Resolve only links actually accessible within the active resource/channel scope. */
final class PayRunRecordLinks
{
    public static function forLines(Collection $lines): array
    {
        $ids = $lines->pluck('show_id')->filter()->unique()->values();
        if ($ids->isEmpty()) return [];

        $links = [];
        if (ShowResource::canAccess()) {
            foreach (ShowResource::getEloquentQuery()->whereKey($ids->all())->get() as $show) {
                if (ShowResource::canView($show)) {
                    $links[$show->id]['show'] = ShowResource::getUrl('view', ['record' => $show], panel: 'admin');
                }
            }
        }

        if (StreamerLogResource::canAccess()) {
            foreach (StreamerLogResource::getEloquentQuery()->whereIn('show_id', $ids)->get() as $report) {
                if (StreamerLogResource::canEdit($report)) {
                    $links[$report->show_id]['report'] = StreamerLogResource::getUrl('edit', ['record' => $report], panel: 'admin');
                }
            }
        }

        return $links;
    }
}
