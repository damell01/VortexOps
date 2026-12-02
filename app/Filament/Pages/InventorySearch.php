<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasModuleAccess;
use App\Models\InventoryItem;
use App\Support\AdminModules;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use App\Support\NavVisibility;

class InventorySearch extends Page
{
    use HasModuleAccess;

    protected static string $moduleSlug = 'inventory';
    protected static ?string $title = 'Advanced Inventory Search';

    #[\Livewire\Attributes\Session]
    public string $searchQuery = '';
    #[\Livewire\Attributes\Session]
    public string $sortBy = 'name';
    #[\Livewire\Attributes\Session]
    public string $sortDirection = 'asc';

    // Filters
    #[\Livewire\Attributes\Session]
    public ?string $categoryFilter = null;
    #[\Livewire\Attributes\Session]
    public ?string $vendorFilter = null;
    #[\Livewire\Attributes\Session]
    public bool $lowStockOnly = false;
    #[\Livewire\Attributes\Session]
    public bool $noStockOnly = false;
    #[\Livewire\Attributes\Session]
    public bool $activeOnly = true;
    public ?string $savedFilterName = null;

    // Saved filters
    public array $savedFilters = [];

    /** Rows drawn at once. Redrawing 500 table rows on every keystroke took the browser seconds. */
    public const PAGE = 50;

    #[\Livewire\Attributes\Locked]
    public int $shown = self::PAGE;

    private const SORTABLE = ['name', 'sku', 'category', 'average_cost', 'created_at', 'updated_at'];

    public function updated(string $property): void
    {
        // A new search or filter starts from the top again.
        if ($property !== 'shown') {
            $this->shown = self::PAGE;
        }
    }

    public function showMore(): void
    {
        if ($this->shown < $this->totalResults) $this->shown += self::PAGE;
    }

    public function mount(): void
    {
        $this->loadSavedFilters();
    }

    public static function getNavigationIcon(): string
    {
        return 'heroicon-o-magnifying-glass';
    }

    public static function getNavigationGroup(): string|null
    {
        return AdminModules::navigationGroupFor('inventory');
    }

    public static function getNavigationSort(): ?int
    {
        return 4;
    }

    public static function getNavigationLabel(): string
    {
        return 'Inventory Search';
    }

    public function getSubheading(): ?string
    {
        return 'Advanced search with filters and saved search profiles.';
    }

    public function getView(): string
    {
        return 'filament.pages.inventory-search';
    }

    public static function shouldRegisterNavigation(): bool
    {
        // Nav visibility is configured per role in Settings; without this
        // check an override here silently ignored that setting and the link
        // stayed in the sidebar regardless.
        if (NavVisibility::isHiddenForUser(static::class, auth()->user())) {
            return false;
        }

        return false; // Hidden - accessed from Inventory Report
    }

