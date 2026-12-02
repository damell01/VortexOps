<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasModuleAccess;
use App\Models\InventorySnapshot;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Services\InventoryVelocityService;
use App\Support\AdminModules;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Pages\Page;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use League\Csv\Writer;
use SplTempFileObject;
use App\Support\NavVisibility;

class InventoryReport extends Page
{
    use HasModuleAccess;

    protected static string $moduleSlug = 'inventory';

    protected static ?string $title = 'Inventory Report & Analytics';

    public string $activeTab = 'items';
    public string $reportDays = '30';
    public string $reportStart = '';
    public string $reportEnd = '';
    public int $reportPage = 1;
        public string $reportSearch = '';
    public string $reportCategory = '';
    public string $reportLocation = '';
    public string $reportStock = '';
    public string $reportSort = 'value';
    public bool $showReportFilters = false;
    public string $reportPriceMin = '';
    public string $reportPriceMax = '';
    public string $reportValueMin = '';
    public string $reportValueMax = '';

    protected ?array $viewerDataCache = null;

    public function mount(): void
    {
        $this->reportLocation = $this->defaultReportLocation();
    }

    private function defaultReportLocation(): string
    {
        $main = InventoryLocation::mainId();
        if ($main === null) return '';
        $location = InventoryLocation::visibleTo()->where('status', 'active')->find($main);
        if (! $location) return '';
        if (\App\Support\ChannelContext::isScoped()
            && (int) $location->whatnot_channel_id !== (int) \App\Support\ChannelContext::currentId()) return '';
        return $location->name;
    }

    public function getView(): string
    {
        return 'filament.pages.inventory-report';
    }

    public static function getNavigationIcon(): string
    {
        return 'heroicon-o-chart-bar';
    }

    public static function getNavigationGroup(): string|null
    {
        return AdminModules::navigationGroupFor('inventory');
    }

    public static function getNavigationSort(): ?int
    {
        return 3;
    }

