<?php

namespace App\Livewire;

use App\Models\FulfillmentPackage;
use App\Models\FulfillmentPackageItem;
use App\Models\Shipment;
use App\Models\Show;
use App\Models\StreamerLogItem;
use App\Models\InventoryStock;
use App\Services\InventoryService;
use Livewire\Component;

class FulfillmentDashboard extends Component
{
    public Show $show;
    public string $filterStatus = 'all';
    public string $search = '';
    public string $scanCode = '';
    public array $notes = [];
    public ?int $activePackageId = null;
    public ?int $printPackageId = null;
    public ?string $newPackageBuyer = null;

    public function mount(Show $show): void
    {
        $this->show = $show;
        $this->authorizeShow();
        $this->activePackageId = FulfillmentPackage::query()
            ->where('show_id', $this->show->id)
            ->where('status', 'building')
            ->latest('id')
            ->value('id');
    }

    public function createPackage(): void
    {
        $this->authorizeShow();
        $this->makePackage(filled($this->newPackageBuyer) ? ltrim(trim($this->newPackageBuyer), '@') : null);
        $this->newPackageBuyer = null;
    }

    public function createPackageFromShipment(int $shipmentId): void
    {
        $this->authorizeShow();
        $shipment = $this->shipmentForShow($shipmentId);

        $existing = FulfillmentPackage::query()
            ->where('show_id', $this->show->id)
            ->where('shipment_id', $shipment->id)
            ->where('status', 'building')
            ->latest('box_number')
            ->first();

        if ($existing) {
            $this->activePackageId = $existing->id;
            $this->dispatch('notify', message: "Opened {$existing->package_code}");
            return;
        }

        $package = $this->makePackageFromShipment($shipment);
        $this->dispatch('notify', message: "{$package->package_code} created from Whatnot shipment");
    }

    public function addPackageFromShipment(int $shipmentId): void
    {
        $this->authorizeShow();
        $shipment = $this->shipmentForShow($shipmentId);
        $package = $this->makePackageFromShipment($shipment);
        $this->dispatch('notify', message: "Added {$package->package_code} for the same Whatnot shipment");
    }

    protected function makePackageFromShipment(Shipment $shipment): FulfillmentPackage
    {
        return $this->makePackage(
            filled($shipment->buyer_username) ? ltrim((string) $shipment->buyer_username, '@') : null,
            $shipment->id,
            $shipment->tracking_number,
            $shipment->carrier,
        );
    }

    protected function makePackage(?string $buyer = null, ?int $shipmentId = null, ?string $tracking = null, ?string $carrier = null): FulfillmentPackage
    {
        $group = FulfillmentPackage::query()->where('show_id', $this->show->id);

        if ($shipmentId) {
            $group->where('shipment_id', $shipmentId);
        } elseif (filled($buyer)) {
            $group->whereNull('shipment_id')->where('buyer_username', $buyer);
        } else {
            $group->whereNull('shipment_id')->whereNull('buyer_username');
        }

        $next = max(1, (int) $group->max('box_number') + 1);

        $package = FulfillmentPackage::create([
            'show_id' => $this->show->id,
            'shipment_id' => $shipmentId,
            'buyer_username' => $buyer,
            'box_number' => $next,
            'box_total' => $next,
            'tracking_number' => filled($tracking) ? $tracking : 'INTERNAL-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 10)),
            'carrier' => $carrier,
            'created_by' => auth()->id(),
            'packed_by' => auth()->id(),
            'status' => 'building',
        ]);

        $siblings = FulfillmentPackage::query()->where('show_id', $this->show->id);
        if ($shipmentId) {
            $siblings->where('shipment_id', $shipmentId);
        } elseif (filled($buyer)) {
            $siblings->whereNull('shipment_id')->where('buyer_username', $buyer);
        } else {
            $siblings->whereNull('shipment_id')->whereNull('buyer_username');
        }
        $siblings->update(['box_total' => $next]);

        $this->markFulfillmentDirty();
        $this->activePackageId = $package->id;
        $this->dispatch('notify', message: "Box {$package->box_number} created");

        return $package;
    }

    public function selectPackage(int $packageId): void
    {
        $this->authorizeShow();
        $package = FulfillmentPackage::where('show_id', $this->show->id)->findOrFail($packageId);
        abort_if($package->isSealed(), 422, 'This box is already sealed.');
        $this->activePackageId = $package->id;
    }

    public function clearActivePackage(): void
    {
        $this->authorizeShow();
        $this->activePackageId = null;
    }

