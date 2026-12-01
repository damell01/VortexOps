<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Filament\Resources\InventoryItemResource;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Services\InventoryCostService;
use App\Services\InventoryService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;

class ViewInventoryItem extends Page
{
    protected static string $resource = InventoryItemResource::class;
    protected static ?string $title = null;

    public InventoryItem $record;
    public string $tab = 'overview';

    public function mount(InventoryItem $record): void
    {
        abort_unless(InventoryItemResource::getEloquentQuery()->whereKey($record->id)->exists(), 404);
        $this->record = $record;
        $this->loadRelations();
    }

    public function booted(): void
    {
        if ($this->record ?? null) {
            $this->loadRelations();
        }
    }

    private function loadRelations(): void
    {
        abort_unless(InventoryItemResource::getEloquentQuery()->whereKey($this->record->id)->exists(), 404);
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        $shown = \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user());
        $this->record->load([
            'stock' => fn ($q) => $q->whereIn('inventory_location_id', $shown)->with('location'),
            'lots' => fn ($q) => $q->when($visible !== null, fn ($q) => $q->whereRaw('1 = 0'))->latest('received_at')->limit(20),
            'identities',
            'preferredVendor',
        ]);
    }

    public function getView(): string
    {
        return 'filament.resources.inventory-item-resource.pages.view-inventory-item';
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
    }

    public function getPageTitle(): string
    {
        return $this->record->name;
    }

    public function getStockByLocationProperty(): array
    {
        return $this->record->stock->map(fn ($s) => [
            'location' => $s->location?->name ?? 'Unknown',
            'type' => $s->location?->type ?? '',
            'qty' => (int) $s->quantity,
        ])->sortBy('location')->values()->toArray();
    }

    public function getLotsProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        return $this->record->lots()->with('receivingSession.vendor')->orderByDesc('received_at')->get()->map(fn ($lot) => [
            'id' => $lot->id,
            'source' => $lot->source,
            'status' => $lot->status,
            'quantity' => (float) $lot->quantity,
            'remaining' => (float) $lot->remaining_quantity,
            'unit_cost' => number_format((float) $lot->unit_cost, 2),
            'total_cost' => number_format((float) $lot->quantity * (float) $lot->unit_cost, 2),
            'received_at' => $lot->received_at?->format('M d, Y') ?? '—',
            'session_id' => $lot->receiving_session_id,
            'vendor' => $lot->receivingSession?->vendor?->name ?? '—',
            'invoice' => $lot->supplier_invoice ?? '—',
        ])->toArray();
    }

    public function getReceivingHistoryProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        return $this->record->palletLines()->with(['pallet.vendor', 'lot', 'cases'])->orderByDesc('created_at')->limit(50)->get()->map(fn ($line) => [
            'id' => $line->id,
            'pallet_id' => $line->pallet_id,
            'pallet' => $line->pallet?->displayName() ?? '—',
            'pallet_url' => $line->pallet ? \App\Filament\Resources\PalletResource::getUrl('items', ['record' => $line->pallet_id]) : null,
            'vendor' => $line->pallet?->vendor?->name ?? '—',
            'date' => ($line->cases->where('status', '!=', 'expected')->max('received_at') ?? $line->created_at)->format('M d, Y'),
            'cases' => (int) $line->case_count,
            'received' => $line->cases->where('status', '!=', 'expected')->count(),
            'unit_cost' => (float) ($line->lot?->unit_cost ?? $line->unit_cost),
            'confidence' => round((float) $line->match_confidence * 100),
            'stage' => $line->match_stage ?? '—',
        ])->toArray();
    }

    public function getMovementsProperty(): array
    {
        return $this->record->movements()->when(\App\Support\InventoryVisibility::locationIdsFor(auth()->user()) !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('from_location_id', \App\Support\InventoryVisibility::locationIdsFor(auth()->user()))->orWhereIn('to_location_id', \App\Support\InventoryVisibility::locationIdsFor(auth()->user()))))->with(['toLocation', 'fromLocation', 'lot'])->orderByDesc('created_at')->limit(200)->get()->map(fn ($m) => [
            'id' => $m->id,
            'type' => $m->movement_type,
            'qty' => $m->signedChange(),
            'location' => $this->movementLocation($m),
            'before' => $m->quantity_before,
            'after' => $m->quantity_after,
            'reason' => \App\Support\InventoryVisibility::isLimited(auth()->user()) ? '—' : ($m->reason ?? '—'),
            'sort' => $m->created_at,
            'date' => $m->created_at?->diffForHumans(),
            'lot_id' => $m->lot_id,
            'group_key' => implode('|', [$m->movement_type, $m->reason, $m->from_location_id, $m->to_location_id, $m->created_at?->toDateString()]),
        ])->groupBy('group_key')->map(function ($rows) {
            $first = $rows->first();
            if ($rows->count() === 1) return $first + ['grouped' => 1, 'label' => $this->changeLabelFor($first['qty'])];
            $total = $rows->sum('qty');
            return $first + ['qty' => $total, 'before' => $rows->last()['before'], 'after' => $first['after'], 'grouped' => $rows->count(), 'label' => $this->changeLabelFor($total)];
        })->sortByDesc('sort')->take(50)->values()->all();
    }

    private function changeLabelFor(float $change): string
    {
        if ($change > 0) return '+' . number_format($change);
        return $change < 0 ? '-' . number_format(abs($change)) : '0';
    }

    private function movementLocation(\App\Models\InventoryMovement $movement): string
    {
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        $from = $visible === null || in_array((int) $movement->from_location_id, $visible, true) ? $movement->fromLocation?->name : null;
        $to = $visible === null || in_array((int) $movement->to_location_id, $visible, true) ? $movement->toLocation?->name : null;
        if ($from && $to) return "{$from} → {$to}";
        return $to ?? $from ?? '—';
    }

    public function getAliasesProperty(): array
    {
        return $this->record->identities()->orderByDesc('times_confirmed')->get()->map(fn ($i) => [
            'id' => $i->id,
            'type' => $i->type,
            'value' => $i->value,
            'times' => $i->times_confirmed,
            'confidence' => round((float) $i->auto_confidence * 100),
            'last_seen' => $i->last_confirmed_at?->diffForHumans() ?? 'Never',
            'vendor_id' => $i->vendor_id,
        ])->toArray();
    }

    public function getCostHistoryProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        $events = [];

        // Lots are the authoritative receipt/cost records. Keep them in history,
        // but do not also show the per-unit opening movements for the same pallet
        // receipt or one delivery becomes 130 identical rows.
        foreach ($this->record->lots()->get() as $lot) {
            $events[] = [
                'date' => $lot->received_at ?? $lot->created_at ?? now(),
                'display' => ($lot->received_at ?? $lot->created_at)?->format('M d, Y g:i A') ?? '—',
                'type' => 'lot',
                'unit_cost' => (float) $lot->unit_cost,
                'qty' => (float) $lot->quantity,
                'source' => $lot->source,
                'note' => $lot->pallet_line_id ? 'Pallet receipt' : 'Lot received',
                'pallet_line_id' => $lot->pallet_line_id,
            ];
        }

        foreach ($this->record->movements()->with(['toLocation', 'lot'])->get() as $movement) {
            if (! in_array($movement->movement_type, ['opening', 'adjustment'], true)) {
                continue;
            }

            // A pallet receipt already has a lot above. Older receiving wrote one
            // opening movement per case/unit, so rendering those as well is the
            // "+1 a million times" history the UI is trying to avoid.
            if ($movement->movement_type === 'opening'
                && (str_starts_with((string) $movement->reason, 'Received via pallet #')
                    || $movement->reference_type === 'inventory_case'
                    || $movement->lot_id)) {
                continue;
            }

            $events[] = [
                'date' => $movement->created_at,
                'display' => $movement->created_at?->format('M d, Y g:i A') ?? '—',
                'type' => 'movement',
                'unit_cost' => $this->costForMovement($movement, $movement->lot),
                'qty' => (float) $movement->quantity,
                'source' => $movement->movement_type,
                'note' => $movement->reason ?? 'Stock ' . str_replace('_', ' ', $movement->movement_type),
                'pallet_line_id' => null,
            ];
        }

        foreach (\Spatie\Activitylog\Models\Activity::query()->whereMorphedTo('subject', $this->record)
            ->where('event', 'average_cost_adjusted')->with('causer')->latest('id')->limit(100)->get() as $adjustment) {
            $p = $adjustment->properties;
            $events[] = [
                'date' => $adjustment->created_at,
                'display' => $adjustment->created_at?->format('M d, Y g:i A') ?? '—',
                'type' => 'correction', 'unit_cost' => $p->get('new_cost'),
                'qty' => (float) $p->get('quantity'), 'source' => 'average_cost_adjustment',
                'note' => ($p->get('previous_cost') === null ? 'Unknown' : '$'.number_format((float) $p->get('previous_cost'), 4))
                    .' → $'.number_format((float) $p->get('new_cost'), 4).' · '.($adjustment->causer?->name ?? 'Unknown user').' · '.$p->get('reason'),
                'pallet_line_id' => null,
            ];
        }

        if (empty($events) && $this->record->unit_cost !== null) {
            $events[] = [
                'date' => $this->record->created_at ?? now(),
                'display' => $this->record->created_at?->format('M d, Y g:i A') ?? 'Initial setup',
                'type' => 'initial',
                'unit_cost' => (float) $this->record->unit_cost,
                'qty' => 0,
                'source' => 'initial_import',
                'note' => 'Initial product cost from import / item setup',
                'pallet_line_id' => null,
            ];
        }

        // Collapse identical legacy receipt/adjustment writes into one business
        // event. Pallet line id wins; otherwise same minute/source/note/cost is
        // treated as one operation. Quantity is summed, so 130 x +1 reads +130.
        return collect($events)
            ->groupBy(function (array $event): string {
                if ($event['pallet_line_id'] ?? null) {
                    return 'pallet-line|' . $event['pallet_line_id'];
                }

                $minute = $event['date']?->format('Y-m-d H:i') ?? 'unknown';
                $cost = $event['unit_cost'] === null ? 'unknown' : number_format((float) $event['unit_cost'], 4, '.', '');

                return implode('|', [$event['type'], $event['source'], $event['note'], $cost, $minute]);
            })
            ->map(function ($rows): array {
                $first = $rows->first();
                $first['qty'] = (float) $rows->sum('qty');
                $first['grouped'] = $rows->count();

                return $first;
            })
            ->sortByDesc(fn (array $event) => $event['date']?->getTimestamp() ?? 0)
            ->values()
            ->all();
    }

    private function costForMovement(\App\Models\InventoryMovement $movement, $lot): ?float
    {
        if ($movement->unit_cost !== null) return (float) $movement->unit_cost;
        if ($lot?->unit_cost) return (float) $lot->unit_cost;

        if ($movement->reference_type === 'inventory_case' && $movement->reference_id) {
            $lineCost = \App\Models\InventoryCase::with('palletLine')->find($movement->reference_id)?->palletLine?->unit_cost;
            if ($lineCost !== null) return (float) $lineCost;
        }
        return null;
    }

    public function getCostBreakdownProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        return app(InventoryCostService::class)->getCostBreakdown($this->record);
    }

    public function getCostTrendProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        return app(InventoryCostService::class)->getCostTrend($this->record, 15);
    }

    public function getInventoryValueProperty(): float
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return (float) $this->record->stock->sum('quantity') * (float) $this->record->effectiveCost();
        return app(InventoryCostService::class)->calculateInventoryValue($this->record);
    }

    public function getCostMetricsProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        $breakdown = $this->getCostBreakdownProperty();
        // Lowest / highest recorded: every unit cost a lot was ever opened at
        // (sold-out waves included), not per-vendor averages — two waves at
        // $12 and $50 with no vendor used to collapse into one $31 "average"
        // shown as both the lowest and the highest.
        $costs = $this->record->lots()->where('unit_cost', '>', 0)->pluck('unit_cost')->map(fn ($c) => (float) $c)->all();
        if (empty($costs) && $this->record->unit_cost !== null) $costs[] = (float) $this->record->unit_cost;

        return [
            'current_average_cost' => (float) ($this->record->costBasis() ?? 0),
            'inventory_value' => $this->getInventoryValueProperty(),
            'min_cost' => !empty($costs) ? min($costs) : 0,
            'max_cost' => !empty($costs) ? max($costs) : 0,
            'vendor_count' => count($breakdown),
            'total_units_received' => (float) $this->record->total_units_received,
            'current_stock' => (float) $this->record->totalQuantity(),
        ];
    }

    public function getCostAnalysisProperty(): array
    {
        if (\App\Support\InventoryVisibility::isLimited(auth()->user())) return [];
        $lots = $this->record->lots()->with('receivingSession.vendor')->get();
        $byVendor = [];
        $totalInvested = 0;
        $activeLotDetails = [];

        foreach ($lots as $lot) {
            $vendor = $lot->receivingSession?->vendor?->name ?? 'Unknown Vendor';
            $lotCost = (float) $lot->quantity * (float) $lot->unit_cost;
            $totalInvested += $lotCost;
            if (!isset($byVendor[$vendor])) $byVendor[$vendor] = ['vendor' => $vendor, 'total_units' => 0, 'total_cost' => 0, 'avg_unit_cost' => 0, 'lots_count' => 0];
            $byVendor[$vendor]['total_units'] += (float) $lot->quantity;
            $byVendor[$vendor]['total_cost'] += $lotCost;
            $byVendor[$vendor]['lots_count'] += 1;
            $byVendor[$vendor]['avg_unit_cost'] = $byVendor[$vendor]['total_units'] > 0 ? $byVendor[$vendor]['total_cost'] / $byVendor[$vendor]['total_units'] : 0;

            if ($lot->status === 'active') {
                $activeLotDetails[] = [
                    'vendor' => $vendor,
                    'received_at' => $lot->received_at?->format('M d, Y'),
                    'quantity' => (float) $lot->quantity,
                    'remaining' => (float) $lot->remaining_quantity,
                    'unit_cost' => (float) $lot->unit_cost,
                    'total_cost' => $lotCost,
                    'pct_of_stock' => $this->record->totalQuantity() > 0 ? round((($lot->remaining_quantity / $this->record->totalQuantity()) * 100), 1) : 0,
                ];
            }
        }

        usort($activeLotDetails, fn ($a, $b) => $b['total_cost'] <=> $a['total_cost']);
        usort($byVendor, fn ($a, $b) => $b['total_cost'] <=> $a['total_cost']);
        $currentStock = (float) $this->record->totalQuantity();
        $currentAverage = (float) ($this->record->costBasis() ?? 0);
        $currentValue = $currentStock * $currentAverage;

        return [
            'total_invested' => $totalInvested,
            'current_value' => $currentValue,
            'current_avg_cost' => $currentAverage,
            'current_stock' => $currentStock,
            'by_vendor' => array_values($byVendor),
            'active_lots' => $activeLotDetails,
            'weighted_avg_cost' => $currentAverage,
        ];
    }

    public function canAdjustAverageCost(): bool
    {
        return InventoryItemResource::canEdit($this->record)
            && ! \App\Support\InventoryVisibility::isLimited(auth()->user());
    }

    public function averageCostAdjustmentPreview(): array
    {
        $this->record->refresh();
        return ['cost' => $this->record->costBasis(),
            'quantity' => (float) $this->record->stock()->sum('quantity')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->label('Edit')->icon('heroicon-o-pencil')->url(InventoryItemResource::getUrl('edit', ['record' => $this->record]))->color('gray')->visible(fn () => InventoryItemResource::canEdit($this->record)),
            Action::make('adjust_average_cost')
                ->label('Adjust Average Cost')->icon('heroicon-o-calculator')->color('warning')
                ->visible(fn () => $this->canAdjustAverageCost())
                ->modalHeading('Adjust average cost')
                ->modalDescription('Revalues the stock currently on hand, not the stock count or selling price. Active lot costs are corrected; historical movements are not rewritten. A reason and before/after values are recorded.')
                ->modalSubmitActionLabel('Apply cost correction')
                ->fillForm(function (): array {
                    $preview = $this->averageCostAdjustmentPreview();
                    return ['new_cost' => $preview['cost'], 'expected_cost' => $preview['cost'], 'expected_quantity' => $preview['quantity']];
                })
                ->form([
                    \Filament\Forms\Components\Hidden::make('expected_cost'),
                    \Filament\Forms\Components\Hidden::make('expected_quantity'),
                    TextInput::make('new_cost')->label('Corrected average cost')->numeric()->required()->minValue(0)->maxValue(999999.9999)->step(0.0001)->prefix('$')->live(debounce: 400)
                        ->helperText(function (Get $get): string {
                            $qty = (float) $get('expected_quantity');
                            $old = $get('expected_cost');
                            $new = $get('new_cost');
                            $prior = $old === null ? 'Unknown' : '$'.number_format((float) $old, 4);
                            return number_format($qty, 2).' units on hand · Current cost: '.$prior.' · Current value: '.($old === null ? 'Unknown' : '$'.number_format($qty * (float) $old, 2))
                                .' · New value: '.(is_numeric($new) ? '$'.number_format($qty * (float) $new, 2) : 'Enter a cost');
                        }),
                    Textarea::make('reason')->label('Reason for correction')->required()->maxLength(500),
                ])
                ->action(function (array $data): void {
                    abort_unless($this->canAdjustAverageCost(), 403);
                    try {
                        $result = app(\App\Services\InventoryAverageCostAdjustment::class)->adjust(
                            $this->record, (float) $data['new_cost'], (string) $data['reason'],
                            isset($data['expected_cost']) ? (float) $data['expected_cost'] : null, (float) $data['expected_quantity']
                        );
                        $this->record->refresh();
                        $this->loadRelations();
                        Notification::make()->title('Average cost adjusted')->body('New average: $'.number_format($result['new_cost'], 4).'. Stock quantities are unchanged.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Cost not adjusted')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('add_stock')
                ->label('Add Stock')->icon('heroicon-o-plus-circle')->color('primary')
                ->visible(fn () => InventoryItemResource::canManageStock())
                ->modalWidth('md')
                ->modalHeading('Add Stock')
                ->modalDescription(fn () => $this->record->name)
                ->modalSubmitActionLabel('Add Stock')
                ->fillForm(fn () => [
                    'quantity' => 1,
                    'unit_cost' => null,
                    'location_id' => $this->record->stock()->where('quantity', '>', 0)->whereIn('inventory_location_id', \App\Support\StockGate::changeableIds(auth()->user()))->orderByDesc('quantity')->value('inventory_location_id') ?? InventoryLocation::defaultReceivingId(),
                    'received_at' => now()->toDateString(),
                    'movement_type' => 'opening',
                ])
                ->form(InventoryItemResource::addStockFields())
                ->action(function (array $data): void {
                    abort_unless(InventoryItemResource::canManageStock(), 403);
                    $location = InventoryItemResource::bookAddStock($this->record, $data);
                    Notification::make()->title('Stock added')->body(rtrim(rtrim(number_format((float) $data['quantity'], 2), '0'), '.') . ' added at ' . $location->name . '.')->success()->send();
                    $this->record->load('stock.location');
                }),
            \Filament\Actions\ActionGroup::make([
                InventoryItemResource::deleteItemAction()->record($this->record),
            ])->icon('heroicon-m-ellipsis-vertical')->tooltip('More')->color('gray')->visible(fn () => InventoryItemResource::canDeleteAny()),
        ];
    }
}