    #[Computed]
    public function results(): Collection
    {
        $query = $this->filtered()->with('stock:id,inventory_item_id,inventory_location_id,quantity');
        $sort = in_array($this->sortBy, self::SORTABLE, true) ? $this->sortBy : 'name';
        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction);
        return $query->orderBy('id')
            ->limit($this->shown)
            ->get();
    }

    #[Computed]
    public function totalResults(): int
    {
        return $this->filtered()->count();
    }

    private function filtered(): \Illuminate\Database\Eloquent\Builder
    {
        $query = InventoryItem::query();

        // Text search
        $term = mb_substr(trim($this->searchQuery), 0, 200);
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->whereRaw("LOWER(name) LIKE ?", ['%' . mb_strtolower($term) . '%'])
                    ->orWhereRaw("LOWER(sku) LIKE ?", ['%' . mb_strtolower($term) . '%'])
                    ->orWhereRaw("LOWER(barcode) LIKE ?", ['%' . mb_strtolower($term) . '%'])
                    ->orWhereRaw("LOWER(upc) LIKE ?", ['%' . mb_strtolower($term) . '%']);
            });
        }

        // Status
        if ($this->activeOnly) {
            $query->where('is_active', true);
        }

        // Category
        if ($this->categoryFilter) {
            $query->where('category', $this->categoryFilter);
        }

        // Vendor (from latest lot)
        if ($this->vendorFilter) {
            $query->whereHas('lots', function ($q) {
                $q->whereHas('receivingSession.vendor', function ($vq) {
                    $vq->where('name', $this->vendorFilter);
                });
            });
        }

        // Match the location visibility used by the displayed stock totals.
        if ($this->lowStockOnly || $this->noStockOnly) {
            $stock = \App\Models\InventoryStock::query()
                ->selectRaw('COALESCE(SUM(inventory_stock.quantity), 0)')
                ->whereColumn('inventory_stock.inventory_item_id', 'products.id');
            $base = $stock->toBase();
            $sql = '('.$base->toSql().')';
            $bindings = $base->getBindings();
            if ($this->noStockOnly) {
                $query->whereRaw($sql.' = 0', $bindings);
                if ($this->lowStockOnly) $query->whereNotNull('reorder_level')->where('reorder_level', '>=', 0);
            } else {
                $query->whereNotNull('reorder_level')->whereRaw($sql.' <= products.reorder_level', $bindings);
            }
        }

        return $query;
    }

    public function saveFilter(): void
    {
        $this->savedFilterName = trim((string) $this->savedFilterName);
        $this->validate(['savedFilterName' => ['required', 'string', 'max:100']]);

        $filters = auth()->user()->inventory_saved_filters ?? [];

        $filters[$this->savedFilterName] = [
            'searchQuery' => $this->searchQuery,
            'categoryFilter' => $this->categoryFilter,
            'vendorFilter' => $this->vendorFilter,
            'lowStockOnly' => $this->lowStockOnly,
            'noStockOnly' => $this->noStockOnly,
            'activeOnly' => $this->activeOnly,
            'sortBy' => $this->sortBy,
            'sortDirection' => $this->sortDirection,
            'created_at' => now()->toIso8601String(),
        ];

        auth()->user()->update(['inventory_saved_filters' => $filters]);
        $this->loadSavedFilters();
        $this->savedFilterName = null;
        $this->resetValidation('savedFilterName');
        $this->dispatch('inventory-filter-saved');

        \Filament\Notifications\Notification::make()
            ->title('Filter saved')
            ->body('Search filter "' . array_key_last($filters) . '" has been saved.')
            ->success()
            ->send();
    }

    public function loadFilter(string $name): void
    {
        $filters = auth()->user()->inventory_saved_filters ?? [];

        if (!isset($filters[$name])) {
            return;
        }

        $filter = $filters[$name];
        $this->searchQuery = $filter['searchQuery'] ?? '';
        $this->categoryFilter = $filter['categoryFilter'] ?? null;
        $this->vendorFilter = $filter['vendorFilter'] ?? null;
        $this->lowStockOnly = $filter['lowStockOnly'] ?? false;
        $this->noStockOnly = $filter['noStockOnly'] ?? false;
        $this->activeOnly = $filter['activeOnly'] ?? true;
        $this->sortBy = $filter['sortBy'] ?? 'name';
        $this->sortDirection = $filter['sortDirection'] ?? 'asc';
        $this->shown = self::PAGE;
    }

    public function deleteFilter(string $name): void
    {
        $filters = auth()->user()->inventory_saved_filters ?? [];
        unset($filters[$name]);
        auth()->user()->update(['inventory_saved_filters' => $filters]);
        $this->loadSavedFilters();

        \Filament\Notifications\Notification::make()
            ->title('Filter deleted')
            ->body('Search filter has been removed.')
            ->info()
            ->send();
    }

    public function clearFilters(): void
    {
        $this->searchQuery = '';
        $this->categoryFilter = null;
        $this->vendorFilter = null;
        $this->lowStockOnly = false;
        $this->noStockOnly = false;
        $this->activeOnly = true;
        $this->sortBy = 'name';
        $this->sortDirection = 'asc';
        $this->shown = self::PAGE;
    }

    private function loadSavedFilters(): void
    {
        $this->savedFilters = array_keys(auth()->user()->inventory_saved_filters ?? []);
    }
}