    public function packOne(StreamerLogItem $line): void
    {
        $this->authorizeLine($line);
        if ($line->remainingToPack() <= 0) return;
        $this->packQuantity($line, 1);
        $this->dispatch('notify', message: $line->fresh()->packingProgressLabel());
    }

    public function packRemaining(StreamerLogItem $line): void
    {
        $this->authorizeLine($line);
        $remaining = $line->remainingToPack();
        if ($remaining <= 0) return;
        $this->packQuantity($line, $remaining);
        $this->dispatch('notify', message: 'Item line fully packed');
    }

    protected function packQuantity(StreamerLogItem $line, int $quantity): void
    {
        // The streamer log is the packing source of truth. A VortexOps package
        // is optional metadata: when one is active we link the packed quantity
        // to it, but a fulfillment member never has to know a buyer grouping or
        // build a box before they can account for the physical item.
        if ($package = $this->activePackage()) {
            $packageItem = FulfillmentPackageItem::firstOrNew([
                'fulfillment_package_id' => $package->id,
                'streamer_log_item_id' => $line->id,
            ]);
            $packageItem->product_id = $line->inventory_item_id;
            $packageItem->quantity = (int) ($packageItem->quantity ?: 0) + $quantity;
            $packageItem->packed_by = auth()->id();
            $packageItem->packed_at = now();
            $packageItem->save();
        }

        $newPacked = min((int) $line->quantity, (int) $line->packed_quantity + $quantity);
        $line->update([
            'packed_quantity' => $newPacked,
            'fulfillment_status' => $newPacked >= (int) $line->quantity
                ? StreamerLogItem::FULFILLMENT_FULFILLED
                : StreamerLogItem::FULFILLMENT_PENDING,
            'fulfillment_note' => filled($this->notes[$line->id] ?? null) ? trim($this->notes[$line->id]) : $line->fulfillment_note,
            'fulfilled_by' => auth()->id(),
            'fulfilled_at' => $newPacked >= (int) $line->quantity ? now() : null,
        ]);
        $this->markFulfillmentDirty();
    }

    public function scanItem(): void
    {
        $this->authorizeShow();
        $code = trim($this->scanCode);
        if ($code === '') return;

        $report = $this->show->streamerLogEntry()->with('items.inventoryItem')->first();
        $line = $report?->items->first(function (StreamerLogItem $line) use ($code): bool {
            if ($line->remainingToPack() <= 0) return false;
            $item = $line->inventoryItem;
            return in_array($code, array_filter([$item?->barcode, $item?->upc, $item?->sku]), true);
        });

        if (! $line) {
            $this->dispatch('notify', message: "No remaining logged item matches {$code}");
            return;
        }

        $this->packOne($line);
        $this->scanCode = '';
    }

    public function markNotFulfilled(StreamerLogItem $line): void
    {
        $this->authorizeLine($line);
        $note = trim((string) ($this->notes[$line->id] ?? ''));
        $line->update([
            'fulfillment_status' => StreamerLogItem::FULFILLMENT_NOT_FULFILLED,
            'fulfillment_note' => $note !== '' ? $note : 'Packing issue',
            'fulfilled_by' => auth()->id(),
            'fulfilled_at' => now(),
        ]);
        $this->markFulfillmentDirty();
        $this->dispatch('notify', message: 'Item flagged for review');
    }

    public function reverseInventoryItem(StreamerLogItem $line): void
    {
        $this->authorizeLine($line);
        $user = auth()->user();
        abort_unless($user && ($user->isAdmin() || $user->isOwner() || $user->isFulfillmentAdmin()), 403);

        $line->loadMissing(['inventoryItem', 'location']);
        $quantity = max(0, (int) $line->deducted_quantity);
        abort_if($quantity === 0, 422, 'This line has no posted inventory to reverse.');
        abort_unless($line->inventoryItem && $line->inventory_location_id, 422, 'This line is missing its inventory item or stock location.');

        $stock = InventoryStock::firstOrCreate(
            [
                'inventory_item_id' => $line->inventory_item_id,
                'inventory_location_id' => $line->inventory_location_id,
            ],
            ['quantity' => 0]
        );

        app(InventoryService::class)->adjustStock(
            $line->inventoryItem,
            $line->location,
            (float) $stock->quantity + $quantity,
            "Admin item reversal - show: {$this->show->title}",
            'show_reversal',
            'show',
            $this->show->id,
        );

        $line->update([
            'deducted_quantity' => 0,
            'fulfillment_status' => StreamerLogItem::FULFILLMENT_NOT_FULFILLED,
            'fulfillment_note' => trim((string) ($this->notes[$line->id] ?? 'Inventory deduction reversed for review.')),
            'fulfilled_by' => auth()->id(),
            'fulfilled_at' => now(),
        ]);

        $this->markFulfillmentDirty();
        $this->dispatch('notify', message: "Returned {$quantity} unit(s) to inventory and flagged the line for review");
    }

