<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasModuleAccess;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\Setting;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Pallet;
use App\Models\PalletLine;
use App\Models\PalletPackingSlip;
use App\Models\ScannerReceivingSession;
use App\Services\InventoryCostService;
use App\Services\PackingSlipAnalyzerService;
use App\Services\InventoryService;
use App\Services\ReceivingService;
use App\Support\AdminModules;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\On;
use Livewire\WithFileUploads;
use RuntimeException;
use App\Support\NavVisibility;

class InventoryScanner extends Page
{
    /** Primary inventory action for admins/owners. */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    use WithFileUploads;
    use HasModuleAccess { canAccess as moduleAllows; }

    public static function canAccess(): bool
    {
        return ! \App\Support\InventoryVisibility::isReadOnlyStreamer()
            && \App\Support\StockGate::canChangeAny() && static::moduleAllows();
    }

    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected static string $moduleSlug  = 'inventory';
    protected static ?string $title = 'Inventory Scanner';

    /**
     * HasModuleAccess defaults to "any authenticated user", which let anyone
     * with a login reach a page that receives stock, adjusts quantities and
     * writes inventory movements. Restrict it to the roles that own stock.
     */
    protected static function passesModuleAccessCheck(): bool
    {
        $user = auth()->user();

        return ($user?->isAdmin() || $user?->isOwner()) ?? false;
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return AdminModules::navigationGroupFor('inventory');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-qr-code';
    }

    public static function getNavigationLabel(): string
    {
        return 'Scan Inventory';
    }

    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    public function getView(): string
    {
        return 'filament.pages.inventory-scanner-enhanced';
    }

    public function getSubheading(): ?string
    {
        return 'Complete inventory workflow: Look up items, quick add stock, stage pallets with pending items, and receive shipments by scanning. Supports packing slips or manual entry.';
    }

    // No shouldRegisterNavigation() override: it checked visibility and then
    // returned true regardless of access, so streamers saw a Scan Inventory
    // link that 403'd on click — passesModuleAccessCheck() below is admin and
    // owner only. The trait derives the link from canAccess() instead.

    // ── Mode ──────────────────────────────────────────────────────────────────

    /** 'lookup' | 'quickadd' | 'receive' */
    public string $mode = 'lookup';

    // ── Lookup state ──────────────────────────────────────────────────────────

    public string  $scanInput    = '';
    public ?array  $result       = null;
    public ?string $errorMessage = null;
    public bool    $adjustMode   = false;
    public string  $adjustQty    = '';
    public string  $adjustReason = '';
    public string $adjustUnitCost = '';
    public int     $adjustLocationId = 0;

    // ── Keyword search (Look Up / Add Stock, no scanner needed) ─────────────────

    public string $keywordSearch  = '';
    public ?array $keywordOptions = null;

    // ── Quick Add state ───────────────────────────────────────────────────────

    public int    $qaLocationId = 0;
    public string $qaQty        = '1';
    public string $qaReceiptCost = '';
    public string $qaName       = ''; // optional: creates the item when the scan is unknown
    public ?array $qaFlash      = null; // ['name', 'qty', 'location', 'created']
    public ?int $selectedItemId = null;
    public $itemPhoto = null;
    public $newItemPhoto = null;
    public ?string $photoFeedback = null;
    public ?array $selectedItem = null;
    public string $unmatchedBarcode = '';
    public string $newItemName = '';
    public string $newItemCost = '';
    public string $newItemPrice = '';
    public string $barcodeLinkSearch = '';
    public bool $addStockAfterResolve = true;
    public ?array $barcodeLinkOptions = null;
    public ?array $barcodeSuccess = null;
    public string $catalogCategory = '';
    public string $catalogSort = 'name';
    public int $catalogPage = 1;
    public int $catalogPerPage = 5;
    public ?int $catalogSelectedItemId = null;
    public string $barcodeStep = 'catalog';

    // ── Receive Pallet state ──────────────────────────────────────────────────

    public ?int    $rcvPalletId = null;
    public ?array  $rcvProgress = null; // per-line arrays
    public ?string $rcvFlash    = null;
    public ?string $rcvError    = null;
    public bool    $showCostAdjust = false;
    public ?int    $costAdjustLineId = null;
    public string  $costAdjustNewCost = '';
    public string  $costAdjustReason = '';
    public ?int    $lastScannedLineId = null; // Track which line was just scanned for UI highlighting

    // ── Cost Warnings ─────────────────────────────────────────────────────────────

    public ?array  $costWarnings = null;

    // ── Advanced Pallet Features ──────────────────────────────────────────────

    public bool    $showPalletStaging = false;  // Toggle staging view
    public ?int    $stagingPalletId = null;     // For pre-staging pallets
    public string  $stagingVendorId = '';
    public string  $stagingReference = '';
    public ?string $stagingExpectedDeliveryDate = null; // Expected delivery date
    public ?int    $currentSessionId = null;    // Active scanner session
    public string  $scanMode = 'barcode';       // barcode|camera
    public bool    $cameraActive = false;
    public array   $scannedCodes = [];          // Track scanned codes in session
    public $stagingPackingSlipFile = null;      // Uploaded packing slip file

    // ── Packing Slip AI Analysis ───────────────────────────────────────────

    public ?array  $packingSlipAnalysis = null; // Analysis results
    public bool    $showPackingSlipAnalysis = false; // Show analysis results modal
    public array   $selectedMatchedItems = []; // Selected matched items to apply
    public array   $selectedSuggestedItems = []; // Selected suggested items to create

    // ── Manual Pallet Line Entry ───────────────────────────────────────────

    public bool    $showManualLineEntry = false; // Show manual item entry form
    public string  $manualItemSearch = '';      // Item search/selection
    public ?int    $manualItemId = null;        // Selected item ID
    public ?int    $manualLocationId = null;    // Selected location ID
    public string  $manualCaseCount = '1';      // Number of cases
    public string  $manualQtyPerCase = '1';     // Units per case
    public string  $manualUnitCost = '';        // Optional unit cost
    public string  $manualPreflightCost = '';   // Optional preflight cost
    public string  $manualDescription = '';     // Custom description
    public ?array  $manualItemOptions = null;   // Search results for item picker

    // ── Boot ──────────────────────────────────────────────────────────────────

    public function mount(): void
    {
        $changeable = \App\Support\StockGate::changeableIds(auth()->user());
        $main = InventoryLocation::mainId();
        // Never default to a location where this user cannot receive stock.
        if ($main !== null && in_array($main, $changeable, true)
            && InventoryLocation::whereKey($main)->where('status', 'active')->exists()) {
            $this->qaLocationId = $main;
            $this->initializeBarcodeFromRequest();
            return;
        }

        $first = InventoryLocation::where('status', 'active')
            ->whereIn('id', $changeable)->orderBy('name')->value('id');
        if ($first) {
            $this->qaLocationId = (int) $first;
        }
        $this->initializeBarcodeFromRequest();
    }

    private function initializeBarcodeFromRequest(): void
    {
        $code = trim((string) request()->query('barcode', ''));
        if ($code !== '' && mb_strlen($code) <= 255) {
            $this->scanInput = $code;
            $this->doLookup();
        }
    }

    // ── Computed ──────────────────────────────────────────────────────────────

    public function getLocationsProperty()
    {
        return InventoryLocation::where('status', 'active')->whereIn('id', \App\Support\StockGate::changeableIds(auth()->user()))->orderBy('name')->get(['id', 'name', 'type']);
    }

