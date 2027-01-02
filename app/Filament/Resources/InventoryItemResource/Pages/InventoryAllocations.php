<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Filament\Resources\InventoryItemResource;
use App\Models\InventoryMovement;
use App\Services\InventoryService;
use App\Support\BusinessTime;
use Filament\Resources\Pages\Page;
use Livewire\WithPagination;

class InventoryAllocations extends Page
{
    use WithPagination;

    protected static string $resource = InventoryItemResource::class;
    protected static ?string $title = 'Promotions & Donations';

    public int $year;
    public string $category = '';

    public static function canAccess(array $parameters = []): bool
    {
        return InventoryService::canAllocate() && InventoryItemResource::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->year = BusinessTime::local()->year;
    }

    public function updatedYear(): void { $this->resetPage(); }
    public function updatedCategory(): void { $this->resetPage(); }

    public function getView(): string
    {
        return 'filament.resources.inventory-item-resource.pages.inventory-allocations';
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $categories = InventoryService::ALLOCATIONS;
        $base = InventoryMovement::query()->inChannelContext()->whereIn('reference_type', array_keys($categories));
        $first = (clone $base)->min('created_at');
        $current = BusinessTime::local()->year;
        $years = range($current, $first ? BusinessTime::local($first)->year : $current);
        $start = BusinessTime::local()->startOfYear()->year(in_array($this->year, $years, true) ? $this->year : $current);
        $base->where('created_at', '>=', $start->copy()->utc())
            ->where('created_at', '<', $start->copy()->addYear()->utc());
        $totals = (clone $base)->selectRaw('reference_type, COUNT(*) AS entries,
            SUM(ROUND(quantity * reference_unit_cost, 2)) AS amount,
            COUNT(*) - COUNT(reference_unit_cost) AS unpriced')
            ->groupBy('reference_type')->get()->keyBy('reference_type');
        $rows = $base->when(isset($categories[$this->category]), fn ($q) => $q->where('reference_type', $this->category))
            ->with(['itemIncludingDeleted', 'fromLocation', 'createdByUser'])
            ->latest('created_at')->latest('id')->paginate(25);

        return compact('categories', 'years', 'totals', 'rows');
    }
}
