<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\RespectsRoleVisibility;
use App\Models\Product;
use App\Models\InventoryLocation;
use App\Services\InventoryService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\On;

class QuickAddStock extends Page
{
    use RespectsRoleVisibility { canAccess as roleAllows; }

    /** Only for people who run a location (StockGate); a streamer without one only looks. */
    public static function canAccess(): bool
    {
        return static::roleAllows() && \App\Support\StockGate::canChangeAny();
    }

    use \App\Filament\Concerns\HasAdminNavVisibility;

    public ?Product $product = null;
    public float $quantity = 1;
    public ?float $unitCost = null;
    public ?int $locationId = null;
    public string $barcode = '';
    public array $recentAdds = [];
    /** The add that was just saved, for the confirmation card: name, quantity, location, totals, product_id. */
    public ?array $lastAdd = null;

    // ── Keyword search (no barcode at hand) ──────────────────────────────────
    public string $productSearch = '';
    public ?array $productOptions = null;

    public function mount(): void
    {
        // Legacy Quick Add links/bookmarks should open the current scanner for
        // admins with scanner permission. Keep the legacy form available to
        // other stock-authorized roles that cannot access the admin scanner.
        if (InventoryScanner::canAccess()) {
            $this->redirect(InventoryScanner::getUrl(panel: 'admin'), navigate: false);

            return;
        }

        // Preselect where stock usually lands so a restock is scan → qty → add.
        $ids = $this->locations->pluck('id');
        $default = InventoryLocation::defaultReceivingId();
        $this->locationId = $ids->contains($default) ? $default : ($ids->count() === 1 ? $ids->first() : null);
    }

    public function getLocationsProperty()
    {
        return InventoryLocation::query()
            ->where('status', 'active')
            ->whereIn('id', \App\Support\StockGate::changeableIds(auth()->user()))
            ->inChannelContext()
            ->orderBy('name')
            ->get(['id', 'name', 'type']);
    }

    #[On('barcodeScanned')]
    public function handleBarcodeScan(string $barcode): void
    {
        $this->barcode = trim($barcode);
        $this->scanBarcode();
    }

    public function scanBarcode(): void
    {
        if (empty($this->barcode)) {
            Notification::make()
                ->title('Barcode Required')
                ->body('Please enter or scan a barcode')
                ->warning()
                ->send();
            return;
        }

        $product = Product::findByScan($this->barcode);

        if (! $product) {
            // Use the same catalog / create / optional stock workflow as Scan Inventory.
            $this->redirect(InventoryScanner::getUrl(panel: 'admin') . '?barcode=' . rawurlencode(trim($this->barcode)), navigate: true);
            return;
        }

        $this->selectProduct($product, "Scanned: {$product->name}");
    }

    /**
     * Load a product into the "selected" state, whether it arrived from an
     * exact barcode/SKU scan above or from picking a name-search result
     * below — a barcode is not always at hand.
     */
    private function selectProduct(Product $product, string $notificationBody): void
    {
        $this->product = $product;
        $this->lastAdd = null;
        $this->quantity = 1;
        $this->unitCost = $product->suggestedReceiptCost();
        $this->productSearch = '';
        $this->productOptions = null;

        Notification::make()
            ->title('Product Found')
            ->body($notificationBody)
            ->success()
            ->send();
    }

    public function updatedProductSearch(): void
    {
        $this->searchProducts();
    }