    public function getPalletsProperty()
    {
        return Pallet::orderByRaw("CASE WHEN status != 'received' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->get(['id', 'reference', 'status']);
    }

    // ── Mode switching ────────────────────────────────────────────────────────

    /**
     * Modes this page still offers.
     *
     * Receiving and staging left here for the pallet workflow, where the pallet
     * is the thing being worked on rather than one code at a time. Their code
     * stays — the receive-by-scan path is still what a pallet uses — but this
     * page is for fast lookup and quick add, and four tabs made it look like
     * four different jobs done in the same box.
     *
     * Guarded rather than only untabbed: the mode is public state, so a stale
     * page or a saved session could still ask for one that is no longer here
     * and land on a screen with no way back to it.
     */
    // 'receive' was written, documented on $mode and wired into submitScan(),
    // and then left out of this list — so switchMode() bounced it back to
    // lookup and roughly seven hundred lines of receiving code had no way in.
    public const MODES = ['lookup', 'quickadd', 'receive'];

    public function switchMode(string $mode): void
    {
        if (! in_array($mode, self::MODES, true)) {
            $mode = 'lookup';
        }

        $this->mode        = $mode;
        $this->scanInput   = '';
        $this->errorMessage = null;
        $this->result      = null;
        $this->adjustMode  = false;
        $this->qaFlash     = null;
        $this->rcvFlash    = null;
        $this->rcvError    = null;
        $this->keywordSearch  = '';
        $this->keywordOptions = null;
        if ($mode !== 'quickadd') {
            $this->selectedItemId = null;
            $this->selectedItem = null;
        }
        $this->unmatchedBarcode = '';
        $this->barcodeSuccess = null;
        $this->barcodeLinkOptions = null;
        $this->catalogSelectedItemId = null;
        $this->barcodeStep = 'catalog';
        $this->catalogPage = 1;
        $this->catalogCategory = '';
        $this->barcodeLinkSearch = '';
        $this->addStockAfterResolve = true;
    }

    // ── Unified scan entry point ──────────────────────────────────────────────

    // Each scan is submitted explicitly rather than triggering another
    // Livewire request as the barcode input synchronizes.

    /**
     * A code read by the camera, which arrives as a Livewire event rather than
     * as typing.
     *
     * Receiving is done at the pallet with a phone far more often than at a desk
     * with a scanner gun, so the camera has to reach the same place the keyboard
     * does — and submit on its own, because nobody is holding the phone and a
     * box and also tapping "Receive".
     */
    #[On('barcodeScanned')]
    public function barcodeScanned(string $barcode): void
    {
        $barcode = trim($barcode);

        if ($barcode === '') {
            return;
        }

        $this->scanInput = $barcode;
        $this->submitScan();
    }

    public function submitScan(): void
    {
        match ($this->mode) {
            'lookup'   => $this->doLookup(),
            'quickadd' => $this->doQuickAdd(),
            'receive'  => $this->doReceive(),
            default    => $this->doLookup(),
        };
    }

    public function clearScanInput(): void
    {
        $this->scanInput = '';
    }

    // ── Lookup mode ───────────────────────────────────────────────────────────

    private function doLookup(): void
    {
        $code = trim($this->scanInput);
        $this->scanInput    = '';
        $this->errorMessage = null;
        $this->adjustMode   = false;

        if ($code === '') {
            return;
        }

        $item = InventoryItem::findByScan($code);

        if (! $item) {
            $this->result       = null;
            $this->errorMessage = "This barcode is not linked to an inventory item yet.";
            $this->unmatchedBarcode = $code;
            $this->qaQty = '0';
            $this->addStockAfterResolve = true;
            $this->costWarnings = null;
            $this->dispatch('inventory-scanner-unknown', barcode: $code);
            return;
        }

        $this->unmatchedBarcode = '';
        $this->mode = 'quickadd';
        $this->selectScannedItem($item);
    }

    /**
     * Build and show the lookup result for an item already resolved — by
     * barcode/SKU scan above, or by name/SKU from the keyword search when
     * there is no scanner or barcode at hand.
     */
    private function lookupItem(InventoryItem $item): void
    {
        $this->errorMessage = null;
        $this->adjustMode   = false;
        $this->result       = $this->buildResultFromItem($item);
        $this->selectedItemId = $item->id;
        $this->selectedItem = $this->result;
        // Cost analysis is not needed to identify a scanned SKU. Keep the
        // scan response fast; detailed costs remain in the item result.
        $this->costWarnings = null;
    }

    public function openAdjust(): void
    {
        $this->adjustMode       = true;
        $this->adjustQty        = '';
        $this->adjustReason     = '';
        $cost = InventoryItem::find($this->result['id'] ?? null)?->suggestedReceiptCost();
        $this->adjustUnitCost = $cost === null ? '' : number_format($cost, 2, '.', '');
        $this->adjustLocationId = $this->result['stock'][0]['location_id'] ?? 0;
    }

    public function applyAdjust(): void
    {
        if (! $this->result) {
            return;
        }

        $this->validate(['adjustQty' => 'required|numeric']);
        $qty = (float) $this->adjustQty;
        if ($qty > 0) $this->validate(['adjustUnitCost' => 'required|numeric|min:0']);
        if ($qty == 0) {
            return;
        }

        $item     = InventoryItem::findOrFail($this->result['id']);
        $location = InventoryLocation::findOrFail($this->adjustLocationId);
        \App\Support\StockGate::authorize($location);

        // Through the service, not by hand. This wrote the stock row and then
        // its own movement, which meant no before/after, no transaction around
        // the pair, no low-stock check — and to_location_id set even when the
        // quantity went down, so a reduction was recorded as stock arriving.
        // That is the same fault that made the log read "+12" for an
        // adjustment that removed twelve.
        try {
            app(InventoryService::class)->adjustStockBy(
                $item,
                $location,
                $qty,
                $this->adjustReason ?: 'Manual scanner adjustment',
                unitCost: $qty > 0 ? (float) $this->adjustUnitCost : null,
            );
        } catch (\RuntimeException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->adjustMode = false;
        $item->refresh();
        $this->result = $this->buildResultFromItem($item);
    }

    // ── Quick Add mode ────────────────────────────────────────────────────────

    private function doQuickAdd(): void
    {
        $code = trim($this->scanInput);
        $this->scanInput = '';
        $this->qaFlash   = null;

        if ($code === '') {
            return;
        }

        if (! $this->qaLocationId) {
            $this->qaFlash = ['error' => 'Select a destination location before scanning.'];
            return;
        }

        $qty = (float) $this->qaQty;
        if (! is_numeric($this->qaQty) || ! is_finite($qty) || $qty <= 0) {
            $this->qaFlash = ['error' => 'Quantity must be greater than zero.'];
            return;
        }

        if (! $this->locations->contains('id', $this->qaLocationId)) {
            $this->qaFlash = ['error' => 'Choose an active destination you can manage.'];
            return;
        }

        $item = InventoryItem::findByScan($code);
        if (! $item) {
            $this->mode = 'lookup';
            $this->result = null;
            $this->selectedItemId = null;
            $this->selectedItem = null;
            $this->unmatchedBarcode = $code;
            $this->errorMessage = 'This barcode is not linked to an inventory item yet.';
            $this->barcodeLinkSearch = '';
            $this->barcodeLinkOptions = null;
            return;
        }

        $this->selectScannedItem($item);
    }

    /**
     * Book the configured quantity into the configured location for an item
     * already resolved — by barcode/SKU scan above, or by picking it from
     * the keyword search when there is no scanner or barcode at hand.
     */
    private function addQuickAddStock(InventoryItem $item, bool $createdItem): void
    {
        $qty = (float) $this->qaQty;

        if (! is_numeric($this->qaQty) || ! is_finite($qty) || $qty <= 0) {
            $this->qaFlash = ['error' => 'Quantity must be greater than zero.'];
            return;
        }

        $location = $this->locations->firstWhere('id', $this->qaLocationId);
        if ($location && ! \App\Support\StockGate::canChange(auth()->user(), $location)) {
            $this->qaFlash = ['error' => 'You cannot add stock at ' . $location->name . '.'];

            return;
        }
        if (! $location) {
            $this->qaFlash = ['error' => 'Selected location no longer exists.'];
            return;
        }

        $costInput = $createdItem ? $this->newItemCost : $this->qaReceiptCost;
        if ($costInput === '' || ! is_numeric($costInput) || ! is_finite((float) $costInput) || (float) $costInput < 0) {
            $this->qaFlash = ['error' => 'Enter the actual receipt unit cost (0 if free).'];
            return;
        }
        $receiptCost = $costInput === '' ? null : (float) $costInput;

        // Quick Add books real stock in, so it goes through the same path a
        // receipt does — with the before/after and the weighted-average update
        // that the hand-written version never did.
        app(InventoryService::class)->addStock(
            $item,
            $location,
            $qty,
            'opening',
            $createdItem ? 'Quick Add via scanner (new item)' : 'Quick Add via scanner',
            $receiptCost,
        );

        $this->qaFlash = [
            'name'     => $item->name,
            'qty'      => $qty,
            'location' => $location->name,
            'location_total' => (float) InventoryStock::query()->where('inventory_item_id', $item->id)->where('inventory_location_id', $location->id)->value('quantity'),
            'created'  => $createdItem,
        ];

        // Clear the name so the next scan does not silently reuse it.
        $this->qaName = '';
        $this->qaReceiptCost = '';
    }

    /**
     * Select an item found via the keyword search below the scan box and
     * carry out whatever the current mode does with a resolved item —
     * without ever needing a barcode.
     */
    public function selectKeywordItem(int $itemId): void
    {
        $item = InventoryItem::find($itemId);
        $this->keywordSearch  = '';
        $this->keywordOptions = null;

        if (! $item) {
            return;
        }

        match ($this->mode) {
            'lookup'   => $this->lookupItem($item),
            'quickadd' => $this->selectScannedItem($item),
            default    => null,
        };
    }

    private function selectScannedItem(InventoryItem $item): void
    {
        $cost = $item->suggestedReceiptCost();
        $this->qaReceiptCost = $cost === null ? '' : number_format($cost, 2, '.', '');
        $this->selectedItemId = $item->id;
        $this->reset('itemPhoto');
        $this->photoFeedback = null;
        $this->selectedItem = $this->buildResultFromItem($item);
        $this->dispatch('vx-scanner-item-ready');
        $this->unmatchedBarcode = '';
        $this->errorMessage = null;
        $this->qaFlash = null;
    }

    /**
     * Optional camera/gallery photo for the resolved item. This never changes stock.
     * Existing product images are preserved unless the operator explicitly replaces one.
     */
    public function saveSelectedItemPhoto(): void
    {
        $this->photoFeedback = null;
        $item = $this->selectedItemId ? InventoryItem::find($this->selectedItemId) : null;
        if (! $item) {
            $this->addError('itemPhoto', 'Select an inventory item before saving a photo.');
            return;
        }

        $this->validate([
            'itemPhoto' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);

        try {
            $previousPath = $item->image_path;
            $newPath = $this->itemPhoto->store('inventory-items', InventoryItem::IMAGE_DISK);
            if (! $newPath) {
                throw new \RuntimeException('The image could not be stored.');
            }
            try {
                $item->update(['image_path' => $newPath]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Storage::disk(InventoryItem::IMAGE_DISK)->delete($newPath);
                throw $e;
            }
            if ($previousPath && $previousPath !== $newPath) {
                \Illuminate\Support\Facades\Storage::disk(InventoryItem::IMAGE_DISK)->delete($previousPath);
            }
            $this->reset('itemPhoto');
            $this->photoFeedback = 'Item photo saved.';
            $this->selectedItem = $this->buildResultFromItem($item->fresh());
        } catch (\Throwable $e) {
            report($e);
            $this->addError('itemPhoto', 'Could not save the photo. Please try again.');
        }
    }

    public function addSelectedStock(): void
    {
        $item = $this->selectedItemId ? InventoryItem::find($this->selectedItemId) : null;
        if (! $item) {
            $this->qaFlash = ['error' => 'Scan or select an item first.'];
            return;
        }

        $this->addQuickAddStock($item, false);
        if ($this->qaFlash && ! isset($this->qaFlash['error'])) {
            $this->selectedItem = $this->buildResultFromItem($item->fresh());
            $this->result = $this->selectedItem;
        }
    }

    /** Catalog picker: server-side filtering, pagination and preview; no large Livewire payloads. */
    public function getCatalogCategoriesProperty(): array
    {
        return InventoryItem::query()->where('is_active', true)->whereNotNull('category')
            ->where('category', '!=', '')->distinct()->orderBy('category')
            ->pluck('category')->all();
    }

    public function getCatalogSelectedItemProperty(): ?array
    {
        if (! $this->catalogSelectedItemId) return null;
        $item = InventoryItem::query()->where('is_active', true)->find($this->catalogSelectedItemId);
        if (! $item) return null;
        return [
            'id' => $item->id, 'name' => $item->name, 'sku' => $item->sku,
            'category' => $item->category, 'image' => $item->imageUrl(),
            'quantity' => (float) $item->totalQuantity(),
            'price' => $item->sale_price,
        ];
    }

    public function openBarcodeCatalog(): void
    {
        $this->barcodeStep = 'catalog';
        $this->refreshBarcodeCatalog();
    }

    public function refreshBarcodeCatalog(): void
    {
        $term = trim($this->barcodeLinkSearch);
        $query = InventoryItem::query()->where('is_active', true);
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('sku', 'like', "%{$term}%")
                    ->orWhere('barcode', 'like', "%{$term}%");
            });
        }
        if ($this->catalogCategory !== '') $query->where('category', $this->catalogCategory);
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / $this->catalogPerPage));
        $this->catalogPage = max(1, min($this->catalogPage, $pages));
        $query = $this->catalogSort === 'newest'
            ? $query->orderByDesc('id')
            : $query->orderBy('name')->orderBy('id');
        $this->barcodeLinkOptions = [
            'items' => $query->forPage($this->catalogPage, $this->catalogPerPage)->get()
                ->map(fn ($item) => [
                    'id' => $item->id, 'name' => $item->name, 'sku' => $item->sku,
                    'category' => $item->category, 'image' => $item->imageUrl(),
                    'quantity' => (float) $item->totalQuantity(),
                ])->all(),
            'total' => $total, 'pages' => $pages,
        ];
    }

    public function updatedBarcodeLinkSearch(): void
    {
        $this->catalogPage = 1;
        $this->refreshBarcodeCatalog();
    }

    public function updatedCatalogCategory(): void
    {
        $this->catalogPage = 1;
        $this->refreshBarcodeCatalog();
    }

    public function updatedCatalogSort(): void
    {
        $this->catalogPage = 1;
        $this->refreshBarcodeCatalog();
    }

    public function catalogGoToPage(int $page): void
    {
        $this->catalogPage = $page;
        $this->refreshBarcodeCatalog();
    }

    public function catalogSelectItem(int $id): void
    {
        if (InventoryItem::query()->where('is_active', true)->whereKey($id)->exists()) {
            $this->catalogSelectedItemId = $id;
            $this->barcodeStep = 'confirm';
        }
    }

    public function barcodeBackToCatalog(): void
    {
        $this->barcodeStep = 'catalog';
    }

    private function validateOptionalInitialStock(): bool
    {
        if (! $this->addStockAfterResolve) return true;
        if (! is_numeric($this->qaQty) || ! is_finite((float) $this->qaQty) || (float) $this->qaQty < 0) {
            $this->errorMessage = 'Enter a valid stock quantity of zero or greater.';
            return false;
        }
        if ((float) $this->qaQty > 0 && (! $this->qaLocationId || ! $this->locations->contains('id', $this->qaLocationId))) {
            $this->errorMessage = 'Select a permitted stock location.';
            return false;
        }
        return true;
    }

    public function linkScannedBarcode(int $itemId): void
    {
        if (! $this->validateOptionalInitialStock()) return;
        $code = trim($this->unmatchedBarcode);
        if ($code === '' || mb_strlen($code) > 255) {
            $this->errorMessage = 'Scan a valid barcode first.';
            return;
        }
        $item = InventoryItem::find($itemId);
        if (! $item) {
            $this->errorMessage = 'The selected item was not found.';
            return;
        }
        if (InventoryItem::findByScan($code)) {
            $this->errorMessage = 'This code is already assigned to an item. Scan it again.';
            return;
        }

        $withStock = $this->addStockAfterResolve && (float) $this->qaQty > 0;
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($item, $code, $withStock) {
                if (InventoryItem::findByScan($code)) {
                    throw new \RuntimeException('This barcode has already been assigned.');
                }
                \App\Models\ProductIdentity::create([
                    'product_id' => $item->id,
                    'type' => \App\Models\ProductIdentity::TYPE_BARCODE,
                    'value' => $code,
                    'confirmed_by' => auth()->id(),
                    'confirmed_at' => now(),
                ]);
                if ($withStock) {
                    $this->addQuickAddStock($item, false);
                    if (isset($this->qaFlash['error'])) {
                        throw new \RuntimeException($this->qaFlash['error']);
                    }
                }
            });
        } catch (\Throwable $e) {
            report($e);
            $this->errorMessage = 'Could not save barcode and stock: ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'Please try again.');
            return;
        }
        $stock = $withStock ? $this->qaFlash : null;
        $this->unmatchedBarcode = '';
        $this->barcodeLinkSearch = '';
        $this->barcodeLinkOptions = null;
        $this->mode = 'quickadd';
        $this->selectScannedItem($item);
        $this->barcodeSuccess = ['action' => 'linked', 'barcode' => $code, 'name' => $item->name, 'item_id' => $item->id, 'stock' => $stock, 'stock_error' => null];
    }

    public function createScannedItem(): void
    {
        if (! $this->validateOptionalInitialStock()) return;
        $code = trim($this->unmatchedBarcode);
        $name = trim($this->newItemName);
        if ($code === '' || mb_strlen($code) > 255 || $name === '' || mb_strlen($name) > 255) {
            $this->errorMessage = 'Enter an item name and scan a valid barcode.';
            return;
        }
        if (InventoryItem::findByScan($code)) {
            $this->errorMessage = 'This barcode now belongs to an item. Scan it again.';
            return;
        }
        if ($this->newItemCost !== '' && (! is_numeric($this->newItemCost) || (float) $this->newItemCost < 0)) {
            $this->errorMessage = 'Enter a valid non-negative item cost.';
            return;
        }
        if ($this->newItemPrice !== '' && (! is_numeric($this->newItemPrice) || (float) $this->newItemPrice < 0)) {
            $this->errorMessage = 'Enter a valid non-negative price.';
            return;
        }
        if ($this->newItemPhoto) {
            $this->validate(['newItemPhoto' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:5120']]);
        }
        $withStock = $this->addStockAfterResolve;
        try {
            $item = \Illuminate\Support\Facades\DB::transaction(function () use ($code, $name, $withStock) {
                if (InventoryItem::findByScan($code)) {
                    throw new \RuntimeException('This barcode has already been assigned.');
                }
                $item = InventoryItem::create([
                    'name' => $name,
                    'barcode' => $code,
                    'unit_cost' => $this->newItemCost === '' ? null : (float) $this->newItemCost,
                    'sale_price' => $this->newItemPrice === '' ? null : (float) $this->newItemPrice,
                    'is_active' => true,
                ]);
                if ($withStock) {
                    $this->addQuickAddStock($item, true);
                    if (isset($this->qaFlash['error'])) {
                        throw new \RuntimeException($this->qaFlash['error']);
                    }
                }
                return $item;
            });
        } catch (\Throwable $e) {
            report($e);
            $this->errorMessage = 'Could not create item: ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'Please check the details and try again.');
            return;
        }
        $stock = $withStock ? $this->qaFlash : null;
        $photoError = null;
        if ($this->newItemPhoto) {
            try {
                $photoPath = $this->newItemPhoto->store('inventory-items', InventoryItem::IMAGE_DISK);
                if (! $photoPath) throw new \RuntimeException('Photo storage failed.');
                $item->update(['image_path' => $photoPath]);
            } catch (\Throwable $e) {
                report($e);
                $photoError = 'Item saved, but its photo could not be uploaded. Use Update Item Photo to retry.';
            }
            $this->reset('newItemPhoto');
        }
        $this->newItemName = '';
        $this->newItemCost = '';
        $this->newItemPrice = '';
        $this->unmatchedBarcode = '';
        $this->mode = 'quickadd';
        $this->selectScannedItem($item);
        $this->barcodeSuccess = ['action' => 'created', 'barcode' => $code, 'name' => $item->name, 'item_id' => $item->id, 'stock' => $stock, 'stock_error' => $photoError];
    }

    private function quickAddResolvedItem(InventoryItem $item): void
    {
        $this->qaFlash = null;

        if (! $this->qaLocationId) {
            $this->qaFlash = ['error' => 'Select a destination location before adding stock.'];
            return;
        }

        $qty = (float) $this->qaQty;
        if ($qty <= 0) {
            $this->qaFlash = ['error' => 'Quantity must be greater than zero.'];
            return;
        }

        $this->addQuickAddStock($item, false);
    }

    public function updatedKeywordSearch(): void
    {
        $this->searchKeywordItems();
    }

    public function searchKeywordItems(): void
    {
        $search = trim($this->keywordSearch);
        if (mb_strlen($search) < 3) {
            $this->keywordOptions = null;
            return;
        }

        // sku/barcode are uniquely indexed but only for exact/prefix lookups
        // — a leading-wildcard LIKE can't use that index, so those two stay
        // prefix-only here while name (unindexed, the point of this search)
        // keeps matching anywhere. Ordered so a name that starts with the
        // search shows before one that merely contains it somewhere.
        $this->keywordOptions = InventoryItem::where('is_active', true)
            ->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "{$search}%")
                  ->orWhere('barcode', 'like', "{$search}%");
            })
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', ["{$search}%"])
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'sku', 'barcode'])
        ->map(fn ($item) => [
            'id'      => $item->id,
            'name'    => $item->name,
            'sku'     => $item->sku,
            'barcode' => $item->barcode,
        ])
        ->toArray();
    }

    // ── Receive Pallet mode ───────────────────────────────────────────────────

    public function updatedRcvPalletId(): void
    {
        $this->rcvFlash   = null;
        $this->rcvError   = null;
        $this->scanInput  = '';

        if ($this->rcvPalletId) {
            $this->refreshPalletProgress();
        } else {
            $this->rcvProgress = null;
        }
    }

    private function doReceive(): void
    {
        $code = trim($this->scanInput);
        $this->scanInput = '';
        $this->rcvFlash  = null;
        $this->rcvError  = null;
        $this->lastScannedLineId = null;

        if ($code === '') {
            return;
        }

        if (! $this->rcvPalletId) {
            $this->rcvError = 'Select a pallet first.';
            return;
        }

        $pallet = Pallet::find($this->rcvPalletId);
        if (! $pallet) {
            $this->rcvError = 'Pallet not found.';
            return;
        }

        try {
            $result = app(ReceivingService::class)->receiveLineByItemCode($pallet, $code);
            $this->rcvFlash = "Received {$result['item_name']} — {$result['cases_received']} case(s) added to stock.";
            $this->lastScannedLineId = $result['line_id'] ?? null;
        } catch (RuntimeException $e) {
            $this->rcvError = $e->getMessage();
        }

        $this->refreshPalletProgress();
    }

    // ── Receiving without a scan ──────────────────────────────────────────────

    /**
     * The three answers a delivery actually has, per line.
     *
     * "Did it turn up" has three answers — all of it, some of it, none of it —
     * and only the first and a barcode-at-a-time were reachable. Which one you
     * could give also depended on which page you had open: the scanning station
     * had one set, the pallet page another, the review modal a third. They are
     * all here now, next to the scan box, so scanning is a way to fill the
     * count in rather than a different screen.
     */
    public function receiveAllOfLine(int $lineId): void
    {
        $this->withLine($lineId, function (PalletLine $line) {
            $count = app(ReceivingService::class)->receiveAllCasesForLine($line);

            $this->rcvFlash = "Received all {$count} case(s) of \"{$line->description}\".";
        });
    }

    public function receiveSomeOfLine(int $lineId, $cases): void
    {
        $this->withLine($lineId, function (PalletLine $line) use ($cases) {
            $result = app(ReceivingService::class)->receiveSomeCases($line, (int) $cases);

            $this->rcvFlash = "Received {$result['added']} case(s) of \"{$line->description}\" "
                . "({$result['received']} of {$result['expected']} in).";
        });
    }

    public function markLineShort(int $lineId): void
    {
        $this->withLine($lineId, function (PalletLine $line) {
            $result = app(ReceivingService::class)->markLineShort($line);

            $this->rcvFlash = $result['short'] > 0
                ? "Reported {$result['short']} case(s) of \"{$line->description}\" as missing."
                : "\"{$line->description}\" is already fully received.";
        });
    }

    /**
     * Run one line action against the selected pallet, or say why not.
     *
     * Scoped to $rcvPalletId on purpose: the line id arrives from the browser,
     * and without the pallet in the where clause it would address any line in
     * the database.
     */
    private function withLine(int $lineId, callable $callback): void
    {
        $this->rcvFlash = null;
        $this->rcvError = null;

        if (! $this->rcvPalletId) {
            $this->rcvError = 'Select a pallet first.';

            return;
        }

        $line = PalletLine::where('id', $lineId)
            ->where('pallet_id', $this->rcvPalletId)
            ->first();

        if (! $line) {
            $this->rcvError = 'That line is not on this pallet.';

            return;
        }

        try {
            $callback($line);
        } catch (\Throwable $e) {
            $this->rcvError = $e->getMessage();
        }

        $this->refreshPalletProgress();
    }

    // ── Receiving with no manifest ────────────────────────────────────────────

    /**
     * Start receiving a delivery nobody typed up first.
     *
     * The manifest was a gate: "Start receiving" only appeared once lines
     * existed, so a box that turned up unannounced had to be keyed in as
     * expectations before anything could be put away — expectations nothing
     * downstream reads. Every column on a pallet is nullable, so a delivery
     * with no paperwork is a perfectly good pallet; the lines get added as
     * they come out of the box.
     */
    public function startBlankPallet(): void
    {
        $this->rcvFlash = null;
        $this->rcvError = null;

        $pallet = Pallet::create([
            'reference'  => 'Walk-in ' . now()->format('M j, H:i'),
            'status'     => 'receiving',
            'created_by' => auth()->id(),
            'notes'      => 'Started from the scanner with no manifest.',
        ]);

        $this->mode        = 'receive';
        $this->rcvPalletId = $pallet->id;
        $this->rcvFlash    = 'Started ' . $pallet->reference . '. Add items as you unpack them.';

        $this->refreshPalletProgress();
    }

    /**
     * Put something in that was never on the manifest, and receive it now.
     *
     * One step, because adding a line and then receiving it are the same
     * intention when the thing is already in your hand. Works on a blank
     * pallet and on a manifested one that turned up with an extra.
     */
    public function receiveUnlistedItem(int $itemId, int $locationId, $cases = 1, $qtyPerCase = 1, $unitCost = null): void
    {
        $this->rcvFlash = null;
        $this->rcvError = null;

        if (! $this->rcvPalletId) {
            $this->rcvError = 'Select or start a pallet first.';

            return;
        }

        $pallet   = Pallet::find($this->rcvPalletId);
        $item     = InventoryItem::find($itemId);
        $location = InventoryLocation::find($locationId);

        if (! $pallet || ! $item || ! $location) {
            $this->rcvError = 'Pallet, item or location not found.';

            return;
        }

        if (! \App\Support\StockGate::canChange(auth()->user(), $location)) {
            $this->rcvError = 'You cannot receive stock at this location.';
            return;
        }
        if ($unitCost === null || $unitCost === '' || ! is_numeric($unitCost) || ! is_finite((float) $unitCost) || (float) $unitCost <= 0) {
            $this->rcvError = 'Enter the actual positive pallet unit cost. For explicitly free stock, use Quick Add with a zero cost.';
            return;
        }
        $cases      = max(1, (int) $cases);
        $qtyPerCase = max(1, (float) $qtyPerCase);

        try {
            $line = PalletLine::create([
                'pallet_id'             => $pallet->id,
                'line_number'           => ((int) $pallet->lines()->max('line_number')) + 1,
                'description'           => $item->name,
                'vendor_description'    => $item->name,
                'inventory_item_id'     => $item->id,
                'inventory_location_id' => $location->id,
                'case_count'            => $cases,
                'quantity_per_case'     => $qtyPerCase,
                'unit_cost'             => (float) $unitCost,
                'line_status'           => 'pending',
            ]);

            $received = app(ReceivingService::class)->receiveAllCasesForLine($line);

            $this->rcvFlash = "Added and received {$received} case(s) of \"{$item->name}\".";
        } catch (\Throwable $e) {
            $this->rcvError = $e->getMessage();
        }

        $this->refreshPalletProgress();
    }

    /**
     * Add what is in your hand to the delivery, priced.
     *
     * receiveUnlistedItem() shipped with a $unitCost parameter and nothing on
     * screen to call it, so a box that turned up unlisted could not be added
     * at all — and the two manifest editors that do take a cost are the screen
     * you are not standing at with the box.
     *
     * Defaults the destination to the configured receiving location so the
     * common case is item, count, done.
     */
    public function addUnlistedToDelivery(): void
    {
        $locationId = $this->manualLocationId
            ?: (int) (Setting::get('default_receiving_location_id') ?: 0)
            ?: (int) InventoryLocation::orderBy('name')->value('id');

        if (! $this->manualItemId) {
            $this->rcvError = 'Pick an item first.';

            return;
        }

        $this->receiveUnlistedItem(
            (int) $this->manualItemId,
            $locationId,
            $this->manualCaseCount,
            $this->manualQtyPerCase,
            $this->manualUnitCost === '' ? null : $this->manualUnitCost,
        );

        if (! $this->rcvError) {
            $this->resetUnlistedForm();
        }
    }

    private function resetUnlistedForm(): void
    {
        $this->manualItemId      = null;
        $this->manualItemSearch  = '';
        $this->manualItemOptions = null;
        $this->manualCaseCount   = '1';
        $this->manualQtyPerCase  = '1';
        $this->manualUnitCost    = '';
    }

    // ── Pallet Staging (Advanced Feature) ──────────────────────────────────────

    public function stagePallet(): void
    {
        if (!$this->stagingVendorId || !$this->stagingReference) {
            return;
        }

        // If packing slip uploaded, analyze it first before creating pallet
        if ($this->stagingPackingSlipFile) {
            $this->analyzePackingSlip();
            return;
        }

        // No packing slip - create pallet directly
        $this->createStagedPallet();
    }

    private function analyzePackingSlip(): void
    {
        try {
            $file = $this->stagingPackingSlipFile;
            $filePath = $file->store('packing-slips', 'public');

            $analyzer = app(PackingSlipAnalyzerService::class);
            $analysis = $analyzer->analyzePackingSlip($filePath);

            $this->packingSlipAnalysis = $analysis;
            $this->showPackingSlipAnalysis = true;

            Notification::make()
                ->title('Packing Slip Analyzed')
                ->body("Found {$analysis['total_matched']} matched items and {$analysis['total_suggested']} new items to create.")
                ->success()
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Analysis Failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function confirmPackingSlipAnalysis(): void
    {
        if (!$this->packingSlipAnalysis) {
            return;
        }

        try {
            $createdItemsCount = 0;

            // Create suggested items if selected
            if (!empty($this->selectedSuggestedItems)) {
                $suggestions = array_filter(
                    $this->packingSlipAnalysis['suggested_items'],
                    fn ($item, $idx) => in_array($idx, $this->selectedSuggestedItems),
                    ARRAY_FILTER_USE_BOTH
                );

                if (!empty($suggestions)) {
                    $analyzer = app(PackingSlipAnalyzerService::class);
                    $created = $analyzer->createItemsFromSuggestions(
                        array_values($suggestions),
                        auth()->id()
                    );

                    if (!empty($created)) {
                        $createdItemsCount = count($created);
                        Notification::make()
                            ->title('Items Created')
                            ->body($createdItemsCount . ' new inventory items created from packing slip.')
                            ->success()
                            ->send();
                    }
                }
            }

            // Create pallet with uploaded packing slip
            $pallet = $this->createStagedPallet();

            // Create pending pallet lines from packing slip analysis
            if (!empty($this->selectedMatchedItems) || !empty($this->selectedSuggestedItems)) {
                $pendingLinesCount = $this->createPendingPalletLinesFromAnalysis($pallet);

                if ($pendingLinesCount > 0) {
                    Notification::make()
                        ->title('Pending Items Created')
                        ->body($pendingLinesCount . ' items staged as pending. Scan items to confirm receipt.')
                        ->info()
                        ->send();
                }
            }

            $this->showPackingSlipAnalysis = false;
            $this->packingSlipAnalysis = null;
            $this->selectedSuggestedItems = [];
            $this->selectedMatchedItems = [];
        } catch (\Exception $e) {
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    private function createPendingPalletLinesFromAnalysis(Pallet $pallet): int
    {
        $count = 0;

        // Create pending lines from matched items
        if (!empty($this->selectedMatchedItems) && !empty($this->packingSlipAnalysis['matched_items'])) {
            foreach ($this->selectedMatchedItems as $idx) {
                if (!isset($this->packingSlipAnalysis['matched_items'][$idx])) {
                    continue;
                }

                $match = $this->packingSlipAnalysis['matched_items'][$idx];
                PalletLine::create([
                    'pallet_id' => $pallet->id,
                    'line_number' => $pallet->lines()->max('line_number') + 1 ?? 1,
                    'description' => $match['item_name'],
                    'vendor_description' => $match['extracted_name'],
                    'inventory_item_id' => $match['item_id'] ?? null,
                    'case_count' => (int) ($match['extracted_qty'] ?? 1),
                    'quantity_per_case' => 1,
                    'preflight_cost' => (float) ($match['extracted_cost'] ?? 0),
                    'line_status' => 'pending',
                ]);
                $count++;
            }
        }

        // Create pending lines from suggested items (which were created above)
        if (!empty($this->selectedSuggestedItems) && !empty($this->packingSlipAnalysis['suggested_items'])) {
            foreach ($this->selectedSuggestedItems as $idx) {
                if (!isset($this->packingSlipAnalysis['suggested_items'][$idx])) {
                    continue;
                }

                $suggestion = $this->packingSlipAnalysis['suggested_items'][$idx];

                // Find the newly created item by SKU
                $item = InventoryItem::where('sku', $suggestion['sku'] ?? null)->first();
                if (!$item) {
                    continue;
                }

                PalletLine::create([
                    'pallet_id' => $pallet->id,
                    'line_number' => $pallet->lines()->max('line_number') + 1 ?? 1,
                    'description' => $suggestion['name'],
                    'vendor_description' => $suggestion['name'],
                    'inventory_item_id' => $item->id,
                    'case_count' => (int) ($suggestion['qty'] ?? 1),
                    'quantity_per_case' => 1,
                    'preflight_cost' => (float) ($suggestion['unit_cost'] ?? 0),
                    'line_status' => 'pending',
                ]);
                $count++;
            }
        }

        return $count;
    }

    public function cancelPackingSlipAnalysis(): void
    {
        $this->showPackingSlipAnalysis = false;
        $this->packingSlipAnalysis = null;
        $this->selectedSuggestedItems = [];
        $this->selectedMatchedItems = [];
    }

    public function openManualLineEntry(): void
    {
        if (! $this->stagingPalletId) {
            Notification::make()
                ->title('Error')
                ->body('Stage a pallet first before adding items.')
                ->danger()
                ->send();
            return;
        }

        $this->showManualLineEntry = true;
        $this->resetManualLineForm();
        $this->manualLocationId = $this->qaLocationId ?: InventoryLocation::orderBy('name')->value('id');
    }

    /**
     * Livewire hook rather than a wire:keydown binding.
     *
     * keydown misses every way text arrives that is not a person typing —
     * paste, autofill, and a USB barcode scanner, which is the one that
     * matters on this page. The model is already .live, so reacting to the
     * update covers all of them.
     */
    public function updatedManualItemSearch(): void
    {
        $this->searchManualItems();
    }

    public function searchManualItems(): void
    {
        $search = trim($this->manualItemSearch);
        if (strlen($search) < 2) {
            $this->manualItemOptions = null;
            return;
        }

        $this->manualItemOptions = InventoryItem::where(function ($q) use ($search) {
            $q->where('name', 'like', "%{$search}%")
              ->orWhere('sku', 'like', "%{$search}%")
              ->orWhere('barcode', 'like', "%{$search}%");
        })
        ->limit(10)
        ->get(['id', 'name', 'sku', 'barcode', 'unit_cost'])
        ->map(fn ($item) => [
            'id' => $item->id,
            'name' => $item->name,
            'sku' => $item->sku,
            'barcode' => $item->barcode,
            'unit_cost' => (float) $item->unit_cost,
        ])
        ->toArray();
    }

    public function selectManualItem(int $itemId): void
    {
        $item = InventoryItem::find($itemId);
        if ($item) {
            $this->manualItemId = $item->id;
            $this->manualItemSearch = $item->name;
            $this->manualItemOptions = null;
            $cost = $item->suggestedReceiptCost();
            $this->manualUnitCost = $cost === null ? '' : number_format($cost, 2, '.', '');
        }
    }

    public function addManualLine(): void
    {
        if (! $this->stagingPalletId || ! $this->manualItemId || ! $this->manualLocationId) {
            Notification::make()
                ->title('Error')
                ->body('Item, location, and pallet are required.')
                ->danger()
                ->send();
            return;
        }

        try {
            $pallet = Pallet::find($this->stagingPalletId);
            $item = InventoryItem::find($this->manualItemId);
            $location = InventoryLocation::find($this->manualLocationId);

            if (! $pallet || ! $item || ! $location) {
                throw new RuntimeException('Pallet, item, or location not found.');
            }

            $caseCount = (int) $this->manualCaseCount ?: 1;
            $qtyPerCase = (float) $this->manualQtyPerCase ?: 1;
            $unitCost = (float) $this->manualUnitCost ?: 0;
            $preflightCost = (float) $this->manualPreflightCost ?: 0;

            PalletLine::create([
                'pallet_id' => $pallet->id,
                'line_number' => $pallet->lines()->max('line_number') + 1 ?? 1,
                'description' => $this->manualDescription ?: $item->name,
                'vendor_description' => $this->manualDescription ?: $item->name,
                'inventory_item_id' => $item->id,
                'inventory_location_id' => $location->id,
                'case_count' => $caseCount,
                'quantity_per_case' => $qtyPerCase,
                'unit_cost' => $unitCost,
                'preflight_cost' => $preflightCost,
                'line_status' => 'pending',
            ]);

            Notification::make()
                ->title('Item Added')
                ->body($item->name . ' added as pending item.')
                ->success()
                ->send();

            $this->resetManualLineForm();
            $this->showManualLineEntry = false;
            $this->refreshPalletProgress();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function cancelManualLineEntry(): void
    {
        $this->showManualLineEntry = false;
        $this->resetManualLineForm();
    }

    #[On('clearScannedHighlight')]
    public function clearScannedHighlight(): void
    {
        $this->lastScannedLineId = null;
    }

    private function resetManualLineForm(): void
    {
        $this->manualItemSearch = '';
        $this->manualItemId = null;
        $this->manualLocationId = $this->qaLocationId ?: InventoryLocation::orderBy('name')->value('id');
        $this->manualCaseCount = '1';
        $this->manualQtyPerCase = '1';
        $this->manualUnitCost = '';
        $this->manualPreflightCost = '';
        $this->manualDescription = '';
        $this->manualItemOptions = null;
    }

    private function createStagedPallet(): Pallet
    {
        $pallet = Pallet::create([
            'vendor_id' => $this->stagingVendorId,
            'reference' => $this->stagingReference,
            'status' => 'pending',
            'stage' => Pallet::STAGE_STAGED,
            'staged_at' => now(),
            'expected_delivery_date' => $this->stagingExpectedDeliveryDate ? \Carbon\Carbon::parse($this->stagingExpectedDeliveryDate) : null,
            'created_by' => auth()->id(),
        ]);

        // Handle packing slip upload if provided
        if ($this->stagingPackingSlipFile) {
            $file = $this->stagingPackingSlipFile;
            $filePath = $file->store('packing-slips', 'public');
            $fileSize = $file->getSize();
            $mimeType = $file->getMimeType();
            $originalName = $file->getClientOriginalName();

            PalletPackingSlip::create([
                'pallet_id' => $pallet->id,
                'file_path' => $filePath,
                'original_filename' => $originalName,
                'file_size' => $fileSize,
                'mime_type' => $mimeType,
                'uploaded_by' => auth()->id(),
            ]);
        }

        $this->showPalletStaging = false;
        $this->stagingPalletId = $pallet->id;
        $this->stagingVendorId = '';
        $this->stagingReference = '';
        $this->stagingExpectedDeliveryDate = null;
        $this->stagingPackingSlipFile = null;

        Notification::make()
            ->title('Pallet Staged')
            ->body('Ready to start receiving items.')
            ->success()
            ->send();

        // Start receiving session for this pallet
        $this->startReceivingSession($pallet->id);

        return $pallet;
    }

    public function startReceivingSession(?int $palletId = null): void
    {
        if (!$palletId && !$this->rcvPalletId) {
            return;
        }

        $palletId = $palletId ?? $this->rcvPalletId;

        // End any existing session
        if ($this->currentSessionId) {
            $session = ScannerReceivingSession::find($this->currentSessionId);
            if ($session?->isActive()) {
                $session->end();
            }
        }

        // Create new session
        $session = ScannerReceivingSession::create([
            'pallet_id' => $palletId,
            'user_id' => auth()->id(),
            'mode' => $this->scanMode,
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        $this->currentSessionId = $session->id;
        $this->scannedCodes = [];

        // Update pallet stage
        $pallet = Pallet::find($palletId);
        $pallet->update([
            'stage' => Pallet::STAGE_RECEIVING,
            'receiving_started_at' => now(),
            'status' => 'receiving',
        ]);
    }

    public function endReceivingSession(): void
    {
        if ($this->currentSessionId) {
            $session = ScannerReceivingSession::find($this->currentSessionId);
            if ($session?->isActive()) {
                $session->end();
            }
        }
        $this->currentSessionId = null;
        $this->scannedCodes = [];
    }

    public function exportSessionReport(): void
    {
        if (!$this->currentSessionId) {
            Notification::make()
                ->title('Error')
                ->body('No active session to export')
                ->danger()
                ->send();
            return;
        }

        $session = ScannerReceivingSession::find($this->currentSessionId);
        if (!$session) {
            return;
        }

        try {
            $reportService = app(ReceivingReportService::class);
            $filePath = $reportService->generateSessionReport($session);

            Notification::make()
                ->title('Report Generated')
                ->body('Session report created and available in reports folder')
                ->success()
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function exportPalletReport(): void
    {
        if (!$this->rcvPalletId) {
            Notification::make()
                ->title('Error')
                ->body('No pallet selected')
                ->danger()
                ->send();
            return;
        }

        $pallet = Pallet::find($this->rcvPalletId);
        if (!$pallet) {
            return;
        }

        try {
            $reportService = app(ReceivingReportService::class);
            $filePath = $reportService->generatePalletReport($pallet);

            Notification::make()
                ->title('Report Generated')
                ->body('Pallet report created and available in reports folder')
                ->success()
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openCostAdjust(int $lineId): void
    {
        $line = PalletLine::find($lineId);
        if ($line) {
            $this->costAdjustLineId = $lineId;
            $this->costAdjustNewCost = (string) $line->unit_cost;
            $this->costAdjustReason = '';
            $this->showCostAdjust = true;
        }
    }

    public function applyCostAdjust(): void
    {
        if (!$this->costAdjustLineId) {
            return;
        }

        $line = PalletLine::find($this->costAdjustLineId);
        if (!$line) {
            return;
        }

        $newCost = (float) $this->costAdjustNewCost;
        if ($newCost < 0) {
            return;
        }

        $costService = app(InventoryCostService::class);
        $costService->recordCostChange(
            $line,
            $newCost,
            $this->costAdjustReason ?: 'Cost adjusted during receiving',
            auth()->id()
        );

        $this->showCostAdjust = false;
        $this->costAdjustLineId = null;
        $this->costAdjustNewCost = '';
        $this->costAdjustReason = '';
        $this->refreshPalletProgress();
    }

    public function bulkReceivePallet(): void
    {
        if (!$this->rcvPalletId) {
            $this->rcvError = 'No pallet selected.';
            return;
        }

        $pallet = Pallet::findOrFail($this->rcvPalletId);
        $lines = $pallet->lines()->get();

        if ($lines->isEmpty()) {
            $this->rcvError = 'This pallet has no line items to receive.';
            return;
        }

        // Check if all lines are mapped
        $unmappedLines = $lines->filter(fn ($l) => !$l->inventory_item_id);
        if ($unmappedLines->isNotEmpty()) {
            $this->rcvError = 'Cannot bulk receive: ' . count($unmappedLines) . ' line(s) are unmapped.';
            return;
        }

        try {
            $receivingService = app(ReceivingService::class);
            $receivingService->receivePallet($pallet);

            $pallet->update([
                'status' => 'received',
                'stage' => Pallet::STAGE_RECEIVED,
                'received_date' => now(),
            ]);

            $this->rcvFlash = 'Pallet fully received! ' . count($lines) . ' line items processed.';
            $this->rcvPalletId = null;
            $this->rcvProgress = null;

            Notification::make()
                ->title('Pallet Received')
                ->body('All ' . count($lines) . ' line items have been received and inventory updated.')
                ->success()
                ->send();
        } catch (\Exception $e) {
            $this->rcvError = 'Bulk receive failed: ' . $e->getMessage();
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    private function recordScannedCode(string $code): void
    {
        if ($this->currentSessionId) {
            $this->scannedCodes[] = $code;
            $session = ScannerReceivingSession::find($this->currentSessionId);
            if ($session) {
                $session->update([
                    'items_scanned' => count($this->scannedCodes),
                    'last_activity_at' => now(),
                ]);
            }
        }
    }

    public function getPendingItemsProperty()
    {
        if (! $this->rcvPalletId) {
            return [];
        }

        $pallet = Pallet::find($this->rcvPalletId);
        if (! $pallet) {
            return [];
        }

        return $pallet->lines()
            ->where('line_status', 'pending')
            ->with('inventoryItem')
            ->get()
            ->map(fn ($line) => [
                'line_id'             => $line->id,
                'line_number'         => $line->line_number,
                'item_name'           => $line->inventoryItem?->name ?? ($line->description ?? 'Unmapped'),
                'sku'                 => $line->inventoryItem?->sku,
                'barcode'             => $line->inventoryItem?->barcode,
                'description'         => $line->description,
                'vendor_description'  => $line->vendor_description,
                'case_count'          => (int) $line->case_count,
                'quantity_per_case'   => (float) $line->quantity_per_case,
                'preflight_cost'      => (float) ($line->preflight_cost ?? 0),
                'unit_cost'           => (float) $line->unit_cost,
                'is_mapped'           => $line->isFullyMapped(),
            ])
            ->toArray();
    }

    private function refreshPalletProgress(): void
    {
        if (! $this->rcvPalletId) {
            $this->rcvProgress = null;
            return;
        }

        $pallet = Pallet::with(['lines.inventoryItem', 'lines.cases', 'vendor'])->find($this->rcvPalletId);
        if (! $pallet) {
            $this->rcvProgress = null;
            return;
        }

        $this->rcvProgress = [
            'reference'    => $pallet->reference,
            'vendor'       => $pallet->vendor?->name ?? '—',
            'total_lines'  => $pallet->lines->count(),
            'done_lines'   => 0,
            'lines'        => [],
        ];

        foreach ($pallet->lines as $line) {
            $totalCases    = (int) $line->case_count;
            $receivedCases = $line->cases->where('status', '!=', 'expected')->count();
            $done          = $totalCases > 0 && $receivedCases >= $totalCases;

            if ($done) {
                $this->rcvProgress['done_lines']++;
            }

            $this->rcvProgress['lines'][] = [
                'line_id'        => $line->id,
                'line_number'    => $line->line_number,
                'item_name'      => $line->inventoryItem?->name ?? ($line->description ?? 'Unmapped'),
                'sku'            => $line->inventoryItem?->sku,
                'barcode'        => $line->inventoryItem?->barcode,
                'is_mapped'      => $line->isFullyMapped(),
                'total_cases'    => $totalCases,
                'received_cases' => $receivedCases,
                'done'           => $done,
                'unit_cost'      => (float) $line->unit_cost,
                'line_status'    => $line->line_status,
            ];
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function generateCostWarnings(InventoryItem $item): ?array
    {
        $warnings = [];

        // Check if there is no receiving history yet to base a weighted average
        // on. The displayed cost still falls back to the list unit cost (see
        // costBasis()), so say that plainly instead of implying $0.00 is real.
        $avgCost = (float) ($item->average_cost ?? 0);
        $unitCost = (float) ($item->unit_cost ?? 0);
        if ($avgCost <= 0 && $item->totalQuantity() > 0) {
            $warnings[] = [
                'type' => 'no_cost',
                'title' => 'Missing Cost Data',
                'message' => $unitCost > 0
                    ? 'No receiving history yet — the displayed legacy cost is provisional ($' . number_format($unitCost, 2) . '), not a real average. Receive items to calculate one.'
                    : 'This item has stock but no cost history. Receive items to calculate average cost.',
                'severity' => 'warning',
            ];
        }

        // Check if total units received is low
        if ((float) $item->total_units_received < 10 && (float) $item->total_units_received > 0) {
            $warnings[] = [
                'type' => 'low_history',
                'title' => 'Limited Cost History',
                'message' => 'Only ' . number_format((float) $item->total_units_received, 0) . ' units received. Average cost may be unreliable.',
                'severity' => 'info',
            ];
        }

        // Check for high cost variance
        $costService = app(InventoryCostService::class);
        $costBreakdown = $costService->getCostBreakdown($item);
        if (!empty($costBreakdown)) {
            $costs = array_column($costBreakdown, 'average_cost');
            if (!empty($costs)) {
                $minCost = min($costs);
                $maxCost = max($costs);
                if ($minCost > 0) {
                    $variance = (($maxCost - $minCost) / $minCost) * 100;
                    if ($variance > 50) {
                        $warnings[] = [
                            'type' => 'high_variance',
                            'title' => 'High Price Variance',
                            'message' => 'Prices vary ' . round($variance, 1) . '% across vendors. Consider cost adjustment.',
                            'severity' => 'alert',
                        ];
                    }
                }
            }
        }

        return !empty($warnings) ? $warnings : null;
    }

    private function buildResultFromItem(InventoryItem $item): array
    {
        $item->load(['stock.location', 'movements' => fn ($q) => $q->with('toLocation')->latest()->limit(5)]);

        $totalQty = (float) $item->stock->sum('quantity');
        $inventoryValue = $totalQty * (float) ($item->costBasis() ?? 0);

        // A barcode lookup must not load every historic pallet receipt just
        // to identify an item. Full vendor pricing belongs in item details.
        $pricingAnomaly = null;
        $vendorCosts = [];
        $formattedCostTrend = [];

        $stockByLocation = $item->stock->map(fn ($s) => [
            'location'    => $s->location?->name ?? 'Unknown',
            'qty'         => (float) $s->quantity,
            'id'          => $s->id,
            'location_id' => $s->inventory_location_id,
        ])->values()->toArray();

        $recentMovements = $item->movements->map(fn (InventoryMovement $m) => [
            'type'     => $m->movement_type,
            // Signed. `quantity` is stored as an absolute value, so the list
            // used to print "+" against every row including the reductions —
            // it was testing `qty > 0` on a column that is never negative.
            'qty'      => $m->signedChange(),
            'label'    => $m->changeLabel(),
            'location' => $m->toLocation?->name ?? '—',
            'date'     => $m->created_at?->diffForHumans(),
            'reason'   => $m->reason,
        ])->toArray();

        return [
            'id'               => $item->id,
            'name'             => $item->name,
            'sku'              => $item->sku,
            'barcode'          => $item->barcode,
            'category'         => $item->category,
            // Numbers, not display strings. These used to arrive pre-formatted,
            // which every consumer then had to know about: two views ran
            // number_format() over them a second time and blew up the moment a
            // value crossed a thousand and picked up a comma, and the stock
            // badge compared "1,234" against a number as a string. A value that
            // sometimes formats itself is a value nobody can use safely, so the
            // formatting belongs in the view that prints it.
            // costBasis() falls back to the list unit cost when no receipt has
            // set a weighted average yet — the same fallback the item's Edit
            // and View pages already use. Reading the raw column here instead
            // was why this card could show "$0.00" for an item whose Edit page
            // showed a real List Unit Cost.
            'avg_cost'         => (float) ($item->costBasis() ?? 0),
            'item_cost'        => (float) ($item->costBasis() ?? 0),
            'sale_price'       => (float) ($item->sale_price ?? 0),
            'total_qty'        => (float) $totalQty,
            'inventory_value'  => (float) $inventoryValue,
            'is_low'           => $item->reorder_level !== null && $totalQty <= $item->reorder_level,
            'reorder'          => (float) $item->reorder_level,
            'pricing_anomaly'  => $pricingAnomaly,
            'vendor_costs'     => $vendorCosts,
            'cost_trend'       => $formattedCostTrend,
            'stock'            => $stockByLocation,
            'movements'        => $recentMovements,
        ];
    }
}
