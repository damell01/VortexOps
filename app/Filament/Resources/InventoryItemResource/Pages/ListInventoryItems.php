<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Filament\Pages\ImportInventorySheet;
use App\Filament\Pages\InventoryScanner;
use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\PalletResource;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\ProductIdentity;
use App\Models\Vendor;
use App\Services\InventoryService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

class ListInventoryItems extends ListRecords
{
    use \App\Filament\Concerns\DownloadsTableCsv;
    use \App\Filament\Concerns\FiltersInventoryLocation;

    protected static string $resource = InventoryItemResource::class;

    /** Default to Main; honor a permitted warehouse selection without changing any stock. */
    protected bool $inventoryPageLocationResolved = false;
    protected ?int $inventoryPageLocationMemo = null;

    public function inventoryPageLocationId(): ?int
    {
        if ($this->inventoryPageLocationResolved) {
            return $this->inventoryPageLocationMemo;
        }
        $this->inventoryPageLocationResolved = true;
        return $this->inventoryPageLocationMemo = $this->resolveInventoryPageLocationId();
    }

    private function resolveInventoryPageLocationId(): ?int
    {
        $options = $this->inventoryLocationOptions();
        if ($this->inventoryLocation === 'all' && (\App\Support\InventoryVisibility::seesAllLocations(auth()->user()) || (auth()->user()?->isFulfillmentAdmin() && ! \App\Support\InventoryVisibility::isReadOnlyStreamer(auth()->user())))) return null;
        if ($this->inventoryLocation !== '' && ctype_digit($this->inventoryLocation)
            && array_key_exists((int) $this->inventoryLocation, $options)) {
            return (int) $this->inventoryLocation;
        }

        $user = auth()->user();
        $own = $user ? \App\Support\InventoryVisibility::ownLocationIds($user) : [];
        if ($own !== [] && \App\Support\InventoryVisibility::isReadOnlyStreamer($user)) {
            foreach ($own as $id) {
                if (array_key_exists((int) $id, $options)) return (int) $id;
            }
        }
        $main = InventoryLocation::mainId();
        if ($main !== null && array_key_exists((int) $main, $options)) return (int) $main;
        return $options === [] ? null : (int) array_key_first($options);
    }

    protected ?array $statsMemo = null;

    #[Url(as: 'stock')]
    public ?string $stockHealth = null;

    #[Url(as: 'view')]
    public string $viewMode = 'catalog';

    #[Url(as: 'q')]
    public string $catalogSearch = '';

    #[Url(as: 'sort')]
    public string $catalogSort = 'name';

    #[Url(as: 'perPage')]
    public int $catalogPerPage = 50;

    public int $catalogPage = 1;
    public int $catalogVisible = 24;

    public ?int $barcodeScanTargetId = null;
    public ?string $barcodeScanTargetName = null;
    public ?int $quickStockScanTargetId = null;
    public ?string $quickStockScanTargetName = null;
    public ?int $selectedStockProductId = null;

    /** Card-view selection for bulk delete. Ids as strings: that is what checkbox wire:model sends. */
    public array $selectedItems = [];

    #[\Livewire\Attributes\Locked]
    public array $stockResetProductIds = [];
    /** The location a selected reset clears, fixed when its confirmation opens. */
    #[\Livewire\Attributes\Locked]
    public ?int $stockResetLocationId = null;

    /**
     * "Select all" means every item matching the current search and stock
     * filter — not just the cards loaded so far. Resolved from the query when
     * the delete runs, so it covers items the page has never drawn.
     */
    public bool $selectAllMatching = false;

    public function getView(): string { return 'filament.resources.inventory-item-resource.pages.list-inventory-items'; }
    public function getTitle(): string { return 'All Inventory'; }
    public function getHeading(): string { return ''; }
    public function getSubheading(): ?string { return null; }
    public function getBreadcrumbs(): array { return []; }