    public static function canAccess(): bool
    {
        // An explicit grant on Roles & Permissions is the answer; the rules
        // below are the fallback for roles that have no explicit list.
        if (\App\Support\RoleAccess::grants(static::class)) {
            return true;
        }

        // Was a bare `return true` — open to anyone, signed in or not, and
        // deaf to Roles & Permissions.
        return auth()->check()
            && ! \App\Support\NavVisibility::isHiddenForUser(static::class, auth()->user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        // Inventory Report is intentionally one of the few primary Inventory
        // destinations. Keep the existing per-role visibility settings intact.
        if (NavVisibility::isHiddenForUser(static::class, auth()->user())) {
            return false;
        }

        return static::canAccess();
    }

    /**
     * The page draws its own header (title, subtitle, scope and export in one
     * row, like every other report), so Filament's is switched off.
     */
    public function getHeading(): string
    {
        return '';
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    /** Every tab the report offers, in the order they're shown. */
    public const TABS = [
        'items' => 'Current Inventory',
        'valuation' => 'Valuation',
        'locations' => 'Locations',
        'low-stock' => 'Low Stock',
        'out-stock' => 'Out of Stock',
        'recent' => 'Recent Activity',
        'top-value' => 'Top Value',
        'moving' => 'Top Sold',
        'aging' => 'Idle',
    ];

    /** The "Uncategorized Items" figure opens the item list filtered to them. */
    public function showUncategorized(): void
    {
        $this->reportCategory = 'Uncategorized';
        $this->activeTab = 'items';
        $this->reportPage = 1;
        $this->viewerDataCache = null;
    }

    /** Header-sortable columns map onto the existing sort keys. */
    public function sortBy(string $sort): void
    {
        $this->reportSort = in_array($sort, ['value', 'qty', 'name', 'updated'], true) ? $sort : 'value';
        $this->viewerDataCache = null;
        $this->reportPage = 1;
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = array_key_exists($tab, self::TABS) ? $tab : 'items';
        $this->reportPage = 1;
    }

    public function toggleReportFilters(): void
    {
        $this->showReportFilters = ! $this->showReportFilters;
    }

    public function applyQuickReport(string $report): void
    {
        $this->reportPage = 1;
        $this->viewerDataCache = null;
        $this->reportSearch = '';
        $this->reportCategory = '';
        $this->reportLocation = $this->defaultReportLocation();
        $this->reportStock = '';
        $this->reportSort = 'value';

        $this->activeTab = match ($report) {
            'low-stock' => 'low-stock',
            'out-stock' => 'out-stock',
            'recent' => 'recent',
            'top-value' => 'top-value',
            'moving' => 'moving',
            'valuation' => 'valuation',
            'locations' => 'locations',
            'aging' => 'aging',
            default => 'items',
        };

        if ($report === 'current') $this->reportStock = 'in';
        if ($report === 'valuation') $this->reportSort = 'value';
    }

    public function resetReportFilters(): void
    {
        $this->reportPage = 1;
        $this->viewerDataCache = null;
        $this->reportSearch = '';
        $this->reportCategory = '';
        $this->reportLocation = '';
        $this->reportStock = '';
        $this->reportSort = 'value';
        $this->reportPriceMin = '';
        $this->reportPriceMax = '';
        $this->reportValueMin = '';
        $this->reportValueMax = '';
    }

    /**
     * Magic getter to support Livewire v3 property access for "Property" suffix methods.
     * Allows blade templates to access $this->stockHealth instead of calling the method.
     */
    public function __get($property): mixed
    {
        $methodName = 'get' . str_replace('_', '', ucwords($property, '_')) . 'Property';
        if (method_exists($this, $methodName)) {
            return $this->$methodName();
        }
        return parent::__get($property);
    }

    // ── Value Analysis ────────────────────────────────────────────

    public function getData(): array
    {
        $products = Product::query()
            ->where('is_active', true)
            ->when(\App\Support\ChannelContext::isScoped(), fn ($q) => $q->whereHas('stock', fn ($stock) => $stock->inChannelContext()))
            ->when($this->reportLocation !== '', fn ($q) => $q->whereHas('stock.location', fn ($l) => $l->whereRaw('TRIM(name) = ?', [trim($this->reportLocation)])))
            ->with(['stock' => fn ($q) => $q->inChannelContext()->when($this->reportLocation !== '', fn ($q) => $q->whereHas('location', fn ($l) => $l->whereRaw('TRIM(name) = ?', [trim($this->reportLocation)])))->with('location')])
            ->withMax(['movements' => fn ($q) => $q->inChannelContext()], 'created_at')
            ->get();

        $now = time();
        $items = $products->map(function (Product $product) use ($now) {
            // Plain loops: this runs once per product in the catalogue, and the
            // collection pipelines it replaces were most of the page's time.
            $quantity = 0.0;
            $inStockAt = [];
            $allAt = [];
            foreach ($product->stock as $stock) {
                $quantity += (float) $stock->quantity;
                $name = $stock->location?->name;
                if ($name === null || $name === '') continue;
                $allAt[$name] = true;
                if ((float) $stock->quantity > 0) $inStockAt[$name] = true;
            }
            $quantity = max(0, $quantity);
            $cost = (float) ($product->average_cost ?? 0);
            $lastMoved = $product->movements_max_created_at ?? $product->created_at;

            return [
                'id' => $product->id,
                'sku' => $this->sanitizeUtf8($product->sku ?: '—'),
                'name' => $this->sanitizeUtf8($product->name),
                'category' => $this->sanitizeUtf8($product->category ?: 'Uncategorized'),
                'image_url' => $product->imageUrl(),
                'has_image' => $product->hasImage(),
                'quantity' => $quantity,
                'unit_cost' => $cost,
                'total_value' => $quantity * $cost,
                'reorder_level' => (float) ($product->reorder_level ?? 0),
                'is_low_stock' => $quantity > 0 && $product->reorder_level !== null && $quantity <= (float) $product->reorder_level,
                'is_out_stock' => $quantity <= 0,
                'locations' => implode(', ', array_keys($inStockAt)) ?: '—',
                'location_names' => array_keys($allAt),
                'updated_at' => $product->updated_at,
                'idle_days' => $lastMoved ? (int) max(0, intdiv($now - strtotime((string) $lastMoved), 86400)) : 0,
            ];
        });

        $onHand = $items->where('quantity', '>', 0)->values();
        $totalQuantity = (float) $onHand->sum('quantity');
        $totalValue = (float) $onHand->sum('total_value');

        $trend = InventorySnapshot::query()
            ->whereBetween('snapshot_date', [$this->periodStart(), $this->periodEnd()])
            ->orderBy('snapshot_date')
            ->get()
            ->groupBy(fn ($snapshot) => $snapshot->snapshot_date->format('Y-m-d'))
            ->map(fn ($rows) => $rows->last())
            ->values()
            ->map(fn ($snapshot) => [
                'date' => $snapshot->snapshot_date->format('M d'),
                'value' => $snapshot->visibleValueFor(auth()->user()),
            ])->filter(fn ($point) => $point['value'] !== null)->values();

        // The same stock rows the products above were loaded with (same
        // channel and location constraints) — re-querying them, with every
        // product again, cost as much as the first load.
        $stockRows = $products
            ->flatMap(fn (Product $product) => $product->stock
                ->filter(fn ($stock) => (float) $stock->quantity > 0)
                ->each(fn ($stock) => $stock->setRelation('item', $product)))
            ->groupBy(fn ($stock) => $stock->location?->name ?: 'Unknown');

        $locationsByItem = $stockRows->map(fn ($rows) => $rows->map(fn ($stock) => [
            'item_id' => $stock->inventory_item_id,
            'quantity' => (float) $stock->quantity,
            'value' => (float) $stock->quantity * (float) ($stock->item?->average_cost ?? 0),
        ])->all())->all();

        $locations = $stockRows
            ->map(function ($rows, $name) {
                return [
                    'name' => $name,
                    'quantity' => (float) $rows->sum('quantity'),
                    'value' => (float) $rows->sum(fn ($stock) => (float) $stock->quantity * (float) ($stock->item?->average_cost ?? 0)),
                ];
            })->sortByDesc('quantity')->values();

        return [
            'summary' => [
                'value' => $totalValue,
                'items' => $products->count(),
                'in_stock_items' => $onHand->count(),
                'quantity' => $totalQuantity,
                'avg_cost' => $totalQuantity > 0 ? $totalValue / $totalQuantity : 0,
                'low_stock' => $items->where('is_low_stock', true)->count(),
                'out_stock' => $items->where('is_out_stock', true)->count(),
                'uncategorized' => $items->where('category', 'Uncategorized')->count(),
            ],
            'trend' => $trend,
            'locations' => $locations,
            'locations_by_item' => $locationsByItem,
            'location_options' => InventoryLocation::visibleTo()->when(\App\Support\ChannelContext::isScoped(), fn ($q) => $q->where('whatnot_channel_id', \App\Support\ChannelContext::currentId()))->orderBy('name')->pluck('name'),
            'items' => $items,
            'category_breakdown' => $onHand->groupBy('category')->map(function ($rows, $category) {
                return [
                    'name' => $category ?: 'Uncategorized',
                    'quantity' => (float) $rows->sum('quantity'),
                    'value' => (float) $rows->sum('total_value'),
                ];
            })->sortByDesc('quantity')->values(),
            'categories' => $products->pluck('category')->filter()->unique()->sort()->values(),
        ];
    }

    public function getViewerData(): array
    {
        $data = $this->viewerDataCache ??= $this->getData();
        $items = collect($data['items']);

        if ($this->reportSearch !== '') {
            $needle = mb_strtolower($this->reportSearch);
            $items = $items->filter(fn ($item) => str_contains(mb_strtolower($item['name'].' '.$item['sku']), $needle));
        }
        if ($this->reportCategory !== '') {
            $items = $items->where('category', $this->reportCategory);
        }
        if ($this->reportLocation !== '') {
            $items = $items->filter(fn ($item) => in_array(trim($this->reportLocation), array_map('trim', $item['location_names']), true));
        }
        if ($this->reportStock !== '') {
            $items = match ($this->reportStock) {
                'in' => $items->where('quantity', '>', 0),
                'low' => $items->where('is_low_stock', true),
                'out' => $items->where('is_out_stock', true),
                default => $items,
            };
        }

        if ($this->reportPriceMin !== '') $items = $items->where('unit_cost', '>=', (float) $this->reportPriceMin);
        if ($this->reportPriceMax !== '') $items = $items->where('unit_cost', '<=', (float) $this->reportPriceMax);
        if ($this->reportValueMin !== '') $items = $items->where('total_value', '>=', (float) $this->reportValueMin);
        if ($this->reportValueMax !== '') $items = $items->where('total_value', '<=', (float) $this->reportValueMax);

        $items = match ($this->reportSort) {
            'name' => $items->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE),
            'qty' => $items->sortByDesc('quantity'),
            'updated' => $items->sortByDesc('updated_at'),
            default => $items->sortByDesc('total_value'),
        };

        $onHand = $items->where('quantity', '>', 0);
        $quantity = (float) $onHand->sum('quantity');
        $value = (float) $onHand->sum('total_value');
        $data['summary'] = ['value' => $value, 'items' => $items->count(), 'in_stock_items' => $onHand->count(),
            'quantity' => $quantity, 'avg_cost' => $quantity > 0 ? $value / $quantity : 0,
            'low_stock' => $items->where('is_low_stock', true)->count(), 'out_stock' => $items->where('is_out_stock', true)->count(),
            'uncategorized' => $items->where('category', 'Uncategorized')->count()];
        // Locations follow the item filters too, so the Locations tab agrees
        // with the stat cards above it.
        $ids = $items->pluck('id')->all();
        $data['locations'] = collect($data['locations_by_item'] ?? [])
            ->map(fn ($rows, $name) => ['name' => $name,
                'quantity' => (float) collect($rows)->whereIn('item_id', $ids)->sum('quantity'),
                'value' => (float) collect($rows)->whereIn('item_id', $ids)->sum('value'),
                'items' => collect($rows)->whereIn('item_id', $ids)->pluck('item_id')->unique()->count()])
            ->filter(fn ($row) => $row['quantity'] > 0)
            ->sortByDesc('value')->values();
        $data['category_breakdown'] = $onHand->groupBy('category')->map(fn ($rows, $name) => [
            'name' => $name, 'quantity' => (float) $rows->sum('quantity'), 'value' => (float) $rows->sum('total_value'),
            'items' => $rows->count(),
        ])->sortByDesc('value')->values();
        $data['items'] = $items->values();
        return $data;
    }

    private function hasValidCustomPeriod(): bool
    {
        if ($this->reportDays !== 'custom' || $this->reportStart === '' || $this->reportEnd === '') return false;
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['reportStart' => $this->reportStart, 'reportEnd' => $this->reportEnd],
            ['reportStart' => 'required|date_format:Y-m-d|before_or_equal:reportEnd',
                'reportEnd' => 'required|date_format:Y-m-d|before_or_equal:today'],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $field => $messages) $this->addError($field, $messages[0]);
            return false;
        }
        $this->resetErrorBag(['reportStart', 'reportEnd']);
        return true;
    }

    public function periodStart(): \Illuminate\Support\Carbon
    {
        if ($this->hasValidCustomPeriod()) {
            return \Illuminate\Support\Carbon::parse($this->reportStart)->startOfDay();
        }
        $days = in_array($this->reportDays, ['7', '30', '90'], true) ? (int) $this->reportDays : 30;
        return now()->subDays($days - 1)->startOfDay();
    }

    public function periodEnd(): \Illuminate\Support\Carbon
    {
        if ($this->hasValidCustomPeriod()) {
            return \Illuminate\Support\Carbon::parse($this->reportEnd)->endOfDay();
        }
        return now();
    }

    public function periodDays(): int
    {
        return (int) $this->periodStart()->diffInDays($this->periodEnd()->copy()->startOfDay()) + 1;
    }

    public function updated($property): void
    {
        $this->viewerDataCache = null;
        if ($property !== 'reportPage') $this->reportPage = 1;
    }

    public function changeReportPage(int $page): void
    {
        $this->reportPage = max(1, $page);
    }

    public function getReportItems()
    {
        $items = collect($this->getViewerData()['items']);
        return match ($this->activeTab) {
            'low-stock' => $items->where('is_low_stock', true)->values(),
            'out-stock' => $items->where('is_out_stock', true)->values(),
            'top-value' => $items->where('quantity', '>', 0)->sortByDesc('total_value')->values(),
            'aging' => $items->where('quantity', '>', 0)->where('idle_days', '>=', 30)->sortByDesc('idle_days')->values(),
            default => $items->values(),
        };
    }

    /** Rows for the active tab, before paging — what the table shows and the CSV exports. */
    public function getTabRows(): \Illuminate\Support\Collection
    {
        return match ($this->activeTab) {
            'recent' => collect($this->getRecentActivityRows()),
            'moving' => collect($this->getTopMovingRows()),
            'valuation' => collect($this->getViewerData()['category_breakdown']),
            'locations' => collect($this->getViewerData()['locations']),
            default => $this->getReportItems(),
        };
    }

    protected function movementQuery()
    {
        $query = InventoryMovement::query()->inChannelContext()
            ->whereIn('inventory_item_id', collect($this->getViewerData()['items'])->pluck('id'));
        if ($this->reportLocation !== '') {
            $query->where(fn ($q) => $q
                ->whereHas('fromLocation', fn ($l) => $l->whereRaw('TRIM(name) = ?', [trim($this->reportLocation)]))
                ->orWhereHas('toLocation', fn ($l) => $l->whereRaw('TRIM(name) = ?', [trim($this->reportLocation)])));
        }
        return $query;
    }

    public function getMovementSummary(): array
    {
        $start = $this->periodStart();
        $rows = $this->movementQuery()->whereBetween('created_at', [$start->copy()->subDays($this->periodDays()), $this->periodEnd()])->get();
        $summarize = function ($movements) {
            $result = ['received' => 0.0, 'removed' => 0.0, 'adjustments' => 0.0, 'transfers' => 0.0, 'cost_change' => 0.0];
            foreach ($movements as $movement) {
                if ($movement->from_location_id && $movement->to_location_id) {
                    $result['transfers'] += abs((float) $movement->quantity);
                    continue;
                }
                $change = $movement->signedChange();
                if ($movement->movement_type === 'adjustment') $result['adjustments'] += $change;
                elseif ($change > 0) $result['received'] += $change;
                else $result['removed'] += abs($change);
                $result['cost_change'] += $change * (float) $movement->unit_cost;
            }
            $result['net'] = $result['received'] - $result['removed'] + $result['adjustments'];
            return $result;
        };
        return ['current' => $summarize($rows->filter(fn ($row) => $row->created_at->gte($start))),
            'previous' => $summarize($rows->filter(fn ($row) => $row->created_at->lt($start)))];
    }

    public function getRecentActivityRows(): array
    {
        return $this->movementQuery()
            ->whereBetween('created_at', [$this->periodStart(), $this->periodEnd()])
            ->with(['item', 'fromLocation', 'toLocation', 'createdByUser'])
            ->latest('created_at')->get()->map(fn ($movement) => [
                'id' => $movement->id,
                'name' => $this->sanitizeUtf8($movement->item?->name ?? 'Unknown item'),
                'sku' => $this->sanitizeUtf8($movement->item?->sku ?? '—'),
                'change' => $movement->changeLabel(2),
                'type' => InventoryMovement::movementTypeLabels()[$movement->movement_type] ?? $movement->movement_type,
                'location' => $movement->toLocation?->name ?? $movement->fromLocation?->name ?? '—',
                'actor' => $movement->createdByUser?->name ?? 'System',
                'updated_at' => $movement->created_at,
            ])->all();
    }

    public function getTopMovingRows(): array
    {
        $totals = $this->movementQuery()
            ->whereBetween('created_at', [$this->periodStart(), $this->periodEnd()])
            ->whereIn('movement_type', ['sale_deduction', 'show_sale'])
            ->selectRaw('inventory_item_id, SUM(ABS(quantity)) as moved_units')
            ->groupBy('inventory_item_id')->orderByDesc('moved_units')->pluck('moved_units', 'inventory_item_id');
        $products = collect($this->getViewerData()['items'])->keyBy('id');
        return $totals->map(fn ($moved, $id) => [
            'id' => (int) $id, 'name' => $products[$id]['name'], 'sku' => $products[$id]['sku'],
            'moved_units' => (float) $moved,
        ])->values()->all();
    }

    // ── Stock Health ────────────────────────────────────────────

    public function getStockHealthProperty(): array
    {
        $products = Product::with(['stock.location.streamer', 'lots'])->where('is_active', true)->get();

        $healthy = 0;
        $lowStock = 0;
        $outOfStock = 0;
        $overStock = 0;

        foreach ($products as $product) {
            $qty = (float) $product->totalQuantity();
            $reorderLevel = $product->reorder_level ?? 0;

            if ($qty <= 0) {
                $outOfStock++;
            } elseif ($qty < $reorderLevel) {
                $lowStock++;
            } elseif ($reorderLevel > 0 && $qty > ($reorderLevel * 3)) {
                $overStock++;
            } else {
                $healthy++;
            }
        }

        return [
            'healthy' => $healthy,
            'low_stock' => $lowStock,
            'out_of_stock' => $outOfStock,
            'over_stock' => $overStock,
            'total' => $products->count(),
        ];
    }

    public function getLowStockItemsProperty(): array
    {
        return Product::with(['stock.location.streamer', 'lots'])
            ->where('is_active', true)
            ->whereNotNull('reorder_level')
            ->get()
            ->filter(function ($item) {
                $qty = (float) $item->totalQuantity();
                $reorder = $item->reorder_level ?? 0;
                return $qty > 0 && $qty <= $reorder;
            })
            ->map(function ($item) {
                $qty = (float) $item->totalQuantity();
                $reorder = $item->reorder_level ?? 0;

                return [
                    'id' => $item->id,
                    'name' => $this->sanitizeUtf8($item->name),
                    'sku' => $this->sanitizeUtf8($item->sku),
                    'current_qty' => $qty,
                    'reorder_level' => $reorder,
                    'suggested_qty' => $item->suggestedReorderQuantity() ?? 0,
                    'avg_cost' => (float) $item->average_cost,
                ];
            })
            ->sortBy('current_qty')
            ->values()
            ->take(20)
            ->toArray();
    }

    // ── Velocity Analysis ────────────────────────────────────────────

    private ?InventoryVelocityService $velocityService = null;

    /** One instance per request, so its ranking is computed once for every panel. */
    private function velocity(): InventoryVelocityService
    {
        return $this->velocityService ??= app(InventoryVelocityService::class);
    }

    public function getFastMoversProperty(): array
    {
        return $this->velocity()->getFastMovers(30, 10);
    }

    public function getSlowMoversProperty(): array
    {
        return $this->velocity()->getSlowMovers(30, 10);
    }

    public function getDeadStockProperty(): array
    {
        return $this->velocity()->getDeadStock(30, 10);
    }

    // ── ABC Analysis ────────────────────────────────────────────

    public function getAbcAnalysisProperty(): array
    {
        $products = Product::with(['stock.location.streamer'])->where('is_active', true)->get();

        $items = $products->map(function ($item) {
            $qty = (float) $item->totalQuantity();
            $cost = (float) $item->average_cost;
            return [
                'id' => $item->id,
                'name' => $this->sanitizeUtf8($item->name),
                'sku' => $this->sanitizeUtf8($item->sku),
                'value' => $qty * $cost,
                'qty' => $qty,
                'cost' => $cost,
            ];
        })
            ->filter(fn ($item) => $item['value'] > 0)
            ->sortByDesc('value')
            ->values();

        $totalValue = $items->sum('value');
        $cumulative = 0;
        $a = [];
        $b = [];
        $c = [];

        foreach ($items as $item) {
            $cumulative += $item['value'];
            $pct = ($cumulative / $totalValue) * 100;

            if ($pct <= 80) {
                $a[] = $item;
            } elseif ($pct <= 95) {
                $b[] = $item;
            } else {
                $c[] = $item;
            }
        }

        return [
            'class_a' => array_slice($a, 0, 15),
            'class_b' => array_slice($b, 0, 10),
            'class_c' => array_slice($c, 0, 10),
            'a_count' => count($a),
            'b_count' => count($b),
            'c_count' => count($c),
        ];
    }

    // ── Coverage & Location Analysis ────────────────────────────────────────────

    public function getStockCoverageProperty(): array
    {
        $velocityService = app(InventoryVelocityService::class);

        $items = InventoryItem::with(['stock.location.streamer'])
            ->where('is_active', true)
            ->get();

        // One grouped query for every item's movements, rather than one SUM
        // per item inside the map below. At forty products that was the
        // difference between 57 queries and 17; at five thousand it is the
        // difference between a page and a timeout.
        $movementTotals = $velocityService->movementTotalsFor($items->pluck('id'), 30);

        return $items
            ->map(function ($item) use ($velocityService, $movementTotals) {
                $qty = (float) $item->totalQuantity();
                $velocityData = $velocityService->velocityFromTotal(
                    (float) ($movementTotals[$item->id] ?? 0),
                    $qty,
                    30,
                );
                $velocity = $velocityData['daily_velocity'];
                $daysOfStock = $velocityData['days_of_stock'];

                return [
                    'name' => $this->sanitizeUtf8($item->name),
                    'sku' => $this->sanitizeUtf8($item->sku),
                    'quantity' => $qty,
                    'velocity' => round($velocity, 2),
                    'days_of_stock' => $daysOfStock,
                ];
            })
            ->filter(fn ($item) => $item['quantity'] > 0)
            ->sortBy('days_of_stock')
            ->values()
            ->take(15)
            ->toArray();
    }

    public function getLocationHealthProperty(): array
    {
        // `streamer` is eager-loaded because lazy loading is disabled outside
        // production, so touching it while mapping fataled the whole report.
        return InventoryLocation::visibleTo()->with(['streamer', 'stock' => fn ($q) => $q->with('item')])
            ->where('status', 'active')
            ->get()
            ->map(function ($location) {
                $stocks = $location->stock;

                $lowCount = 0;
                $outCount = 0;
                $healthyCount = 0;

                foreach ($stocks as $stock) {
                    $qty = (float) $stock->quantity;
                    $reorder = (float) ($stock->item->reorder_level ?? 0);

                    if ($qty <= 0) {
                        $outCount++;
                    } elseif ($qty < $reorder) {
                        $lowCount++;
                    } else {
                        $healthyCount++;
                    }
                }

                $totalValue = $stocks->sum(function ($stock) {
                    return ((float) $stock->quantity) * ((float) $stock->item->average_cost);
                });

                return [
                    'name' => $location->name,
                    'type' => $location->type,
                    'total_items' => $stocks->count(),
                    'healthy' => $healthyCount,
                    'low_stock' => $lowCount,
                    'out_of_stock' => $outCount,
                    'total_value' => $totalValue,
                ];
            })
            ->sortByDesc('total_value')
            ->values()
            ->toArray();
    }

    // ── Breakdown Reports ────────────────────────────────────────────

    public function getCategoryBreakdownProperty(): array
    {
        return Product::with(['stock.location.streamer', 'lots'])
            ->where('is_active', true)
            ->get()
            ->groupBy('category')
            ->map(function ($items, $category) {
                $totalValue = 0;
                $totalQty = 0;
                $itemsList = [];

                foreach ($items as $item) {
                    $qty = (float) $item->totalQuantity();
                    $cost = (float) $item->average_cost;
                    $value = $qty * $cost;

                    $totalQty += $qty;
                    $totalValue += $value;

                    $itemsList[] = [
                        'name' => $this->sanitizeUtf8($item->name),
                        'sku' => $this->sanitizeUtf8($item->sku),
                        'quantity' => $qty,
                        'unit_cost' => $cost,
                        'total_value' => $value,
                    ];
                }

                return [
                    'category' => $this->sanitizeUtf8($category ?: 'Uncategorized'),
                    'item_count' => count($itemsList),
                    'total_quantity' => $totalQty,
                    'total_value' => $totalValue,
                    'avg_unit_cost' => count($itemsList) > 0 ? $totalValue / $totalQty : 0,
                    'items' => array_slice($itemsList, 0, 10),
                ];
            })
            ->sortByDesc('total_value')
            ->values()
            ->toArray();
    }

    public function getVendorBreakdownProperty(): array
    {
        return Product::with(['stock', 'lots' => fn ($q) => $q->orderByDesc('received_at')])
            ->where('is_active', true)
            ->get()
            ->groupBy(function ($item) {
                return $item->lots()->latest()->first()?->vendor?->name ?? 'Unknown Vendor';
            })
            ->map(function ($items, $vendor) {
                $totalValue = 0;
                $totalQty = 0;
                $itemsList = [];

                foreach ($items as $item) {
                    $qty = (float) $item->totalQuantity();
                    $cost = (float) $item->average_cost;
                    $value = $qty * $cost;

                    $totalQty += $qty;
                    $totalValue += $value;

                    $itemsList[] = [
                        'name' => $this->sanitizeUtf8($item->name),
                        'sku' => $this->sanitizeUtf8($item->sku),
                        'quantity' => $qty,
                        'unit_cost' => $cost,
                        'total_value' => $value,
                    ];
                }

                return [
                    'vendor' => $this->sanitizeUtf8($vendor),
                    'item_count' => count($itemsList),
                    'total_quantity' => $totalQty,
                    'total_value' => $totalValue,
                    'items' => array_slice($itemsList, 0, 8),
                ];
            })
            ->sortByDesc('total_value')
            ->values()
            ->toArray();
    }

    public function getAgingInventoryProperty(): array
    {
        $now = now();
        // Age is the oldest lot still holding units. Eager-loaded: this used
        // to query each item's lots again inside the loop.
        $inventoryItems = Product::with(['stock', 'lots' => fn ($q) => $q->where('remaining_quantity', '>', 0)->orderBy('received_at')])
            ->where('is_active', true)
            ->get();

        $current = [];
        $thirtyDays = [];
        $sixtyDays = [];
        $ninetyDays = [];

        foreach ($inventoryItems as $item) {
            $oldestLot = $item->lots->first();
            // Carbon 3 diffs are signed; past → now keeps it positive.
            $daysOld = $oldestLot?->received_at ? (int) $oldestLot->received_at->diffInDays($now) : 0;

            $qty = (float) $item->totalQuantity();
            $cost = (float) $item->average_cost;
            $value = $qty * $cost;

            if ($qty <= 0) continue;

            $itemData = [
                'name' => $this->sanitizeUtf8($item->name),
                'sku' => $this->sanitizeUtf8($item->sku),
                'quantity' => $qty,
                'unit_cost' => $cost,
                'total_value' => $value,
                'received_date' => $oldestLot?->received_at?->format('M d, Y'),
                'days_old' => $daysOld,
            ];

            if ($daysOld <= 30) {
                $current[] = $itemData;
            } elseif ($daysOld <= 60) {
                $thirtyDays[] = $itemData;
            } elseif ($daysOld <= 90) {
                $sixtyDays[] = $itemData;
            } else {
                $ninetyDays[] = $itemData;
            }
        }

        $currentSorted = collect($current)->sortBy('days_old')->values()->all();
        $thirtySorted = collect($thirtyDays)->sortByDesc('days_old')->values()->all();
        $sixtySorted = collect($sixtyDays)->sortByDesc('days_old')->values()->all();
        $ninetySorted = collect($ninetyDays)->sortByDesc('days_old')->values()->all();

        return [
            'current' => [
                'label' => '0-30 days',
                'count' => count($current),
                'value' => array_sum(array_column($current, 'total_value')),
                'items' => array_slice($currentSorted, 0, 15),
            ],
            'thirty_days' => [
                'label' => '31-60 days',
                'count' => count($thirtyDays),
                'value' => array_sum(array_column($thirtyDays, 'total_value')),
                'items' => array_slice($thirtySorted, 0, 15),
            ],
            'sixty_days' => [
                'label' => '61-90 days',
                'count' => count($sixtyDays),
                'value' => array_sum(array_column($sixtyDays, 'total_value')),
                'items' => array_slice($sixtySorted, 0, 15),
            ],
            'ninety_days' => [
                'label' => '90+ days',
                'count' => count($ninetyDays),
                'value' => array_sum(array_column($ninetyDays, 'total_value')),
                'items' => array_slice($ninetySorted, 0, 15),
            ],
        ];
    }

    public function getMarginAnalysisProperty(): array
    {
        return Product::with(['stock', 'lots', 'orders'])
            ->where('is_active', true)
            ->get()
            ->filter(fn ($item) => $item->totalQuantity() > 0)
            ->map(function ($item) {
                $qty = (float) $item->totalQuantity();
                $cost = (float) $item->average_cost;
                $totalCost = $qty * $cost;

                // Sum actual revenue from orders
                $revenue = (float) $item->orders()->sum('total_cost');
                $itemMargin = $revenue > 0 ? $revenue - $totalCost : 0;
                $marginPct = $revenue > 0 ? (($itemMargin / $revenue) * 100) : 0;

                return [
                    'name' => $this->sanitizeUtf8($item->name),
                    'sku' => $this->sanitizeUtf8($item->sku),
                    'quantity' => $qty,
                    'cost' => $cost,
                    'revenue' => $revenue,
                    'total_margin' => $itemMargin,
                    'margin_percent' => $marginPct,
                ];
            })
            ->sortByDesc('total_margin')
            ->values()
            ->take(20)
            ->toArray();
    }

    public function getLotAgingProperty(): array
    {
        $now = now();
        $lots = \App\Models\InventoryLot::with(['product', 'receivingSession.vendor'])
            ->where('status', 'active')
            ->where('remaining_quantity', '>', 0)
            ->get();

        $aging = [];
        foreach ($lots as $lot) {
            $receivedAt = $lot->received_at ?? $lot->created_at;
            $daysOld = (int) $receivedAt->diffInDays($now);
            $ageGroup = match (true) {
                $daysOld <= 30 => 'fresh',
                $daysOld <= 60 => 'aging_30',
                $daysOld <= 90 => 'aging_60',
                default => 'aging_90',
            };

            $aging[] = [
                'id' => $lot->id,
                'item_name' => $lot->product?->name ?? 'Unknown',
                'sku' => $lot->product?->sku ?? '—',
                'vendor' => $lot->receivingSession?->vendor?->name ?? 'Unknown',
                'received_at' => $receivedAt->format('M d, Y'),
                'days_old' => $daysOld,
                'quantity' => (float) $lot->remaining_quantity,
                'unit_cost' => (float) $lot->unit_cost,
                'total_value' => (float) $lot->remaining_quantity * (float) $lot->unit_cost,
                'age_group' => $ageGroup,
                'age_label' => match ($ageGroup) {
                    'fresh' => '0-30 days',
                    'aging_30' => '31-60 days',
                    'aging_60' => '61-90 days',
                    'aging_90' => '90+ days',
                },
            ];
        }

        $grouped = collect($aging)
            ->groupBy('age_group')
            ->map(function ($group, $key) {
                $items = $group->sortByDesc('total_value')->values()->take(10)->all();
                return [
                    'label' => $group->first()['age_label'],
                    'count' => $group->count(),
                    'total_value' => $group->sum('total_value'),
                    'total_quantity' => $group->sum('quantity'),
                    'items' => $items,
                ];
            })
            ->sortKeys()
            ->toArray();

        return [
            'fresh' => $grouped['fresh'] ?? ['label' => '0-30 days', 'count' => 0, 'total_value' => 0, 'total_quantity' => 0, 'items' => []],
            'aging_30' => $grouped['aging_30'] ?? ['label' => '31-60 days', 'count' => 0, 'total_value' => 0, 'total_quantity' => 0, 'items' => []],
            'aging_60' => $grouped['aging_60'] ?? ['label' => '61-90 days', 'count' => 0, 'total_value' => 0, 'total_quantity' => 0, 'items' => []],
            'aging_90' => $grouped['aging_90'] ?? ['label' => '90+ days', 'count' => 0, 'total_value' => 0, 'total_quantity' => 0, 'items' => []],
        ];
    }
    public function exportPdf(): StreamedResponse
    {
        $data = $this->getViewerData();
        $data['items'] = $this->getReportItems();
        $data = $this->sanitizeUtf8($data);
        $pdf = Pdf::loadView('filament.pages.inventory-report-pdf', $data)
            ->setPaper('a4', 'landscape')
            ->setOption('enable-local-file-access', true);
        $contents = $pdf->output();

        return response()->streamDownload(
            static function () use ($contents): void { echo $contents; },
            'inventory-report-' . now()->format('Y-m-d-His') . '.pdf',
            ['Content-Type' => 'application/pdf']
        );
    }

    private function sanitizeUtf8($data): mixed
    {
        if (is_string($data)) {
            return iconv('UTF-8', 'UTF-8//IGNORE', $data);
        } elseif (is_array($data)) {
            return array_map([$this, 'sanitizeUtf8'], $data);
        }
        return $data;
    }

    public function exportCsv(): StreamedResponse
    {
        if (in_array($this->activeTab, ['recent', 'moving', 'valuation', 'locations'], true)) {
            $rows = $this->getTabRows()->map(fn ($row) => collect($row)
                ->map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i') : $value)->all())->values()->all();
            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                if ($rows) fputcsv($out, array_keys($rows[0]));
                foreach ($rows as $row) fputcsv($out, array_map([$this, 'csvCell'], array_values($row)));
                fclose($out);
            }, 'inventory-'.$this->activeTab.'-'.now()->format('Y-m-d').'.csv');
        }
        $items = $this->getReportItems();

        return response()->streamDownload(function () use ($items): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['SKU','Product Name','Category','Location','Quantity','Unit Cost','Total Value','Reorder Level','Status','Days Without Movement']);
            foreach ($items as $item) {
                $status = $item['is_out_stock'] ? 'Out of Stock' : ($item['is_low_stock'] ? 'Low Stock' : 'In Stock');
                fputcsv($out, array_map([$this, 'csvCell'], [
                    $item['sku'], $item['name'], $item['category'], $item['locations'],
                    $item['quantity'], number_format($item['unit_cost'], 2, '.', ''),
                    number_format($item['total_value'], 2, '.', ''), $item['reorder_level'], $status, $item['idle_days'],
                ]));
            }
            fclose($out);
        }, 'inventory-report-' . now()->format('Y-m-d-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvCell($value): string
    {
        $text = (string) $value;
        return preg_match('/^[=+@\x2D\t\r]/', $text) ? "'".$text : $text;
    }

    public function exportBreakdown(): Response
    {
        $csv = Writer::createFromFileObject(new SplTempFileObject());

        $csv->insertOne([
            'SKU',
            'Product Name',
            'Location',
            'Quantity',
            'Unit Cost',
            'Total Value',
        ]);

        $itemDetails = $this->getViewerData()['items'];
        foreach ($itemDetails as $item) {
            $csv->insertOne([
                $item['sku'],
                $item['name'],
                $item['locations'],
                number_format($item['quantity']),
                number_format($item['unit_cost'], 2),
                number_format($item['total_value'], 2),
            ]);
        }

        return response()->streamDownload(function () use ($csv) {
            echo $csv->getContent();
        }, 'inventory-breakdown-' . now()->format('Y-m-d-His') . '.csv');
    }

    public function exportComprehensivePdf(): Response
    {
        $data = $this->sanitizeUtf8([
            'title' => 'Comprehensive Inventory Report',
            'date' => now()->format('F j, Y'),
            'time' => now()->format('H:i'),
            'summary' => $this->getData()['summary'],
            'items' => $this->getData()['items'],
            'locations' => $this->getData()['locations'],
            'health' => $this->getStockHealthProperty(),
            'fastMovers' => $this->getFastMoversProperty(),
            'slowMovers' => $this->getSlowMoversProperty(),
            'deadStock' => $this->getDeadStockProperty(),
            'abcAnalysis' => $this->getAbcAnalysisProperty(),
            'coverage' => $this->getStockCoverageProperty(),
            'locationHealth' => $this->getLocationHealthProperty(),
            'categories' => $this->getCategoryBreakdownProperty(),
            'vendors' => $this->getVendorBreakdownProperty(),
            'aging' => $this->getAgingInventoryProperty(),
            'margin' => $this->getMarginAnalysisProperty(),
        ]);

        $pdf = Pdf::loadView('filament.pages.inventory-report-pdf-enhanced', $data)
            ->setPaper('a4', 'landscape')
            ->setOption('enable-local-file-access', true)
            ->setOption('margin-top', 10)
            ->setOption('margin-bottom', 10)
            ->setOption('margin-left', 5)
            ->setOption('margin-right', 5);

        return $pdf->download('inventory-comprehensive-' . now()->format('Y-m-d-His') . '.pdf');
    }

    public function exportLowStockAlertPdf(): Response
    {
        $lowStockItems = $this->getLowStockItemsProperty();

        $data = $this->sanitizeUtf8([
            'title' => 'Low Stock Alert Report',
            'date' => now()->format('F j, Y'),
            'time' => now()->format('H:i'),
            'items' => $lowStockItems,
            'count' => count($lowStockItems),
            'totalValue' => collect($lowStockItems)->sum('avg_cost') * collect($lowStockItems)->sum('current_qty'),
        ]);

        $pdf = Pdf::loadView('filament.pages.inventory-low-stock-alert', $data)
            ->setPaper('a4', 'portrait')
            ->setOption('enable-local-file-access', true);

        return $pdf->download('low-stock-alert-' . now()->format('Y-m-d-His') . '.pdf');
    }
}

