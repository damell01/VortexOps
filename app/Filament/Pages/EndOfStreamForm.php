<?php

namespace App\Filament\Pages;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryStock;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\StreamerLogItem;
use App\Models\User;
use App\Support\AdminModules;
use App\Support\NavVisibility;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;

class EndOfStreamForm extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $moduleSlug = 'streams';
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-camera';
    protected static ?string $title = 'End of Stream';

    public ?Show $show = null;
    public int $step = 1;
    public array $submissionChecklist = [];
    public ?string $lastSavedAt = null;

    public string $hoursStreamed = '';
    public string $shipments = '';
    public string $pweCount = '';
    public string $labelCount = '';
    public string $packagesOver500 = '';
    public string $logNotes = '';
    public bool $isSlowPack = false;
    public string $fulfillmentNotes = '';
    public string $search = '';
    public bool $showInventoryPicker = false;
    public bool $showManualItemForm = false;
    public string $manualName = '';
    public int $manualQuantity = 1;
    public string $manualDisposition = 'sold';
    public array $stagedQuantities = [];
    public array $stagedGiveaways = [];
    public string $pickerCategory = '';
    public bool $pickerStagedOnly = false;
    public int $pickerLimit = 60;

    public function getTitle(): string | Htmlable
    {
        return $this->show ? "Show Report: {$this->show->title}" : 'End of Stream';
    }

    public function getSubheading(): ?string
    {
        return 'Enter your hours, add any items you used (optional), then submit.';
    }

    public function getView(): string
    {
        return 'filament.pages.end-of-stream-items';
    }

    public function mount(?string $showId = null): void
    {
        $showId = $showId ?: request()->query('showId');
        if ($showId) {
            $this->show = Show::with(['streamers', 'channel'])->findOrFail($showId);
            $this->resumeDraft();
        }
    }

    public function selectShow(string $showId): void
    {
        $this->show = $showId !== '' ? Show::with(['streamers', 'channel'])->findOrFail($showId) : null;
        $this->submissionChecklist = array_fill_keys(array_keys(\App\Support\EndOfStreamChecklist::ITEMS), false);
        $this->search = '';
        $this->stagedQuantities = []; $this->stagedGiveaways = [];
        $this->showInventoryPicker = false;
        $this->showManualItemForm = false;
        $this->step = 1;
        $this->lastSavedAt = null;
        if ($this->show) $this->resumeDraft();
    }

    private function resumeDraft(): void
    {
        $entry = $this->logEntry();
        if (! $entry) return;
        $this->loadDetails();
        $this->lastSavedAt = $entry->draft_saved_at?->toIso8601String() ?? $entry->updated_at?->toIso8601String();
        $this->step = (! $entry->isSubmitted() || $entry->status === 'changes_requested')
            ? max(1, min(3, (int) ($entry->draft_step ?: 1))) : 3;
    }

    public string $showPickerTab = 'past';
    public string $showPickerSearch = '';
    public int $showPickerLimit = 30;

    public function updatedShowPickerTab(): void { $this->showPickerLimit = 30; }
    public function updatedShowPickerSearch(): void { $this->showPickerLimit = 30; }
    public function loadMoreShows(): void { $this->showPickerLimit = min(300, $this->showPickerLimit + 30); }

    public function getShowsProperty()
    {
        $user = auth()->user();
        $now = \App\Support\BusinessTime::local();
        $date = $now->toDateString();
        $time = $now->format('H:i:s');
        $query = Show::query()->inChannelContext()->whereNotIn('status', ['closed', 'cancelled']);
        if ($user?->isStreamer() && ! $user?->isAdmin() && ! $user?->isOwner()) {
            \App\Support\ShowReportingGoLive::scope($query);
            $streamerId = Streamer::where('user_id', $user->id)->value('id');
            if (! $streamerId) return collect();
            $query->whereHas('streamers', fn ($q) => $q->where('streamers.id', $streamerId));
        }
        if ($this->showPickerTab === 'upcoming') {
            $query->where(fn($q)=>$q->whereDate('show_date','>',$date)->orWhere(fn($q)=>$q->whereDate('show_date',$date)->whereNotNull('start_time')->whereTime('start_time','>',$time)))
                ->orderBy('show_date')->orderBy('start_time');
        } else {
            if ($this->showPickerTab !== 'all') {
                $query->where(fn($q)=>$q->whereDate('show_date','<',$date)->orWhere(fn($q)=>$q->whereDate('show_date',$date)->where(fn($q)=>$q->whereNull('start_time')->orWhereTime('start_time','<=',$time))));
            }
            $query->orderByDesc('show_date')->orderByDesc('start_time');
        }
        return $query->when(trim($this->showPickerSearch)!=='',fn($q)=>$q->where('title','like','%'.trim($this->showPickerSearch).'%'))
            ->with(['channel','streamerLogEntry'])->limit(max(30,min(300,$this->showPickerLimit)))->get();
    }

    public function toggleBrowse(): void
    {
        $this->showInventoryPicker = ! $this->showInventoryPicker;
        if ($this->showInventoryPicker) $this->showManualItemForm = false;
    }

    public function closeBrowse(): void
    {
        $this->showInventoryPicker = false;
    }

    public function openBrowse(): void
    {
        $this->showInventoryPicker = true;
        $this->showManualItemForm = false;
    }

    public function scanIntoPicker(string $code): void
    {
        $code = trim($code);
        if ($code === '') return;
        $item = InventoryItem::findByScan($code);
        if (! $item) {
            Notification::make()->title('Nothing matches ' . $code)->body('No item carries that barcode, UPC or SKU.')->warning()->send();
            return;
        }
        if (! $this->inventoryScopeQuery()->whereKey($item->getKey())->exists()) {
            Notification::make()->title($item->name . ' is not available')->body('It has no stock in Main Warehouse or an inventory location available to this show.')->warning()->send();
            return;
        }
        $this->showInventoryPicker = true;
        $this->search = $item->name;
        $this->stageItem($item->getKey(), 1);
        Notification::make()->title('Added ' . $item->name)->body('Now ' . $this->stagedQuantities[$item->getKey()] . ' staged.')->success()->send();
    }

    public function stageItem(int $inventoryItemId, int $delta = 1): void
    {
        $this->setStagedQuantity($inventoryItemId, ($this->stagedQuantities[$inventoryItemId] ?? 0) + $delta);
    }

    public function setStagedQuantity(int $inventoryItemId, int|string|null $quantity): void
    {
        $quantity = max(0, (int) ($quantity ?? 0));
        if ($quantity === 0) { unset($this->stagedQuantities[$inventoryItemId]); return; }
        if (!$this->show) return;
        $this->authorizeShow();
        if (!$this->inventoryScopeQuery()->whereKey($inventoryItemId)->exists()) return;
        $this->stagedQuantities[$inventoryItemId] = $quantity;
    }

    public function setStagedGiveaway(int $inventoryItemId, int|string|null $quantity): void
    {
        if (!$this->show) return;
        $this->authorizeShow();
        $quantity = max(0, (int) ($quantity ?? 0));
        if ($quantity === 0) { unset($this->stagedGiveaways[$inventoryItemId]); return; }
        if (!$this->inventoryScopeQuery()->whereKey($inventoryItemId)->exists()) return;
        $this->stagedGiveaways[$inventoryItemId] = $quantity;
    }

    private function stagedTotals(): array
    {
        $totals = $this->stagedQuantities;
        foreach ($this->stagedGiveaways as $id => $quantity) $totals[$id] = ($totals[$id] ?? 0) + $quantity;
        return array_filter($totals, fn ($qty) => $qty > 0);
    }

    public function clearStaged(): void { $this->stagedQuantities = []; $this->stagedGiveaways = []; }

    public function getStagedSummaryProperty(): array
    {
        $staged = $this->stagedTotals();
        if (empty($staged)) return ['items' => 0, 'units' => 0, 'cost' => 0.0];
        // The basket shows a target total (sale price × quantity), as its label
        // says; cost is resolved from inventory once lines are on the report.
        $costs = $this->inventoryScopeQuery()->whereKey(array_keys($staged))->pluck('sale_price', 'id');
        $staged = array_intersect_key($staged, $costs->all());
        $cost = 0.0;
        foreach ($staged as $itemId => $quantity) $cost += (float) ($costs[$itemId] ?? 0) * (int) ($this->stagedQuantities[$itemId] ?? 0);
        return ['items' => count($staged), 'units' => array_sum($staged), 'cost' => round($cost, 2)];
    }

    public function addStagedItems(string $disposition = 'sold'): void
    {
        $staged = $this->stagedTotals();
        if (empty($staged)) return;
        $allowed = $this->inventoryScopeQuery()->whereKey(array_keys($staged))->pluck('id')->flip()->all();
        $staged = array_intersect_key($staged, $allowed);
        if (empty($staged)) { $this->stagedQuantities = []; $this->stagedGiveaways = []; return; }
        \Illuminate\Support\Facades\DB::transaction(function () use ($staged, $disposition) {
            foreach ($staged as $inventoryItemId => $quantity) {
                $sold = (int) ($this->stagedQuantities[$inventoryItemId] ?? 0);
                $giveaway = (int) ($this->stagedGiveaways[$inventoryItemId] ?? 0);
                if ($sold > 0) $this->addLineItem((int) $inventoryItemId, $sold, $disposition);
                if ($giveaway > 0) $this->addLineItem((int) $inventoryItemId, $giveaway, 'giveaway');
            }
        });
        $this->stagedQuantities = []; $this->stagedGiveaways = [];
        $this->showInventoryPicker = false;
        $this->search = '';
        $count = count($staged);
        Notification::make()->title($count === 1 ? '1 item added to the report' : "{$count} items added to the report")->success()->send();
    }

    public function toggleManualItem(): void
    {
        $this->showManualItemForm = ! $this->showManualItemForm;
        if ($this->showManualItemForm) $this->showInventoryPicker = false;
    }

    /**
     * Whether this report's streamer is paid per envelope and per package
     * (PWE + Labels, or Hourly + shipments + profit share): then the report
     * asks how many of the shipments were each.
     */
    public function getSplitsShipmentsProperty(): bool
    {
        $id = $this->reportStreamerId();

        return $id !== null && in_array(\App\Models\Streamer::find($id)?->payout_type, \App\Models\Streamer::SHIPMENT_SPLIT_TYPES, true);
    }

    private array $reportStreamerMemo = [];

    private function reportStreamerId(): ?int
    {
        $key = $this->show?->id ?? 0;
        if (array_key_exists($key, $this->reportStreamerMemo)) return $this->reportStreamerMemo[$key];

        return $this->reportStreamerMemo[$key] = $this->resolveReportStreamerId();
    }

    private function resolveReportStreamerId(bool $skipExistingLookup = false): ?int
    {
        $entry = $this->show && ! $skipExistingLookup ? StreamerLogEntry::where('show_id', $this->show->id)->first() : null;
        if ($entry?->streamer_id) return (int) $entry->streamer_id;
        $authStreamer = Streamer::where('user_id', auth()->id())->value('id');
        if ($authStreamer) return (int) $authStreamer;
        return $this->show?->streamers()->value('streamers.id');
    }

    private $reportLocationIdsMemo = null;

    private function reportLocationIds()
    {
        return $this->reportLocationIdsMemo ??= $this->resolveReportLocationIds();
    }

    private function resolveReportLocationIds()
    {
        $locations = collect(\App\Support\InventoryVisibility::reportLocationIdsForStreamer($this->reportStreamerId()));
        $user = auth()->user();
        if ($user?->isStreamer() && !$user->isAdmin() && !$user->isOwner()) {
            $visible = \App\Support\InventoryVisibility::locationIdsFor($user);
            return $visible === null ? $locations : $locations->intersect($visible)->values();
        }
        return $locations;
    }

    private function inventoryScopeQuery()
    {
        $locationIds = $this->reportLocationIds();
        $query = InventoryItem::query()->where('is_active', true);
        if ($locationIds->isNotEmpty()) {
            return $query->whereHas('stock', fn ($q) => $q->whereIn('inventory_location_id', $locationIds)->where('quantity', '>', 0))
                ->withSum(['stock as stock_sum_quantity' => fn ($q) => $q->whereIn('inventory_location_id', $locationIds)], 'quantity');
        }
        return $query->whereRaw('1 = 0');
    }

    private function inventoryQuery()
    {
        $query = $this->inventoryScopeQuery();
        if ($this->search !== '') {
            $needle = trim($this->search);
            $query->where(function ($q) use ($needle) {
                $q->where('name', 'like', "%{$needle}%")->orWhere('sku', 'like', "%{$needle}%")
                    ->orWhere('brand', 'like', "%{$needle}%")->orWhere('barcode', 'like', "%{$needle}%")
                    ->orWhere('upc', 'like', "%{$needle}%");
            });
        }
        if ($this->pickerCategory !== '') $query->where('category', $this->pickerCategory);
        if ($this->pickerStagedOnly) {
            $staged = array_keys($this->stagedTotals());
            $query->whereKey($staged ?: [0]);
        }
        return $query->orderBy('name');
    }

    public function getInventoryTotalProperty(): int { return $this->inventoryQuery()->toBase()->getCountForPagination(); }
    public function getInventoryProperty() { return $this->inventoryQuery()->limit($this->pickerLimit)->get(); }

    public function getPickerCategoriesProperty(): array
    {
        $locationIds = $this->reportLocationIds();
        $query = InventoryItem::query()->where('is_active', true)->whereNotNull('category');
        if ($locationIds->isNotEmpty()) $query->whereHas('stock', fn ($q) => $q->whereIn('inventory_location_id', $locationIds)->where('quantity', '>', 0));
        return $query->distinct()->orderBy('category')->pluck('category')->all();
    }

    public function showMoreInventory(): void { $this->pickerLimit += 60; }
    public function updatedSearch(): void { $this->pickerLimit = 60; }
    public function updatedPickerCategory(): void { $this->pickerLimit = 60; }
    public function updatedPickerStagedOnly(): void { $this->pickerLimit = 60; }

    public function reportBlockedReason(): ?string
    {
        if (! $this->show || $this->reportStreamerId()) return null;
        return auth()->user()?->isAdmin()
            ? 'This show has no streamer assigned. Assign a streamer to the show first.'
            : 'This show has no streamer assigned, and your account is not linked to a streamer profile.';
    }

    /** The report row for this show, looked up once per request (the page asks for it many times while rendering). */
    private array $logEntryMemo = [];

    public function logEntry(): ?StreamerLogEntry
    {
        if (! $this->show) return null;
        $this->authorizeShow();
        if (array_key_exists($this->show->id, $this->logEntryMemo)) return $this->logEntryMemo[$this->show->id];
        // Read the existing report and its pay-lock flag once. Existing
        // reports also provide the exact streamer, avoiding a second lookup.
        $query = StreamerLogEntry::query()->withExists('lockedShowPayouts as report_pay_locked');
        $entry = (clone $query)->where('show_id', $this->show->id)->first();
        if (! $entry) {
            $streamerId = $this->resolveReportStreamerId(skipExistingLookup: true);
            if (! $streamerId) return null;
            $entry = $query->firstOrCreate(['show_id' => $this->show->id], ['streamer_id' => $streamerId, 'status' => 'pending']);
            // A row created just now lacks the database's column defaults; read it back once so they're there.
            if ($entry->wasRecentlyCreated) $entry->refresh();
        }
        $resolvedStreamerId = $entry->streamer_id
            ? (int) $entry->streamer_id
            : $this->resolveReportStreamerId(skipExistingLookup: true);
        $this->reportStreamerMemo[$this->show->id] = $resolvedStreamerId;
        if (! $resolvedStreamerId) return null;

        return $this->logEntryMemo[$this->show->id] = $entry;
    }

    private ?string $authorizedShowKey = null;

    private function authorizeShow(): void
    {
        $user = auth()->user();
        abort_unless($user, 403);
        $key = $user->id.':'.$this->show?->id;
        if ($this->authorizedShowKey === $key) return;
        abort_unless(static::canAccess(), 403);
        if (! $user->isAdmin() && ! $user->isOwner()) {
            $streamerId = $user->streamer?->id;
            abort_unless($streamerId && $this->show?->streamers()->where('streamers.id', $streamerId)->exists(), 403);
        }
        $this->authorizedShowKey = $key;
    }

    private function isReportStaff(): bool
    {
        $user = auth()->user();
        return (bool) ($user && ! $user->isStreamerAssistant()
            && ($user->isOwner() || $user->hasAnyRole(['admin', 'super_admin', User::SHOW_SUPERVISOR_ROLE])));
    }

    // Request-local render cache only; mutation checks always re-read pay state.
    private array $payLockMemo = [];

    private function itemEditBlockedReason(StreamerLogEntry $entry, bool $fresh = false): ?string
    {
        if (! static::canAccess() || NavVisibility::isReadOnlyForUser(static::class, auth()->user())
            || ($this->isReportStaff() && (NavVisibility::isHiddenForUser(\App\Filament\Resources\StreamerLogResource::class, auth()->user())
                || NavVisibility::isReadOnlyForUser(\App\Filament\Resources\StreamerLogResource::class, auth()->user())))) {
            return 'Your role has read-only access to this report.';
        }
        if ($fresh) {
            $this->payLockMemo[$entry->id] = $entry->hasLockedShowPay();
        } elseif (! array_key_exists($entry->id, $this->payLockMemo)) {
            // A just-created or refreshed model may not have the selected
            // relation flag. Fall back to the same lock query in that case.
            $this->payLockMemo[$entry->id] = array_key_exists('report_pay_locked', $entry->getAttributes())
                ? (bool) $entry->getAttribute('report_pay_locked')
                : $entry->hasLockedShowPay();
        }
        if ($this->payLockMemo[$entry->id]) {
            return 'Items cannot be changed because pay for this show is already finalized or submitted.';
        }
        if (! $entry->canStreamerEdit() || ($entry->isSubmitted() && $entry->status !== 'changes_requested')) {
            return 'This report is filed or locked. Reopen it for editing before changing items.';
        }
        return null;
    }

    public function reportEditBlockedReason(): ?string
    {
        $entry = $this->logEntry();
        return $entry ? $this->itemEditBlockedReason($entry) : null;
    }

    private function canReopenEntry(StreamerLogEntry $entry): bool
    {
        $user = auth()->user();
        return $this->isReportStaff() && static::canAccess()
            && ! NavVisibility::isHiddenForUser(\App\Filament\Resources\StreamerLogResource::class, $user)
            && ! NavVisibility::isReadOnlyForUser(static::class, $user)
            && ! NavVisibility::isReadOnlyForUser(\App\Filament\Resources\StreamerLogResource::class, $user)
            && ! $entry->hasLockedShowPay()
            && ($entry->isSubmitted() || $entry->status === 'admin_approved' || $entry->approval_status === 'approved')
            && (! $entry->canStreamerEdit() || $entry->status !== 'changes_requested');
    }

    public function canReopenItemReport(): bool
    {
        $entry = $this->logEntry();
        return $entry !== null && $this->canReopenEntry($entry);
    }

    /** Explicit staff action; merely opening a filed report leaves it unchanged. */
    public function reopenItemReport(): void
    {
        $entry = $this->logEntry();
        abort_unless($entry && $this->canReopenEntry($entry), 403);
        \Illuminate\Support\Facades\DB::transaction(function () use ($entry) {
            $fresh = StreamerLogEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canReopenEntry($fresh), 403);
            // Existing revision workflow keeps the original stock posted until
            // a real item edit, then the existing repair/resubmit path handles it.
            $fresh->reopenForEditing();
        });
        $this->logEntryMemo[$this->show->id] = $entry->fresh();
        $this->step = 1;
        Notification::make()->title('Report reopened for editing')->success()->send();
    }

    private function editableEntry(): ?StreamerLogEntry
    {
        $entry = $this->logEntry();
        if ($entry) { $entry->refresh(); abort_if($reason = $this->itemEditBlockedReason($entry, fresh: true), 403, $reason ?? 'This report is locked.'); }
        if ($entry && $entry->items()->where('deducted_quantity', '>', 0)->exists()) {
            // Revisions may remove or reduce a previously posted line. Return
            // the original posting before changing it; resubmission posts the
            // revised quantities once, rather than leaving deleted stock behind.
            $entry->restoreInventoryOnRejection();
            abort_if($entry->items()->where('deducted_quantity', '>', 0)->exists(), 409, 'Posted stock could not be restored. Ask an admin to review this report.');
        }
        return $entry;
    }

    private function touchDraft(?int $step = null): void
    {
        $entry = $this->editableEntry(); if (! $entry) return;
        $savedAt = now();
        StreamerLogEntry::whereKey($entry->id)->update(array_filter(['draft_step' => $step ?? $this->step, 'draft_saved_at' => $savedAt], fn ($value) => $value !== null));
        $this->lastSavedAt = $savedAt->toIso8601String();
    }

    public function getLineItemsProperty()
    {
        $entry = $this->logEntry();
        return $entry ? $entry->items()->with('inventoryItem')->orderBy('id')->get() : collect();
    }

    public function getSummaryProperty(): array
    {
        $lines = $this->lineItems;
        return [
            'items' => $lines->count(), 'units' => (int) $lines->sum('quantity'),
            'sold' => (int) $lines->where('disposition', 'sold')->sum('quantity'),
            'giveaway' => (int) $lines->where('disposition', 'giveaway')->sum('quantity'),
            'promo' => (int) $lines->where('disposition', 'promo')->sum('quantity'),
            'other' => (int) $lines->where('disposition', 'other')->sum('quantity'),
            'productCost' => (float) $lines->sum(fn ($line) => $line->total_cost),
            'giveawayCost' => (float) $lines->where('disposition', 'giveaway')->sum(fn ($line) => $line->total_cost),
            'unmatched' => $lines->whereNull('inventory_item_id')->count(),
        ];
    }

    public function getWhatnotReferenceProperty(): array
    {
        if (! $this->show) return [];
        return ['orders' => $this->show->units_sold, 'sales' => $this->show->gross_revenue, 'earnings' => \App\Support\ProfitShareFormula::earningsForShow($this->show),
            'buyers' => $this->show->buyers_count, 'giveaways' => $this->show->giveaways_count,
            'shipments' => $this->showShipmentCount(), 'analytics_synced_at' => $this->show->last_analytics_synced_at];
    }

    public function addLineItem(int $inventoryItemId, int $quantity = 1, string $disposition = 'sold'): void
    {
        $entry = $this->editableEntry(); $item = $this->inventoryScopeQuery()->find($inventoryItemId); if (! $entry || ! $item) return;
        $disposition = array_key_exists($disposition, StreamerLogItem::DISPOSITIONS) ? $disposition : 'sold';
        $line = $entry->items()->where('inventory_item_id', $item->id)->where('disposition', $disposition)->first();
        if ($line) $line->increment('quantity', max(1, $quantity));
        else $entry->items()->create(['inventory_item_id' => $item->id, 'item_name' => $item->name, 'quantity' => max(1, $quantity), 'disposition' => $disposition, 'logged_unit_cost' => $item->costBasis()]);
        $this->syncProductCost(); $this->touchDraft();
        $this->dispatch('vx-poke', kind: 'item');
    }

    public function addManualLineItem(string $name, int $quantity = 1, ?float $unitCost = null, string $disposition = 'sold'): void
    {
        $entry = $this->editableEntry(); $name = trim($name); if (! $entry || $name === '') return;
        if ($unitCost !== null && (! is_finite($unitCost) || $unitCost < 0)) {
            Notification::make()->title('Enter a valid nonnegative item cost')->warning()->send(); return;
        }
        $disposition = array_key_exists($disposition, StreamerLogItem::DISPOSITIONS) ? $disposition : 'sold';
        $entry->items()->create(['inventory_item_id' => null, 'item_name' => $name, 'quantity' => max(1, $quantity), 'disposition' => $disposition, 'unit_cost' => $unitCost, 'logged_unit_cost' => $unitCost]);
        $this->syncProductCost(); $this->touchDraft();
        $this->dispatch('vx-poke', kind: 'item');
    }

    public function addManualItemFromForm(): void
    {
        $name = trim($this->manualName);
        if ($name === '') { Notification::make()->title('Enter an item name')->warning()->send(); return; }
        $this->addManualLineItem($name, max(1, $this->manualQuantity), null, $this->manualDisposition);
        $this->manualName = ''; $this->manualQuantity = 1; $this->manualDisposition = 'sold'; $this->showManualItemForm = false;
    }

    // Both take the box's raw value: a cleared box arrives as "" and a typed
    // one as a string, and typed int/float parameters threw on either.
    public function setLineQuantity(int $lineId, int|string|null $quantity): void
    {
        $quantity = is_numeric($quantity) ? (int) $quantity : null;
        if ($quantity === null) return; // left blank: keep what the line already has
        $this->editableEntry()?->items()->find($lineId)?->update(['quantity' => max(1, $quantity)]); $this->syncProductCost(); $this->touchDraft();
    }
    public function setLineCost(int $lineId, float|int|string|null $unitCost): void
    {
        $line = $this->editableEntry()?->items()->find($lineId); if (! $line) return;
        // Only an explicitly empty field resets the override. Invalid values leave the saved cost intact.
        if ($unitCost === null || (is_string($unitCost) && trim($unitCost) === '')) {
            $unitCost = null;
        } elseif (! is_numeric($unitCost) || ! is_finite((float) $unitCost) || (float) $unitCost < 0) {
            Notification::make()->title('Enter a valid nonnegative item cost')->body('The previous cost has been kept.')->warning()->send(); return;
        } else {
            $unitCost = round((float) $unitCost, 2);
        }
        $line->update(['unit_cost' => $unitCost]); $this->syncProductCost(); $this->touchDraft();
    }
    public function clearLineCost(int $lineId): void { $this->setLineCost($lineId, null); }

    public function setLineDisposition(int $lineId, string $disposition): void
    {
        if (! array_key_exists($disposition, StreamerLogItem::DISPOSITIONS)) return;
        $entry = $this->editableEntry(); $line = $entry?->items()->find($lineId); if (! $entry || ! $line) return;
        $existing = $entry->items()->whereKeyNot($line->id)->where('inventory_item_id', $line->inventory_item_id)->where('item_name', $line->item_name)->where('disposition', $disposition)->first();
        if ($existing) { $existing->increment('quantity', $line->quantity); $line->delete(); } else $line->update(['disposition' => $disposition]);
        $this->touchDraft();
    }

    public function removeLineItem(int $lineId): void { $this->editableEntry()?->items()->find($lineId)?->delete(); $this->syncProductCost(); $this->touchDraft(); }

    private function syncProductCost(): void
    {
        $entry = $this->editableEntry(); if (! $entry) return;
        $cost = $entry->items()->with('inventoryItem')->get()->sum(fn (StreamerLogItem $line) => $line->total_cost);
        StreamerLogEntry::whereKey($entry->id)->update(['product_cost' => round((float) $cost, 2)]);
    }

    /**
     * Time clocked against this show by the person filing the report. It is
     * only ever offered, never filled in: Hours Worked is what they say, and
     * a gap between the two goes to an admin rather than being papered over.
     * The show's length on Whatnot is not hours worked and is never used.
     *
     * @return array{minutes:int,entries:\Illuminate\Support\Collection,open:bool}
     */
    private array $clockRecordMemo = [];

    public function getClockRecordProperty(): array
    {
        return $this->clockRecordMemo[$this->show?->id ?? 0] ??= $this->resolveClockRecord();
    }

    private function resolveClockRecord(): array
    {
        $entry = $this->logEntry();
        $userId = $entry?->streamer()->value('user_id') ?? auth()->id();
        $entries = $this->show && $userId
            ? \App\Models\TimeEntry::where('show_id', $this->show->id)->where('user_id', $userId)->orderBy('clocked_in_at')->get()
            : collect();

        return [
            'minutes' => (int) $entries->whereNotNull('clocked_out_at')->where('status', '!=', 'rejected')->sum(fn ($e) => $e->status === 'approved' ? (int) $e->approved_minutes : (int) $e->duration_minutes),
            'entries' => $entries,
            'open' => $entries->contains(fn ($e) => $e->clocked_out_at === null),
        ];
    }

    public function useClockedHours(): void
    {
        $minutes = $this->clockRecord['minutes'];
        if ($minutes <= 0) return;
        $this->hoursStreamed = (string) round($minutes / 60, 2);
        $this->saveDetails();
    }

    private array $shipmentCountMemo = [];

    private function showShipmentCount(): int
    {
        if (! $this->show) return 0;

        return $this->shipmentCountMemo[$this->show->id] ??= (int) $this->show->shipments()->count();
    }

    private function suggestedShipments(): ?int { $count = $this->showShipmentCount(); return $count > 0 ? $count : null; }

    public function loadDetails(): void
    {
        $entry = $this->logEntry(); if (! $entry) return;
        $this->hoursStreamed = $entry->hours_streamed !== null ? (string) (float) $entry->hours_streamed : '';
        $this->shipments = (string) ($entry->number_of_shipments ?? $this->suggestedShipments() ?? '');
        $fill = array_filter([
            'number_of_shipments' => $entry->number_of_shipments === null && $this->shipments !== '' ? (int) $this->shipments : null,
        ], fn ($value) => $value !== null);
        if ($fill !== [] && $this->itemEditBlockedReason($entry, fresh: true) === null) StreamerLogEntry::whereKey($entry->id)->update($fill);
        $split = $this->show && in_array($entry->streamer?->payout_type, \App\Models\Streamer::SHIPMENT_SPLIT_TYPES, true)
            ? app(\App\Services\PayoutService::class)->confirmedShipmentSplit($this->show, $entry)
            : null;
        $this->pweCount = (string) ($split['pwe'] ?? $entry->pwe_count ?? '');
        $this->labelCount = (string) ($split['labels'] ?? $entry->label_count ?? '');
        if ($split !== null) {
            $this->shipments = (string) ($split['pwe'] + $split['labels']);
        }
        $this->packagesOver500 = (string) ($entry->number_of_packages_over_500 ?? ''); $this->logNotes = (string) ($entry->notes ?? '');
        $this->isSlowPack = (bool) ($this->show?->is_slow_pack ?? false); $this->fulfillmentNotes = (string) ($this->show?->fulfillment_notes ?? '');
    }

    public function saveDetails(): void
    {
        $entry = $this->editableEntry(); if (! $entry) return; $savedAt = now();
        $hours = $this->hoursStreamed !== '' && is_numeric($this->hoursStreamed) ? round(min(24, max(0, (float) $this->hoursStreamed)), 2) : null;
        $entry->update([
            'hours_streamed' => $hours,
            'number_of_shipments' => $this->shipments !== '' ? (int) $this->shipments : null,
            'pwe_count' => $this->pweCount !== '' ? (int) $this->pweCount : null,
            'label_count' => $this->labelCount !== '' ? (int) $this->labelCount : null,
            'number_of_packages_over_500' => $this->packagesOver500 !== '' ? (int) $this->packagesOver500 : null,
            'notes' => $this->logNotes !== '' ? $this->logNotes : null,
        ]);
        $this->show?->forceFill(['is_slow_pack' => $this->isSlowPack, 'fulfillment_notes' => $this->fulfillmentNotes !== '' ? $this->fulfillmentNotes : null])->save();
        StreamerLogEntry::whereKey($entry->id)->update(['draft_step' => $this->step, 'draft_saved_at' => $savedAt]);
        $this->lastSavedAt = $savedAt->toIso8601String();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['hoursStreamed', 'shipments', 'pweCount', 'labelCount', 'packagesOver500', 'logNotes'], true)) $this->saveDetails();
    }

    public function goToStep(int $step): void { $step = max(1, min(3, $step)); $forward = $step > $this->step; $this->saveDetails(); $this->step = $step; $this->touchDraft($step); if ($forward) $this->dispatch('vx-poke', kind: 'step', step: $step); }

    public function getDeductionPreviewProperty(): array
    {
        $entry = $this->logEntry(); if (! $entry) return [];
        $problems = []; $locationIds = $this->reportLocationIds();
        $lines = $entry->items()->with('inventoryItem')->get();
        $stock = InventoryStock::query()
            ->whereIn('inventory_item_id', $lines->pluck('inventory_item_id')->filter()->unique())
            ->whereIn('inventory_location_id', $locationIds)
            ->selectRaw('inventory_item_id, SUM(quantity) as on_hand')
            ->groupBy('inventory_item_id')
            ->pluck('on_hand', 'inventory_item_id');
        $required = $lines->groupBy('inventory_item_id')->map(fn ($group) => $group->sum('quantity'));
        $checked = [];
        foreach ($lines as $line) {
            if (! $line->inventoryItem) { $problems[] = "\"{$line->item_name}\" is not linked to an inventory product."; continue; }
            $onHand = (float) ($stock[$line->inventory_item_id] ?? 0);
            if (isset($checked[$line->inventory_item_id])) continue;
            $checked[$line->inventory_item_id] = true;
            $needed = (int) $required[$line->inventory_item_id];
            if ($onHand < $needed) $problems[] = "\"{$line->item_name}\" needs {$needed} but only {$onHand} is available in Main Warehouse / show inventory.";
        }
        return $problems;
    }

    public function openSubmissionChecklist(): void
    {
        $this->submissionChecklist = array_fill_keys(array_keys(\App\Support\EndOfStreamChecklist::ITEMS), false);
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'end-of-stream-checklist');
    }

    public function submit(): void
    {
        if (\App\Support\EndOfStreamChecklist::requiredFor(auth()->user())) {
            \App\Support\EndOfStreamChecklist::assertComplete($this->submissionChecklist);
        }
        if (! $this->show) { Notification::make()->title('No show selected')->body('Please select a show first.')->danger()->send(); return; }
        $entry = $this->logEntry(); if (! $entry) { Notification::make()->title('Could not open the report for this show')->danger()->send(); return; }
        if ($entry->isSubmitted() && $entry->status !== 'changes_requested') {
            Notification::make()->title('Report already submitted')->body('This show report has already been submitted and cannot be submitted again.')->warning()->send();
            $this->redirect(\App\Filament\Pages\DashboardImproved::getUrl(panel: 'admin'), navigate: true);
            return;
        }
        $lines = $entry->items()->with('inventoryItem')->get();
        // Items are optional: a report can go in with just the time and shipments.
        try {
            $problems = \Illuminate\Support\Facades\DB::transaction(function () use ($entry) {
                StreamerLogEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
                $this->saveDetails(); // Rechecks ownership and editability after acquiring the lock.
                $lines = $entry->items()->with('inventoryItem')->get();
                // Inventory-derived costs remain null until weighted-average posting; explicit manual costs remain unchanged.
                $entry->update(['product_cost' => round((float) $lines->sum(fn ($line) => $line->total_cost), 2)]);
                return $entry->submitReport();
            }, 3);
            $entry->refresh();
            $postingPolicy = (string) Setting::get('show_inventory_posting_policy', 'on_submit');
            StreamerLogEntry::whereKey($entry->id)->update(['draft_step' => 3, 'draft_saved_at' => now()]);
            if (empty($problems)) {
                Notification::make()->title('Show report submitted')->body($postingPolicy === 'on_submit'
                    ? $this->summary['units'] . ' units reported and deducted from inventory.' : $this->summary['units'] . ' units reported.')->success()->send();
            } else {
                Notification::make()->title('Show report submitted with inventory issues')->body(implode("\n", $problems))->warning()->duration(12000)->send();
            }
            if ($entry->status === 'admin_approved') {
                // Approved straight away: the streamer caught a Pokémon, and admins hear a wild report appeared.
                $caught = \App\Models\PokemonCatch::where('streamer_log_entry_id', $entry->id)->first();
                if ($caught) session()->flash('vx_caught', ['species' => $caught->species, 'shiny' => $caught->shiny, 'rarity' => \App\Support\Pokedex::rarity($caught->species)]);
                $who = $entry->streamer()->value('name') ?? 'A streamer';
                \App\Services\Notifier::send('report_filed', new \App\Notifications\VortexAlert(
                    event: 'report_filed',
                    title: 'A wild report appeared!',
                    body: "{$who} filed {$this->show->title}" . ($caught ? ' and caught ' . ($caught->shiny ? 'a shiny ' : 'a ') . \App\Support\Pokedex::name($caught->species) . '!' : '.'),
                    tone: 'success',
                    links: ['Open report' => \App\Filament\Resources\StreamerLogResource::getUrl('edit', ['record' => $entry])],
                    extra: ['species' => $caught?->species, 'shiny' => (bool) $caught?->shiny],
                ));
            } else {
                $unmatched = $entry->items()->whereNull('inventory_item_id')->count();
                $problemCount = max($unmatched, count($problems));
                \App\Services\Notifier::send('report_submitted', new \App\Notifications\VortexAlert(
                    event: 'report_submitted',
                    title: $problemCount > 0 ? 'Show report needs review' : 'Show report submitted',
                    body: $problemCount > 0 ? "{$this->show->title}: {$problemCount} reconciliation issue(s) need attention." : "{$this->show->title} is ready for admin approval.",
                    tone: 'warning',
                    links: ['Open report' => \App\Filament\Resources\StreamerLogResource::getUrl('edit', ['record' => $entry])],
                ));
            }
            $this->lastSavedAt = now()->toIso8601String(); $this->step = 3; $this->stagedQuantities = []; $this->stagedGiveaways = [];
            session()->flash('vx_celebrate', 'report');
            if ($milestone = \App\Support\Celebrations::forReport($entry, $this->show)) {
                \App\Support\Celebrations::flash($milestone['kind'], array_diff_key($milestone, ['kind' => 1]));
                // A record show: a wild Pokémon turns up as well (shown now unless the report's own catch is).
                if ($milestone['kind'] === 'record_show' && ($wild = rescue(fn () => \App\Support\PokemonGames::encounter($entry), null, true))) {
                    if (! session()->has('vx_caught')) \App\Support\PokemonGames::flashFor($wild, 'A wild Pokémon appeared for your record show!');
                }
            }
            $this->redirect(\App\Filament\Pages\DashboardImproved::getUrl(panel: 'admin'), navigate: true);
        } catch (\Throwable $e) {
            report($e); Notification::make()->title('Could not submit the report')->body($e->getMessage())->danger()->send();
        }
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! AdminModules::isEnabled('streams') || NavVisibility::isHiddenForUser(static::class, $user)) return false;
        if (\App\Support\RoleAccess::grants(static::class)) return true;
        return (($user?->isStreamer() ?? false) || ($user?->isAdmin() ?? false) || ($user?->isOwner() ?? false));
    }

    public static function getSlug(?Panel $panel = null): string { return 'end-of-stream'; }
    public static function shouldRegisterNavigation(): bool
    {
        if (\App\Support\RoleAccess::grants(static::class)) return true;
        if (NavVisibility::isHiddenForUser(static::class, auth()->user())) return false;
        return auth()->user()?->isStreamer() ?? false;
    }
    public static function getNavigationLabel(): string { return 'End of Stream'; }
    public static function getNavigationGroup(): string | null { return 'Streams'; }
    public static function getNavigationSort(): ?int { return 38; }
}