    protected function getTableQuery(): ?\Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getTableQuery();
        if ($query) $query = $this->filterInventoryItemsByLocation($query);
        if (! $query || ! $this->stockHealth) return $query;

        // Each product's stock total at the shown location(s), worked out once
        // in one grouped pass over inventory_stock and joined in. Filtering on
        // the per-product sum with GROUP BY products.id + HAVING made the
        // database total and sort every product row first (~4s per click).
        // Same totals as the stock_sum_quantity the cards show.
        $location = $this->inventoryPageLocationId();
        $allowed = $location === null ? \App\Support\InventoryVisibility::locationIdsFor(auth()->user()) : null;
        $totals = \Illuminate\Support\Facades\DB::table('inventory_stock')
            ->selectRaw('inventory_item_id, SUM(quantity) as qty')
            ->when($location !== null, fn ($q) => $q->where('inventory_location_id', $location))
            ->when($location === null && $allowed !== null, fn ($q) => $q->whereIn('inventory_location_id', $allowed ?: [0]))
            ->groupBy('inventory_item_id');
        $query->leftJoinSub($totals, 'vx_stock_totals', 'vx_stock_totals.inventory_item_id', '=', 'products.id');
        $qty = 'COALESCE(vx_stock_totals.qty, 0)';

        return match ($this->stockHealth) {
            'out' => $query->whereRaw("{$qty} <= 0"),
            'low' => $query->whereNotNull('products.reorder_level')->whereRaw("{$qty} > 0 AND {$qty} <= products.reorder_level"),
            'in' => $query->whereRaw("{$qty} > 0 AND (products.reorder_level IS NULL OR {$qty} > products.reorder_level)"),
            default => $query,
        };
    }

    private function catalogQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = $this->getFilteredTableQuery()->reorder();
        $shown = array_filter([$this->inventoryPageLocationId()]);
        // The location filter already configures stock eager loading. Replace
        // it with one explicit relation load for cards; avoid redundant nested
        // eager-load definitions and fetching stock from other warehouses.
        if ($this->inventoryLocation === 'all' && (\App\Support\InventoryVisibility::seesAllLocations(auth()->user()) || (auth()->user()?->isFulfillmentAdmin() && ! \App\Support\InventoryVisibility::isReadOnlyStreamer(auth()->user())))) {
            $allowed = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
            $query->with(['stock' => fn ($q) => $q->when($allowed !== null, fn ($q) => $q->whereIn('inventory_location_id', $allowed))->with('location')]);
        } else {
            $query->with(['stock' => fn ($q) => $q->whereIn('inventory_location_id', $shown)->with('location')]);
        }

        if (filled($this->catalogSearch)) {
            $term = '%' . trim($this->catalogSearch) . '%';
            $query->where(function ($search) use ($term) {
                $search->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term)
                    ->orWhere('upc', 'like', $term)
                    ->orWhere('brand', 'like', $term)
                    ->orWhere('category', 'like', $term);
            });
        }

        $query = match ($this->catalogSort) {
            'value' => $query->orderByDesc('stock_sum_quantity')->orderBy('name'),
            'qty' => $query->orderByDesc('stock_sum_quantity')->orderBy('name'),
            'newest' => $query->latest('products.created_at'),
            default => $query->orderBy('name'),
        };

        return $query;
    }

    /**
     * Fulfillment users only need a read-only product directory. Avoid the
     * stock sums, movement subqueries and warehouse health aggregates used
     * by the full inventory management workspace.
     */
    private function fulfillmentDirectoryQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = \App\Models\Product::query();
        if (filled($this->catalogSearch)) {
            $term = '%' . trim($this->catalogSearch) . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)
                ->orWhere('sku', 'like', $term)
                ->orWhere('barcode', 'like', $term)
                ->orWhere('upc', 'like', $term));
        }

        return match ($this->catalogSort) {
            'newest' => $query->orderByDesc('created_at')->orderBy('id'),
            // Highest cost = the average of what is on hand (list cost until first received).
            'value' => $query->orderByRaw('CASE WHEN COALESCE(average_cost, 0) > 0 THEN average_cost ELSE COALESCE(unit_cost, 0) END DESC')->orderBy('id'),
            default => $query->orderBy('name')->orderBy('id'),
        };
    }

    #[Computed]
    public function fulfillmentDirectoryItems(): Collection
    {
        abort_unless(auth()->user()?->isFulfillment() || auth()->user()?->isFulfillmentAdmin(), 403);

        return $this->fulfillmentDirectoryQuery()
            ->offset((max(1, $this->catalogPage) - 1) * $this->catalogVisible)
            ->limit($this->catalogVisible)
            ->get();
    }

    #[Computed]
    public function fulfillmentDirectoryTotal(): int
    {
        abort_unless(auth()->user()?->isFulfillment() || auth()->user()?->isFulfillmentAdmin(), 403);

        return $this->fulfillmentDirectoryQuery()->reorder()->count();
    }

    #[Computed]
    public function catalogItems(): Collection
    {
        // One correlated subquery for the visible cards, not a query per SKU.
        // Only receipts into a location the viewer can see count as new stock.
        $query = $this->catalogQuery();
        $visible = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        if ($this->inventoryLocation !== 'all') {
            $selectedLocation = $this->inventoryPageLocationId();
            $visible = $selectedLocation ? array_values(array_intersect($visible ?? [$selectedLocation], [$selectedLocation])) : [];
        }
        // MAX() rather than ORDER BY created_at DESC LIMIT 1: MySQL answered the
        // latter by walking the whole movements table backwards on its date index
        // once per card (3 s on production); MAX uses (inventory_item_id, created_at).
        $query->addSelect(['last_receipt_at' => \App\Models\InventoryMovement::query()
            ->selectRaw('MAX(created_at)')
            ->whereColumn('inventory_item_id', 'products.id')
            ->whereNull('from_location_id')
            ->whereNotNull('to_location_id')
            ->when($visible !== null, fn ($q) => $q->whereIn('to_location_id', $visible))]);
        return $query->offset((max(1, $this->catalogPage) - 1) * $this->catalogVisible)->limit($this->catalogVisible)->get();
    }

    #[Computed]
    public function catalogTotal(): int
    {
        // With no text search, the health tiles have already counted every
        // product in the selected warehouse. Reuse that aggregate instead of
        // executing another grouped stock-sum subquery for every filter click.
        // Keep the existing query for searches, whose count is search-specific.
        if (blank($this->catalogSearch)) {
            $stats = $this->getStats();
            $key = in_array($this->stockHealth, ['in', 'low', 'out'], true) ? $this->stockHealth : null;
            foreach ($stats as $stat) {
                if ($stat['key'] === $key) {
                    return (int) str_replace(',', '', (string) $stat['value']);
                }
            }
        }

        return \Illuminate\Support\Facades\DB::query()
            ->fromSub($this->catalogQuery()->reorder()->toBase(), 'matching_inventory')->count();
    }

    public function filterStock(?string $status): void
    {
        $startedAt = microtime(true);
        $this->stockHealth = $this->stockHealth === $status ? null : $status;
        $this->catalogPage = 1;
        $this->clearSelection();
        $this->resetPage();
        unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);
        // Measure only the action itself here; the Livewire render and SQL
        // queries run afterward and are captured by request-level monitoring.
        if (config('app.debug')) {
            \Illuminate\Support\Facades\Log::debug('Inventory stock filter action', [
                'filter' => $this->stockHealth,
                'action_ms' => round((microtime(true) - $startedAt) * 1000, 1),
            ]);
        }
    }

    public function setViewMode(string $mode): void
    {
        $this->viewMode = in_array($mode, ['catalog', 'table'], true) ? $mode : 'catalog';
    }

    public function updatedCatalogSearch(): void
    {
        $this->clearSelection();
        $this->catalogPage = 1;
        unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);
    }

    public function updatedCatalogSort(): void
    {
        $this->catalogPage = 1;
        unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);
    }

    public function setCatalogPage(int $page): void
    {
        $fulfillmentOnly = auth()->user()?->isFulfillment() || auth()->user()?->isFulfillmentAdmin();
        $total = $fulfillmentOnly ? $this->fulfillmentDirectoryTotal : $this->catalogTotal;
        $totalPages = max(1, (int) ceil($total / $this->catalogVisible));
        $this->catalogPage = max(1, min($page, $totalPages));
        unset($this->catalogItems, $this->fulfillmentDirectoryItems);
    }

    public function setCatalogPageSize(int $size): void
    {
        $this->catalogVisible = in_array($size, [12, 24, 48], true) ? $size : 24;
        $this->catalogPage = 1;
        unset($this->catalogItems);
    }

    public function clearCatalogSearch(): void
    {
        $this->catalogSearch = '';
        $this->clearSelection();
        unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);
    }

    public function getStats(): array
    {
        if ($this->statsMemo !== null) return $this->statsMemo;

        // Aggregate stock health in SQL instead of hydrating every inventory item
        // and its stock sum on every Livewire refresh.
        // Keep the withSum projection intact: selecting columns after withSum
        // can drop stock_sum_quantity and cause a SQL 500 in the stats query.
        $base = $this->filterInventoryItemsByLocation(InventoryItemResource::getEloquentQuery())->reorder();
        $rows = \Illuminate\Support\Facades\DB::query()
            ->fromSub($base->toBase(), 'inventory_health')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN stock_sum_quantity > 0 THEN stock_sum_quantity ELSE 0 END) as units')
            ->selectRaw('SUM(CASE WHEN COALESCE(stock_sum_quantity, 0) <= 0 THEN 1 ELSE 0 END) as out_count')
            ->selectRaw('SUM(CASE WHEN stock_sum_quantity > 0 AND reorder_level IS NOT NULL AND stock_sum_quantity <= reorder_level THEN 1 ELSE 0 END) as low_count')
            ->first();
        $total = (int) ($rows->total ?? 0);
        $units = (float) ($rows->units ?? 0);
        $out = (int) ($rows->out_count ?? 0);
        $low = (int) ($rows->low_count ?? 0);
        $in = max(0, $total - $out - $low);
        $percentage = fn (int $count): string => $total > 0
            ? number_format(($count / $total) * 100, 1) . '%'
            : '0.0%';

        return $this->statsMemo = [
            // Products, not units: 64 different products can be 412 boxes on
            // the shelf, and the box count is the one people carry in their head.
            ['key' => null, 'label' => 'Products', 'value' => number_format($total), 'percentage' => number_format($units) . ' ' . \Illuminate\Support\Str::plural('unit', (int) $units) . ' on hand', 'icon' => 'heroicon-o-cube', 'tone' => 'purple'],
            ['key' => 'in', 'label' => 'In Stock', 'value' => number_format($in), 'percentage' => $percentage($in), 'icon' => 'heroicon-o-check-circle', 'tone' => 'green'],
            ['key' => 'low', 'label' => 'Low Stock', 'value' => number_format($low), 'percentage' => $percentage($low), 'icon' => 'heroicon-o-exclamation-circle', 'tone' => 'amber'],
            ['key' => 'out', 'label' => 'Out of Stock', 'value' => number_format($out), 'percentage' => $percentage($out), 'icon' => 'heroicon-o-x-circle', 'tone' => 'red'],
        ];
    }

    public function startBarcodeScan(int $productId): void
    {
        abort_unless(InventoryItemResource::canManageStock(), 403);
        $product = Product::find($productId);
        if (! $product) return;

        $this->barcodeScanTargetId = $product->getKey();
        $this->barcodeScanTargetName = $product->name;
        $this->dispatch('open-camera-scanner', title: 'Scan barcode', helper: $product->name);
    }

    public function saveScannedBarcode(string $barcode): void
    {
        abort_unless(InventoryItemResource::canManageStock(), 403);
        $barcode = trim($barcode);
        $product = $this->barcodeScanTargetId ? Product::find($this->barcodeScanTargetId) : null;
        $this->barcodeScanTargetId = null;
        $name = $this->barcodeScanTargetName;
        $this->barcodeScanTargetName = null;

        if ($barcode === '' || ! $product) return;

        $clash = Product::where('barcode', $barcode)->whereKeyNot($product->getKey())->first();
        if ($clash) {
            Notification::make()
                ->title('That barcode is already in use')
                ->body($barcode . ' is on "' . $clash->name . '". Nothing was changed.')
                ->danger()
                ->send();
            return;
        }

        $previous = $product->barcode;
        $product->forceFill(['barcode' => $barcode])->save();

        Notification::make()
            ->title('Barcode saved')
            ->body(filled($previous) ? $name . ' — replaced ' . $previous . ' with ' . $barcode : $name . ' — ' . $barcode)
            ->success()
            ->send();
    }

    public function openQuickAddStock(int $productId): void
    {
        $record = InventoryItem::find($productId);

        if (! $record || ! InventoryItemResource::canEdit($record)) {
            Notification::make()
                ->title('Unable to add stock')
                ->body('This item is unavailable or you do not have permission to edit it.')
                ->danger()
                ->send();
            return;
        }

        $this->selectedStockProductId = $record->getKey();
        $this->quickStockScanTargetId = $record->getKey();
        $this->quickStockScanTargetName = $record->name;
        $this->mountAction('add_stock', ['product' => $record->getKey()]);
    }

    public function startQuickStockBarcodeScan(): void
    {
        if (! $this->quickStockScanTargetId) return;

        $this->dispatch(
            'open-camera-scanner',
            title: 'Scan item barcode',
            helper: $this->quickStockScanTargetName ?: 'Verify the item before adding stock',
        );
    }

    public function verifyQuickStockBarcode(string $barcode): void
    {
        $barcode = trim($barcode);
        $product = $this->quickStockScanTargetId ? Product::find($this->quickStockScanTargetId) : null;

        if ($barcode === '' || ! $product) return;

        $matches = in_array($barcode, array_filter([
            trim((string) $product->barcode),
            trim((string) $product->upc),
            trim((string) $product->sku),
        ]), true) || $product->identities()->where('value', $barcode)->exists();

        if (! $matches) {
            $other = Product::query()
                ->where('barcode', $barcode)
                ->orWhere('upc', $barcode)
                ->orWhere('sku', $barcode)
                ->first();

            Notification::make()
                ->title('Barcode does not match this item')
                ->body($other ? 'That scan belongs to "' . $other->name . '".' : 'Scanned ' . $barcode . ', but it is not assigned to ' . $product->name . '.')
                ->danger()
                ->send();
            return;
        }

        Notification::make()
            ->title('Item verified')
            ->body($product->name . ' — enter the quantity counted and save.')
            ->success()
            ->send();
    }

    public function selectAllMatchingItems(): void
    {
        $this->selectAllMatching = true;
        $this->selectedItems = [];
    }

    public function clearSelection(): void
    {
        $this->selectedItems = [];
        $this->selectAllMatching = false;
    }

    /** @return array<int, int> */
    private function bulkTargetIds(): array
    {
        if ($this->selectAllMatching) {
            // Keep the select withSum() adds (HAVING on stock_sum_quantity
            // needs it) but drop the card eager loads: only keys are needed.
            return $this->catalogQuery()->setEagerLoads([])->get()->modelKeys();
        }

        return array_values(array_filter(array_map('intval', $this->selectedItems)));
    }

    public function bulkSelectionCount(): int
    {
        return $this->selectAllMatching ? $this->catalogTotal : count($this->selectedItems);
    }

    /**
     * Card-view bulk delete: mountAction('bulkDeleteItems'). Same rules as the
     * table's "Delete selected" — items still holding stock are skipped unless
     * the write-off toggle is on, and everything goes through the deleter so
     * the inventory log and restore path are identical.
     */
    public function bulkDeleteItemsAction(): Action
    {
        return Action::make('bulkDeleteItems')
            ->label('Delete selected')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn () => InventoryItemResource::canDeleteAny())
            ->requiresConfirmation()
            ->modalHeading(fn () => 'Delete ' . number_format($this->bulkSelectionCount()) . ' selected ' . ($this->bulkSelectionCount() === 1 ? 'item' : 'items') . '?')
            ->modalDescription('Deleted items can be restored from the "Deleted items" filter in the table view.')
            ->modalSubmitActionLabel('Delete')
            ->schema([
                Toggle::make('write_off')->label('Also delete items that still have stock (write that stock off)')
                    ->helperText('Off: items with stock are skipped. On: their stock is set to 0 and recorded in the inventory log.'),
                Textarea::make('reason')->label('Reason (optional)')->rows(2),
            ])
            ->action(function (array $data): void {
                abort_unless(InventoryItemResource::canDeleteAny(), 403);

                $ids = $this->bulkTargetIds();
                $deleter = app(\App\Services\InventoryItemDeleter::class);
                $deleted = 0; $skipped = 0; $units = 0.0;

                foreach (InventoryItem::query()->whereKey($ids)->lazyById(200) as $record) {
                    try {
                        $units += $deleter->delete($record, (bool) ($data['write_off'] ?? false), $data['reason'] ?? null);
                        $deleted++;
                    } catch (\DomainException) {
                        $skipped++;
                    }
                }

                $this->selectedItems = [];
                $this->selectAllMatching = false;
                $this->statsMemo = null;
                unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);

                Notification::make()
                    ->title($deleted . ' item(s) deleted')
                    ->body(trim(($units > 0 ? rtrim(rtrim(number_format($units, 2), '0'), '.') . ' units written off. ' : '') . ($skipped > 0 ? "{$skipped} skipped — they still hold stock." : '')) ?: null)
                    ->{$skipped > 0 ? 'warning' : 'success'}()
                    ->send();
            });
    }

    /** Card "Delete" button: mountAction('deleteItem', ['product' => id]). */
    public function deleteItemAction(): Action
    {
        return InventoryItemResource::deleteItemAction();
    }

    public function addStockAction(): Action
    {
        return Action::make('add_stock')
            ->visible(fn (): bool => InventoryItemResource::canManageStock())
            ->authorize(fn (): bool => InventoryItemResource::canManageStock())
            ->label('Add Stock')
            ->icon('heroicon-o-plus-circle')
            ->color('primary')
            ->modalWidth('md')
            ->modalHeading('Add Stock')
            ->modalDescription(fn (array $arguments) => InventoryItem::find($arguments['product'] ?? null)?->name)
            ->modalSubmitActionLabel('Add Stock')
            ->mountUsing(function ($form, array $arguments): void {
                $record = InventoryItem::find($arguments['product'] ?? null);
                $this->selectedStockProductId = $record?->getKey();
                $this->quickStockScanTargetId = $record?->getKey();
                $this->quickStockScanTargetName = $record?->name;

                $mainLocationId = InventoryLocation::query()
                    ->where('status', 'active')
                    ->where('type', 'main_storage')
                    ->orderBy('id')
                    ->value('id');

                $mainLocationId ??= InventoryLocation::query()
                    ->where('status', 'active')
                    ->where('name', 'Main Warehouse')
                    ->value('id');

                $mainLocationId ??= InventoryLocation::defaultReceivingId();
                $changeable = \App\Support\StockGate::changeableIds(auth()->user());
                if (! in_array((int) $mainLocationId, $changeable, true)) $mainLocationId = $changeable[0] ?? null;

                $form->fill([
                    'location_id' => $mainLocationId,
                    'quantity' => 1,
                    'unit_cost' => null,
                    'received_at' => now()->toDateString(),
                    'movement_type' => 'opening',
                ]);
            })
            ->form([
                ...InventoryItemResource::addStockFields(fn () => $this->startQuickStockBarcodeScan()),
                \Filament\Schemas\Components\Section::make('Barcode & Photo')
                    ->description('Optional. Add another barcode without replacing the current one, or add/change the product photo.')
                    ->schema([
                        TextInput::make('additional_barcode')
                            ->label('Add another barcode')
                            ->placeholder('Scan or enter a new barcode')
                            ->maxLength(191)
                            ->helperText('The existing barcode stays linked. Leave blank to keep barcodes unchanged.'),
                        FileUpload::make('new_item_photo')
                            ->label('Add / Change Photo')
                            ->image()
                            ->imageEditor(false)
                            ->disk(Product::IMAGE_DISK)
                            ->directory('inventory-items')
                            ->visibility('public')
                            ->maxSize(5120)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->helperText('JPG, PNG or WebP, up to 5 MB. Leave blank to keep the current photo.'),
                    ])->columns(1),
            ])
            ->action(function (array $data, array $arguments): void {
                $record = InventoryItem::findOrFail((int) ($arguments['product'] ?? 0));
                abort_unless(InventoryItemResource::canManageStock(), 403);

                $extraBarcode = trim((string) ($data['additional_barcode'] ?? ''));
                if ($extraBarcode !== '') {
                    $conflict = Product::withTrashed()->whereKeyNot($record->getKey())
                        ->where(fn ($q) => $q->where('barcode', $extraBarcode)->orWhere('upc', $extraBarcode)->orWhere('sku', $extraBarcode))
                        ->exists()
                        || ProductIdentity::where('value', $extraBarcode)
                            ->whereIn('type', ProductIdentity::SCANNABLE_TYPES)
                            ->where('product_id', '!=', $record->getKey())->exists();
                    if ($conflict) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'mountedActionsData.0.additional_barcode' => 'This barcode is already assigned to another product.',
                        ]);
                    }
                }

                $location = InventoryItemResource::bookAddStock($record, $data);

                if ($extraBarcode !== '' && ! in_array($extraBarcode, array_filter([$record->barcode, $record->upc, $record->sku]), true)) {
                    ProductIdentity::firstOrCreate([
                        'product_id' => $record->getKey(),
                        'type' => ProductIdentity::TYPE_BARCODE,
                        'value' => $extraBarcode,
                    ]);
                }

                $newPhoto = $data['new_item_photo'] ?? null;
                if (is_array($newPhoto)) $newPhoto = reset($newPhoto);
                if (is_string($newPhoto) && $newPhoto !== '') {
                    $record->update(['image_path' => $newPhoto]);
                }

                $this->selectedStockProductId = null;
                $this->quickStockScanTargetId = null;
                $this->quickStockScanTargetName = null;
                $this->statsMemo = null;
                unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);

                Notification::make()
                    ->title('Stock added successfully')
                    ->body(number_format((float) $data['quantity']) . ' added to ' . $record->name . ' at ' . $location->name . '.')
                    ->success()
                    ->send();
            });
    }

    public function itemHistoryAction(): Action
    {
        return \App\Support\InventoryHistory::action();
    }

    public function resetAllCountsAction(): Action { return $this->stockResetAction(true); }
    public function resetSelectedCountsAction(): Action { return $this->stockResetAction(false); }

    public function stockResetLocationName(): string
    {
        return $this->stockResetLocationId
            ? (InventoryLocation::whereKey($this->stockResetLocationId)->value('name') ?? 'this location')
            : 'this location';
    }

    private function stockResetAction(bool $all): Action
    {
        $confirmation = $all ? \App\Services\InventoryCountReset::CONFIRMATION : \App\Services\InventoryCountReset::SELECTED_CONFIRMATION;
        return Action::make($all ? 'resetAllCounts' : 'resetSelectedCounts')->label($all ? 'Reset Location Stock' : 'Reset selected stock')->icon('heroicon-o-arrow-path')->color('danger')
            ->visible(fn () => \App\Services\InventoryCountReset::canReset(auth()->user()) && $this->inventoryPageLocationId() !== null)
            ->requiresConfirmation()->modalHeading(fn () => $all ? 'Reset all stock at '.$this->stockResetLocationName().' to zero?' : 'Reset stock at '.$this->stockResetLocationName().' for '.count($this->stockResetProductIds).' selected '.(count($this->stockResetProductIds) === 1 ? 'product' : 'products').'?')
            ->modalDescription($all
                ? 'All non-deleted products at this location, including inactive products. Search and channel filters do not limit this reset. Other locations are untouched. Products, receipts and past show/payroll records are kept. Each change is recorded in Inventory History.'
                : 'Only this location is reset. The same products keep their stock at every other location, and other products are not changed. Products, prices and history are kept.')
            ->modalSubmitActionLabel($all ? 'Reset location stock to 0' : 'Reset selected stock to 0')
            ->mountUsing(function (\Filament\Schemas\Schema $form) use ($all): void {
                abort_unless(\App\Services\InventoryCountReset::canReset(auth()->user()), 403);
                $this->stockResetProductIds = $all ? [] : $this->bulkTargetIds();
                $this->stockResetLocationId = $this->inventoryPageLocationId();
                if (! $all && ! $this->stockResetProductIds) throw \Illuminate\Validation\ValidationException::withMessages(['selection' => 'Select at least one product first.']);
                if ($this->stockResetLocationId === null) throw \Illuminate\Validation\ValidationException::withMessages(['selection' => 'Choose a location at the top of the page first. Stock resets clear one location at a time.']);
                $form->fill();
            })
            ->schema(array_values(array_filter([
                Textarea::make('reason')->label('Reason for reset')->required()->minLength(3)->maxLength(500)->rows(2),
                // A whole-location reset makes you type a phrase;
                // a selected reset is the reason plus the confirm click.
                $all ? TextInput::make('confirmation')->label('Type '.$confirmation.' to confirm')->required()->rule('in:'.$confirmation)->autocomplete(false) : null,
            ])))
            ->action(function (array $data) use ($all, $confirmation): void {
                abort_unless(\App\Services\InventoryCountReset::canReset(auth()->user()), 403);
                if ($this->stockResetLocationId === null || ! array_key_exists($this->stockResetLocationId, $this->inventoryLocationOptions())) throw \Illuminate\Validation\ValidationException::withMessages(['selection' => 'Choose an accessible location before resetting stock.']);
                $result = app(\App\Services\InventoryCountReset::class)->reset(auth()->user(), $all ? (string) ($data['confirmation'] ?? '') : $confirmation, $data['reason'], $all ? null : $this->stockResetProductIds, $this->stockResetLocationId);
                $this->statsMemo = null;
                $this->clearSelection();
                unset($this->catalogItems, $this->catalogTotal, $this->fulfillmentDirectoryItems, $this->fulfillmentDirectoryTotal);
                $this->resetTable();
                Notification::make()->title('Stock counts reset')->body($result['rows'].' stock rows across '.$result['locations'].' locations are now zero. Products and prices were kept.')->success()->send();
            });
    }

    protected function getHeaderActions(): array
    {
        // Keep page-level actions in the purple quick-action strip below.
        // The only Filament action retained here is the hidden modal action
        // used by each product card's Add Stock button.
        return InventoryItemResource::canManageStock() ? [
            $this->addStockAction()->extraAttributes(['class' => 'hidden']),
        ] : [];
    }
}