    public function resetFulfillment(StreamerLogItem $line): void
    {
        $this->authorizeLine($line);
        $line->packageItems()->delete();
        $line->update([
            'packed_quantity' => 0,
            'fulfillment_status' => null,
            'fulfillment_note' => null,
            'fulfilled_by' => null,
            'fulfilled_at' => null,
        ]);
        $this->markFulfillmentDirty();
        unset($this->notes[$line->id]);
        $this->dispatch('notify', message: 'Packing status reset');
    }

    public function sealPackage(int $packageId): void
    {
        $this->authorizeShow();
        $package = FulfillmentPackage::where('show_id', $this->show->id)->with('items')->findOrFail($packageId);
        abort_if($package->items->isEmpty(), 422, 'Add at least one item before sealing this box.');
        $package->update(['status' => 'sealed', 'sealed_at' => now(), 'packed_by' => auth()->id()]);
        if ($this->activePackageId === $package->id) $this->activePackageId = null;
        $this->dispatch('notify', message: "{$package->package_code} sealed and ready");
    }

    public function completeFulfillment(): void
    {
        $this->authorizeShow();
        $report = $this->show->streamerLogEntry()->with('items')->first();
        abort_unless($report, 422, 'This show does not have a streamer report yet.');

        $pendingUnits = $report->items->sum(fn (StreamerLogItem $line) => $line->remainingToPack());
        $issues = $report->items->filter(fn (StreamerLogItem $line) => $line->fulfillmentStatus() === StreamerLogItem::FULFILLMENT_NOT_FULFILLED)->count();
        $packages = FulfillmentPackage::where('show_id', $this->show->id)->get();
        $openBoxes = $packages->filter(fn (FulfillmentPackage $package) => ! $package->isSealed())->count();

        abort_if($pendingUnits > 0, 422, "{$pendingUnits} unit(s) still need to be packed.");
        abort_if($issues > 0, 422, "Resolve {$issues} fulfillment issue(s) before completing the show.");
        // Boxes are optional. If the team used VortexOps box tracking, however,
        // leaving a tracked box open still means the physical work is unfinished.
        abort_if($openBoxes > 0, 422, "Seal {$openBoxes} open tracked box(es) before completing fulfillment.");

        $report->newQuery()->whereKey($report->id)->whereNull('fulfillment_reviewed_at')->update([
            'fulfillment_reviewed_at' => now(),
            'fulfillment_reviewed_by' => auth()->id(),
        ]);

        $this->dispatch('notify', message: 'Fulfillment complete — show is ready for payroll review');
    }

    public function printLabel(int $packageId, bool $reprint = false): void
    {
        $this->authorizeShow();
        $package = FulfillmentPackage::where('show_id', $this->show->id)->findOrFail($packageId);
        $claimed = \Illuminate\Support\Facades\DB::transaction(function () use ($package, $reprint) {
            $locked = FulfillmentPackage::query()->lockForUpdate()->findOrFail($package->id);
            if ($locked->label_printed_at && (! $reprint || \Illuminate\Support\Carbon::parse($locked->label_printed_at)->gt(now()->subSeconds(5)))) return false;
            $locked->update(['label_printed_at' => now()]);
            return true;
        });
        if (! $claimed) {
            $this->dispatch('notify', message: 'Label already requested. Use Reprint Label if another copy is needed.');
            return;
        }
        $this->printPackageId = $package->id;
        $this->dispatch('print-fulfillment-label');
    }

    protected function shipmentForShow(int $shipmentId): Shipment
    {
        return Shipment::query()->where('show_id', $this->show->id)->findOrFail($shipmentId);
    }

    protected function markFulfillmentDirty(): void
    {
        $report = $this->show->streamerLogEntry()->first();
        if ($report?->fulfillment_reviewed_at) {
            $report->update([
                'fulfillment_reviewed_at' => null,
                'fulfillment_reviewed_by' => null,
            ]);
        }
    }

