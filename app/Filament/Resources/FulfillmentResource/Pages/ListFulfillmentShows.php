<?php

namespace App\Filament\Resources\FulfillmentResource\Pages;

use App\Filament\Resources\FulfillmentResource;
use App\Models\Show;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListFulfillmentShows extends ListRecords
{
    use \App\Filament\Concerns\DownloadsTableCsv;

    protected static string $resource = FulfillmentResource::class;

    public function mount(): void
    {
        // The show queue now lives on Fulfillment Home (with the long / quick
        // job filter); a show's order details stay at FulfillmentResource view.
        $length = request()->query('tableFilters')['is_slow_pack']['value'] ?? null;
        $this->redirect(\App\Filament\Pages\FulfillmentHome::getUrl($length === null || $length === '' ? [] : ['length' => $length ? 'slow' : 'quick']));
    }

    public function getView(): string
    {
        return 'filament.resources.fulfillment-resource.pages.list-fulfillment-shows';
    }

    public function getTitle(): string
    {
        return 'Fulfillment Center';
    }

    public function getSubheading(): ?string
    {
        $user = auth()->user();

        return ($user?->isFulfillment() && ! $user->isAdmin() && ! $user->isFulfillmentAdmin())
            ? 'Your assigned approved shows. Pack exactly what the streamer logged, resolve exceptions, then complete fulfillment.'
            : 'Approved streamer reports move here. Assign the show, then fulfillment works the streamer-logged item list.';
    }

    /** @return \Illuminate\Support\Collection<int, array<string,mixed>> */
    public function getQueueCards()
    {
        // Do not sort in SQL by fulfillment_reviewed_at. Some older production
        // databases were created before that optional signoff column existed,
        // which made the whole Fulfillment Center 500 before a user could pack.
        return $this->getFilteredTableQuery()
            ->orderByDesc('show_date')
            ->limit(24)
            ->get()
            ->map(function (Show $show): array {
                $items = $show->streamerLogEntry?->items ?? collect();
                $totalLines = $items->count();
                $totalUnits = (int) $items->sum('quantity');
                $run = $show->fulfillmentRuns()->latest('id')->first();
                $completed = in_array($run?->status, ['completed', 'approved'], true);
                $packedUnits = $completed ? $totalUnits : 0;
                $remainingUnits = $completed ? 0 : $totalUnits;
                $issues = $run ? $run->flags()->where('status', 'open')->count() : 0;
                $assigned = $show->fulfillmentUsers->isNotEmpty();
                [$stage, $tone, $action] = match (true) {
                    $run?->status === 'approved' => ['Completed', 'success', 'View Completed'],
                    $run?->status === 'completed' => ['Awaiting Sign-off', 'success', 'Review Show'],
                    $issues > 0 => ['Issues', 'danger', 'Resolve Issues'],
                    $run?->status === 'paused' => ['Paused', 'warning', 'Continue Packing'],
                    $run?->status === 'packing' => ['Packing', 'primary', 'Continue Packing'],
                    ! $assigned => ['Needs Assignment', 'warning', 'Review Show'],
                    default => ['Ready to Pack', 'info', 'Start Packing'],
                };

                return [
                    'show' => $show,
                    'stage' => $stage,
                    'tone' => $tone,
                    'action' => $action,
                    'total_lines' => $totalLines,
                    'total_units' => $totalUnits,
                    'packed_units' => $packedUnits,
                    'remaining_units' => $remainingUnits,
                    'issues' => $issues,
                    'progress' => $totalUnits > 0 ? min(100, (int) round(($packedUnits / $totalUnits) * 100)) : 0,
                ];
            })
            ->sortBy(fn (array $card): int => match ($card['stage']) {
                'Needs Assignment' => 0,
                'Issues' => 1,
                'Packing' => 2,
                'Ready to Pack' => 3,
                'Ready to Complete' => 4,
                default => 5,
            })
            ->values();
    }

    public function getDefaultActiveTab(): string|int|null
    {
        $user = auth()->user();
        return ($user?->isFulfillment() && ! $user->isAdmin() && ! $user->isFulfillmentAdmin()) ? 'my_work' : 'active';
    }

    public function getTabs(): array
    {
        $user = auth()->user();
        $isFulfillmentOnly = $user?->isFulfillment() && ! $user?->isAdmin() && ! $user?->isFulfillmentAdmin();
        $activeScope = fn (Builder $query): Builder => $query->whereDoesntHave('fulfillmentRuns', fn (Builder $run) => $run->whereIn('status', ['completed', 'approved']));
        $completedScope = fn (Builder $query): Builder => $query->whereHas('fulfillmentRuns', fn (Builder $run) => $run->whereIn('status', ['completed', 'approved']));

        if ($isFulfillmentOnly) {
            return [
                'my_work' => Tab::make('My Active Work')
                    ->icon('heroicon-m-user')
                    ->modifyQueryUsing(function (Builder $query) use ($user, $activeScope): Builder {
                        $query->whereHas('fulfillmentUsers', fn (Builder $users) => $users->where('users.id', $user->id));
                        return $activeScope($query);
                    }),
                'issues' => Tab::make('Issues')
                    ->icon('heroicon-m-exclamation-triangle')
                    ->modifyQueryUsing(fn (Builder $query) => $query
                        ->whereHas('fulfillmentRuns.flags', fn (Builder $flags) => $flags->where('status', 'open'))),
                'completed' => Tab::make('Completed')
                    ->icon('heroicon-m-check-circle')
                    ->modifyQueryUsing($completedScope),
            ];
        }

        return [
            'active' => Tab::make('Active Fulfillment')
                ->icon('heroicon-m-inbox-stack')
                ->modifyQueryUsing($activeScope),
            'needs_assignment' => Tab::make('Needs Assignment')
                ->icon('heroicon-m-user-plus')
                ->modifyQueryUsing(function (Builder $query) use ($activeScope): Builder {
                    $query->whereDoesntHave('fulfillmentUsers');
                    return $activeScope($query);
                }),
            'packing' => Tab::make('Packing')
                ->icon('heroicon-m-cube')
                ->modifyQueryUsing(function (Builder $query) use ($activeScope): Builder {
                    $query->whereHas('fulfillmentUsers');
                    return $activeScope($query);
                }),
            'issues' => Tab::make('Issues')
                ->icon('heroicon-m-exclamation-triangle')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereHas('fulfillmentRuns.flags', fn (Builder $flags) => $flags->where('status', 'open'))),
            'completed' => Tab::make('Completed')
                ->icon('heroicon-m-check-circle')
                ->modifyQueryUsing($completedScope),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }

}