    public function searchProducts(): void
    {
        $search = trim($this->productSearch);
        if (mb_strlen($search) < 3) {
            $this->productOptions = null;
            return;
        }

        // sku/barcode are uniquely indexed but only for exact/prefix lookups
        // — a leading-wildcard LIKE can't use that index, so those two stay
        // prefix-only here while name (unindexed, the point of this search)
        // keeps matching anywhere. Ordered so a name that starts with the
        // search shows before one that merely contains it somewhere.
        $this->productOptions = Product::where('is_active', true)
            ->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "{$search}%")
                  ->orWhere('barcode', 'like', "{$search}%");
            })
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', ["{$search}%"])
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'sku', 'barcode'])
        ->map(fn (Product $p) => [
            'id'      => $p->id,
            'name'    => $p->name,
            'sku'     => $p->sku,
            'barcode' => $p->barcode,
        ])
        ->toArray();
    }

    public function selectSearchResult(int $productId): void
    {
        $product = Product::find($productId);
        $this->productSearch = '';
        $this->productOptions = null;

        if (! $product) {
            return;
        }

        $this->selectProduct($product, "Selected: {$product->name}");
    }

    public function incrementQuantity(): void
    {
        $this->quantity += 1;
    }

    public function decrementQuantity(): void
    {
        if ($this->quantity > 1) {
            $this->quantity -= 1;
        }
    }

    public function addStock(): void
    {
        if (!$this->product) {
            Notification::make()
                ->title('No Product Selected')
                ->body('Please scan a barcode first')
                ->warning()
                ->send();
            return;
        }

        if ($this->quantity <= 0) {
            Notification::make()
                ->title('Quantity Required')
                ->body('Enter how many units to add')
                ->warning()
                ->send();
            return;
        }

        if (!$this->locationId) {
            Notification::make()
                ->title('Location Required')
                ->body('Please select a storage location')
                ->warning()
                ->send();
            return;
        }

        if ($this->unitCost !== null && (! is_finite($this->unitCost) || $this->unitCost < 0)) {
            Notification::make()->title('Invalid receipt cost')->body('Enter a nonnegative purchase price, or leave it blank if unknown.')->warning()->send();
            return;
        }

        try {
            $location = $this->locations->firstWhere('id', (int) $this->locationId)
                ?? throw new \RuntimeException('That location is not available.');

            // Resolve per-request — Livewire does not rehydrate private
            // properties, so a mounted service would be gone on wire:click.
            // Route only through InventoryService so stock, movements, and
            // Costed receipt lots stay consistent (no parallel InventoryLot::create).
            app(InventoryService::class)->addStock(
                $this->product,
                $location,
                $this->quantity,
                'opening',
                'Quick add via mobile',
                $this->unitCost
            );

            $this->recentAdds[] = [
                'product_name' => $this->product->name,
                'quantity' => $this->quantity,
                'location' => $location->name,
                'timestamp' => now()->format('H:i:s'),
            ];

            $this->lastAdd = [
                'product_id' => $this->product->id,
                'name' => $this->product->name,
                'quantity' => $this->quantity,
                'location' => $location->name,
                'location_total' => (float) \App\Models\InventoryStock::query()->where('inventory_item_id', $this->product->id)->where('inventory_location_id', $location->id)->value('quantity'),
                'total' => $this->onHand($this->product),
            ];

            Notification::make()
                ->title('Stock Added')
                ->body("{$this->quantity} units of {$this->product->name} added to {$location->name}")
                ->success()
                ->send();

            $this->product = null;
            $this->barcode = '';
            $this->quantity = 1;
            $this->unitCost = null;
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /** Units on hand across every location. */
    public function onHand(Product $product): float
    {
        return (float) \App\Models\InventoryStock::query()->where('inventory_item_id', $product->id)->sum('quantity');
    }

    /** "Add more" on the confirmation card: the same item again. */
    public function addMoreOfLast(): void
    {
        $product = $this->lastAdd ? Product::find($this->lastAdd['product_id']) : null;
        $this->lastAdd = null;
        if ($product) {
            $this->product = $product;
            $this->quantity = 1;
            $this->unitCost = $product->suggestedReceiptCost();
        }
    }

    /** Back to step 1 (scan or look up), clearing the confirmation and any picked item. */
    public function startOver(): void
    {
        $this->lastAdd = null;
        $this->product = null;
        $this->barcode = '';
        $this->unitCost = null;
        $this->productSearch = '';
        $this->productOptions = null;
    }

    public function getView(): string
    {
        return 'filament.pages.quick-add-stock';
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-plus-circle';
    }

    public static function getNavigationLabel(): string
    {
        return 'Quick Add Stock';
    }

    public static function getNavigationSort(): ?int
    {
        return 3;
    }
}