    protected function activePackage(): ?FulfillmentPackage
    {
        if (! $this->activePackageId) return null;
        return FulfillmentPackage::where('show_id', $this->show->id)->where('status', 'building')->find($this->activePackageId);
    }

    protected function authorizeShow(): void
    {
        $user = auth()->user();
        $allowed = $user && ($user->isAdmin() || $user->isOwner() || $user->isFulfillmentAdmin()
            || ($user->isFulfillment() && $this->show->fulfillmentUsers()->where('users.id', $user->id)->exists()));
        abort_unless($allowed, 403);
    }

    protected function authorizeLine(StreamerLogItem $line): void
    {
        $this->authorizeShow();
        abort_unless($line->logEntry()->where('show_id', $this->show->id)->exists(), 403);
    }

    public function render()
    {
        $this->authorizeShow();
        $report = $this->show->streamerLogEntry()
            ->with(['items.inventoryItem', 'items.location', 'items.fulfilledBy', 'items.packageItems.package'])
            ->first();
        $allLines = $report?->items ?? collect();
        $lines = $allLines;

        if ($this->filterStatus !== 'all') {
            $lines = $lines->filter(fn (StreamerLogItem $line) => match ($this->filterStatus) {
                'pending' => $line->remainingToPack() > 0 && $line->fulfillmentStatus() !== StreamerLogItem::FULFILLMENT_NOT_FULFILLED,
                'fulfilled' => $line->remainingToPack() === 0,
                'not_fulfilled' => $line->fulfillmentStatus() === StreamerLogItem::FULFILLMENT_NOT_FULFILLED,
                default => true,
            });
        }

        if (filled($this->search)) {
            $needle = mb_strtolower(trim($this->search));
            $lines = $lines->filter(function (StreamerLogItem $line) use ($needle) {
                $item = $line->inventoryItem;
                $haystack = implode(' ', array_filter([$line->item_name, $item?->name, $item?->sku, $item?->barcode, $item?->upc, $line->dispositionLabel(), $line->location?->name]));
                return str_contains(mb_strtolower($haystack), $needle);
            });
        }

        foreach ($allLines as $line) {
            if (! array_key_exists($line->id, $this->notes) && filled($line->fulfillment_note)) $this->notes[$line->id] = $line->fulfillment_note;
        }

        $pendingCount = $allLines->sum(fn (StreamerLogItem $line) => $line->remainingToPack());
        $fulfilledCount = $allLines->filter(fn (StreamerLogItem $line) => $line->remainingToPack() === 0)->count();
        $notFulfilledCount = $allLines->filter(fn (StreamerLogItem $line) => $line->fulfillmentStatus() === StreamerLogItem::FULFILLMENT_NOT_FULFILLED)->count();
        $shipments = $this->show->shipments()->orderByDesc('created_at_whatnot')->orderByDesc('id')->limit(100)->get();
        $packages = FulfillmentPackage::query()->where('show_id', $this->show->id)
            ->with(['items.streamerLogItem.inventoryItem', 'packedBy'])->orderBy('shipment_id')->orderBy('box_number')->get();
        $deliveredShipments = $shipments->filter(fn ($shipment) => strtolower((string) $shipment->status) === 'delivered')->count();
        $packagedShipmentIds = $packages->pluck('shipment_id')->filter()->unique()->values()->all();
        $openPackageCount = $packages->filter(fn (FulfillmentPackage $package) => ! $package->isSealed())->count();
        $canCompleteFulfillment = (bool) $report
            && $pendingCount === 0
            && $notFulfilledCount === 0
            && $openPackageCount === 0;

        return view('livewire.fulfillment-dashboard', [
            'show' => $this->show, 'report' => $report, 'lines' => $lines, 'allLines' => $allLines,
            'pendingCount' => $pendingCount, 'fulfilledCount' => $fulfilledCount, 'notFulfilledCount' => $notFulfilledCount,
            'packages' => $packages, 'activePackage' => $packages->firstWhere('id', $this->activePackageId),
            'shipments' => $shipments, 'packagedShipmentIds' => $packagedShipmentIds,
            'openPackageCount' => $openPackageCount, 'canCompleteFulfillment' => $canCompleteFulfillment,
            'shipmentStats' => ['total' => $shipments->count(), 'delivered' => $deliveredShipments, 'open' => max(0, $shipments->count() - $deliveredShipments), 'shipping_cost' => (float) $shipments->sum('shipping_cost')],
            'assignedUsers' => $this->show->fulfillmentUsers()->get(['users.id', 'users.name']),
        ]);
    }
}
