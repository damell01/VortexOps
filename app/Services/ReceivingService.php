<?php

namespace App\Services;

use App\Models\InventoryCase;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Pallet;
use App\Models\PalletLine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReceivingService
{
    /**
     * Map a pallet line to an existing inventory item (or create a new one).
     * Call this during the manifest review step before receiving cases.
     */
    public function mapLine(PalletLine $line, Product $item, InventoryLocation $location): void
    {
        $line->update([
            'inventory_item_id'    => $item->id,
            'inventory_location_id' => $location->id,
        ]);
    }

    /**
     * Create an InventoryItem on the fly and map it to a pallet line.
     */
    public function createAndMapItem(PalletLine $line, array $itemData, InventoryLocation $location): Product
    {
        $item = Product::create(array_merge($itemData, [
            'unit_cost'    => $line->unit_cost > 0 ? (float) $line->unit_cost : 0,
            'average_cost' => $line->unit_cost > 0 ? (float) $line->unit_cost : 0,
            'is_active'    => true,
        ]));

        $this->mapLine($line, $item, $location);

        return $item;
    }

    /**
     * Receive all expected cases for the pallet line whose item matches the
     * given barcode or SKU. Used by the scanner's Receive Pallet mode.
     * Transitions pending items to received status.
     *
     * @throws RuntimeException if no matching line is found, line is unmapped,
     *                          or all cases for that line are already received.
     */
    public function receiveLineByItemCode(Pallet $pallet, string $code): array
    {
        $pallet->load(['lines.inventoryItem', 'lines.cases']);

        // Product::findByScan() also checks product_identities, so a SKU with
        // several barcodes registered (e.g. different vendor packaging for a
        // restock) resolves to the same line here — this used to only compare
        // against the item's single barcode/sku column directly.
        $scannedItem = Product::findByScan(trim($code));

        $line = $scannedItem
            ? $pallet->lines->first(fn (PalletLine $line) => $line->inventory_item_id === $scannedItem->id)
            : null;

        if (! $line) {
            throw new RuntimeException("No line in this pallet matches \"{$code}\". Check the item's SKU or barcode.");
        }

        if (! $line->isFullyMapped()) {
            throw new RuntimeException("Line #{$line->line_number} ({$line->inventoryItem?->name}) is not yet mapped to an item and location — map it in the pallet detail before scanning.");
        }

        $expectedCount = $line->cases->where('status', 'expected')->count();
        if ($expectedCount === 0) {
            // Check whether cases have ever been generated (may need stub generation)
            $totalCases = (int) $line->case_count;
            if ($totalCases > 0 && $line->cases->count() === 0) {
                // No stubs generated yet — receiveAllCasesForLine will generate + receive them
            } else {
                throw new RuntimeException("All cases for {$line->inventoryItem?->name} (line #{$line->line_number}) are already received.");
            }
        }

        $received = $this->receiveAllCasesForLine($line);

        // Update pallet line status from pending to received
        $line->update(['line_status' => 'received']);

        return [
            'line_id'        => $line->id,
            'line_number'    => $line->line_number,
            'item_name'      => $line->inventoryItem->name,
            'cases_received' => $received,
        ];
    }

    /**
     * What finishing this pallet would mean, without doing any of it.
     *
     * Receiving is the point where money and quantities become permanent — it
     * moves stock and rewrites what every unit of that product is valued at —
     * so it is worth being able to look at first. This answers the questions
     * you would otherwise only find out afterwards: what actually turned up
     * against what was expected, what is still outstanding, what cannot be
     * received at all, and what each item will cost once the shipping and fees
     * are spread over it.
     *
     * @return array{
     *     lines: array<int, array<string, mixed>>,
     *     blockers: array<int, string>,
     *     totals: array<string, float|int>,
     *     can_finish: bool
     * }
     */
    public function reviewPallet(Pallet $pallet): array
    {
        $pallet->loadMissing(['lines.inventoryItem', 'lines.location', 'lines.cases']);

        $extras = $pallet->landedCostExtras();

        // The same basis receivePallet() allocates on, so the projection below
        // matches what actually happens rather than approximating it.
        $totalExpectedUnits = (float) $pallet->lines->sum(
            fn (PalletLine $l) => (float) $l->quantity_per_case * (int) $l->case_count
        );

        $lines    = [];
        $blockers = [];

        $confirmedUnits = 0.0;
        $expectedUnits  = 0.0;
        $goods          = 0.0;

        foreach ($pallet->lines as $line) {
            $expectedCases  = (int) $line->case_count;
            $confirmedCases = $line->cases->where('status', '!=', 'expected')->count();
            $perCase        = (float) $line->quantity_per_case;

            $lineExpectedUnits  = $perCase * $expectedCases;
            $lineConfirmedUnits = $perCase * $confirmedCases;

            $expectedUnits  += $lineExpectedUnits;
            $confirmedUnits += $lineConfirmedUnits;
            $goods          += $lineExpectedUnits * (float) $line->unit_cost;

            if (! $line->isFullyMapped()) {
                $blockers[] = "\"{$line->description}\" is not mapped to an item and location.";
            }

            $lines[] = [
                'id'              => $line->getKey(),
                'name'            => $line->inventoryItem?->name ?? $line->description,
                'sku'             => $line->inventoryItem?->sku,
                'location'        => $line->location?->name,
                'expected_cases'  => $expectedCases,
                'confirmed_cases' => $confirmedCases,
                'variance_cases'  => $confirmedCases - $expectedCases,
                'units'           => $lineConfirmedUnits,
                'unit_cost'       => (float) $line->unit_cost,
                'mapped'          => $line->isFullyMapped(),
                // What this line's units will actually be valued at: the
                // invoice price plus its share of shipping and fees.
                'landed_unit_cost' => (float) $line->unit_cost + ($totalExpectedUnits > 0
                    ? $extras / $totalExpectedUnits
                    : 0),
                'projected_average_cost' => $this->projectAverageCost(
                    $line->inventoryItem,
                    $lineConfirmedUnits,
                    (float) $line->unit_cost + ($totalExpectedUnits > 0 ? $extras / $totalExpectedUnits : 0),
                ),
            ];
        }

        if ($pallet->lines->isEmpty()) {
            $blockers[] = 'Nothing has been staged on this pallet yet.';
        }

        return [
            'lines'    => $lines,
            'blockers' => $blockers,
            'totals'   => [
                'expected_units'  => $expectedUnits,
                'confirmed_units' => $confirmedUnits,
                'short_units'     => max(0, $expectedUnits - $confirmedUnits),
                'goods'           => round($goods, 2),
                'extras'          => round($extras, 2),
                'landed'          => round($goods + $extras, 2),
            ],
            'can_finish' => $blockers === [],
        ];
    }

    /**
     * Close a pallet with only what was actually scanned in.
     *
     * The counterpart to receivePallet(), which takes in every expected case
     * whether or not it turned up. When a delivery is short, that would credit
     * stock that does not exist — so this closes the pallet and leaves the
     * outstanding cases expected, which is the honest record of a part
     * delivery.
     *
     * @return array{received_cases: int, outstanding_cases: int}
     */
    public function closePalletShort(Pallet $pallet): array
    {
        $pallet->loadMissing('lines.cases');

        $received    = 0;
        $outstanding = 0;

        foreach ($pallet->lines as $line) {
            $in  = $line->cases->where('status', '!=', 'expected')->count();
            $out = $line->cases->where('status', 'expected')->count();

            $received    += $in;
            $outstanding += $out;

            // A line that fully arrived is done; one that did not stays
            // pending, so what is missing is still visible afterwards.
            $line->update(['line_status' => $out === 0 && $in > 0 ? 'received' : 'pending']);
        }

        $pallet->update(['status' => 'received']);

        return ['received_cases' => $received, 'outstanding_cases' => $outstanding];
    }

    private function projectAverageCost(?Product $item, float $incomingQty, float $incomingUnitCost): ?float
    {
        if (! $item || $incomingQty <= 0 || $incomingUnitCost < 0) {
            return null;
        }

        return app(InventoryLotService::class)->projectReceiptCost($item, $incomingQty, $incomingUnitCost);
    }

    /**
     * Scan an item code and confirm one case of it off a staged pallet.
     *
     * The difference from receiveLineByItemCode() is the unit of work: that one
     * takes the whole line at once, which is right when you already know the
     * shipment is complete. This takes a single case, so scanning is a running
     * count against what was expected — three of five cases confirmed, two
     * still outstanding — which is what makes a part-delivered pallet
     * describable rather than all-or-nothing.
     *
     * @return array{line: PalletLine, item: string, received: int, expected: int, complete: bool}
     *
     * @throws RuntimeException if nothing on this pallet matches, the line is
     *                          unmapped, or every case is already in.
     */
    public function receiveOneCaseByItemCode(Pallet $pallet, string $code): array
    {
        $pallet->load(['lines.inventoryItem', 'lines.cases']);

        // findByScan() also searches product_identities, so a SKU registered
        // under several barcodes still resolves to its line.
        $scanned = Product::findByScan(trim($code));

        $line = $scanned
            ? $pallet->lines->first(fn (PalletLine $l) => $l->inventory_item_id === $scanned->id)
            : null;

        if (! $line) {
            throw new RuntimeException("Nothing on this pallet matches \"{$code}\".");
        }

        if (! $line->isFullyMapped()) {
            throw new RuntimeException("\"{$line->description}\" is not mapped to an item and location yet.");
        }

        if ($line->cases()->count() === 0) {
            $this->generateExpectedCases($line);
        }

        $case = $line->cases()->where('status', 'expected')->first();

        if (! $case) {
            throw new RuntimeException("All {$line->case_count} cases of \"{$line->inventoryItem?->name}\" are already received.");
        }

        $this->receiveCase($case);

        $received = $line->fresh()->receivedCases();
        $expected = (int) $line->case_count;

        if ($received >= $expected) {
            $line->update(['line_status' => 'received']);
        }

        return [
            'line'     => $line->fresh(),
            'item'     => $line->inventoryItem?->name ?? $line->description,
            'received' => $received,
            'expected' => $expected,
            'complete' => $received >= $expected,
        ];
    }

    /**
     * Point a staged line at real inventory by scanning it.
     *
     * Staging is done off the paperwork, so a line is usually just a name —
     * the product may not exist yet, and typing one up before the pallet has
     * even arrived is work done twice. When the box is in hand its barcode
     * settles it: an existing product claims the line, and an unrecognised
     * code becomes a new product carrying that code, named from what was
     * staged. Either way the line is mapped and ready to receive.
     *
     * The location has to be supplied because nothing on a staged line implies
     * one, and receiving without it would credit stock nowhere.
     *
     * @return array{line: PalletLine, item: Product, created: bool}
     */
    public function linkLineByScan(PalletLine $line, string $code, InventoryLocation $location): array
    {
        $code = trim($code);

        if ($code === '') {
            throw new RuntimeException('Scan or type a code first.');
        }

        if ($line->inventory_item_id) {
            throw new RuntimeException("\"{$line->description}\" is already linked to " . ($line->inventoryItem?->name ?? 'an item') . '.');
        }

        $existing = Product::findByScan($code);

        if ($existing) {
            // A code already on the pallet under another line would make every
            // later scan ambiguous, so it is refused rather than silently
            // pointing two lines at one product.
            $clash = $line->pallet->lines()
                ->where('id', '!=', $line->id)
                ->where('inventory_item_id', $existing->id)
                ->exists();

            if ($clash) {
                throw new RuntimeException("{$existing->name} is already on another line of this pallet.");
            }

            $this->mapLine($line, $existing, $location);

            return ['line' => $line->fresh(), 'item' => $existing, 'created' => false];
        }

        $product = Product::create([
            'name'         => $line->description,
            'barcode'      => $code,
            // What was recorded at staging, when somebody was looking at it.
            'is_container' => (bool) $line->is_container,
            'unit_cost'    => (float) ($line->unit_cost ?? 0),
            'is_active'    => true,
        ]);

        $this->mapLine($line, $product, $location);

        return ['line' => $line->fresh(), 'item' => $product, 'created' => true];
    }

    /**
     * Confirm one case of a line that is already mapped.
     *
     * The by-code version has to find the line first; here the line is already
     * known because it was clicked, so there is nothing to look up and nothing
     * to get wrong. Same effect otherwise: one case in, stock credited, the
     * line closed when the last one lands.
     *
     * @return array{line: PalletLine, received: int, expected: int, complete: bool}
     */
    /**
     * Receive a given number of cases off one line without scanning them.
     *
     * The middle answer to "did it all turn up". Receiving all of a line and
     * scanning each case were the only two things you could say, so a box that
     * arrived six-of-ten meant scanning six barcodes you were holding anyway,
     * or receiving ten you had not got.
     *
     * @return array{received: int, expected: int, complete: bool, added: int}
     */
    public function receiveSomeCases(PalletLine $line, int $cases): array
    {
        if ($cases < 1) {
            throw new RuntimeException('Enter how many cases arrived.');
        }

        $outstanding = (int) $line->case_count - $line->fresh()->receivedCases();

        if ($outstanding <= 0) {
            throw new RuntimeException("All {$line->case_count} cases of \"{$line->description}\" are already in.");
        }

        // Asking for more than the line expects is a manifest that was wrong,
        // not a reason to refuse the delivery — take what is outstanding and
        // let the short/over reconciliation on the pallet review say so.
        $take  = min($cases, $outstanding);
        $added = 0;

        for ($i = 0; $i < $take; $i++) {
            $result = $this->confirmOneCase($line);
            $added++;
        }

        return [
            'received' => $result['received'] ?? 0,
            'expected' => (int) $line->case_count,
            'complete' => ($result['complete'] ?? false),
            'added'    => $added,
        ];
    }

    /**
     * Record that the rest of a line never arrived.
     *
     * Lifted out of ReceivePallet so the scanner and the pallet page file the
     * same report rather than each growing their own idea of what "short"
     * means — the sort of split that left three different ways to say "some"
     * on three different screens.
     *
     * @return array{short: int, report: \App\Models\MissingItemReport|null}
     */
    public function markLineShort(PalletLine $line, ?string $note = null): array
    {
        $short = (int) $line->case_count - $line->fresh()->receivedCases();

        if ($short <= 0) {
            return ['short' => 0, 'report' => null];
        }

        $report = \App\Models\MissingItemReport::create([
            'pallet_id'         => $line->pallet_id,
            // A line that never arrived was never scanned, so it has no
            // product — which is the case this report exists for.
            'pallet_line_id'    => $line->id,
            'description'       => $line->description,
            'inventory_item_id' => $line->inventory_item_id,
            'expected_quantity' => $short,
            'unit_cost'         => $line->unit_cost,
            'total_value'       => $short * ($line->unit_cost ?? 0),
            'reported_by'       => auth()->id(),
            'notes'             => $note ?? "Marked as short during receiving: {$short} case(s) missing",
        ]);

        return ['short' => $short, 'report' => $report];
    }

    public function confirmOneCase(PalletLine $line): array
    {
        if (! $line->isFullyMapped()) {
            throw new RuntimeException("\"{$line->description}\" is not linked to an item and location yet.");
        }

        if ($line->cases()->count() === 0) {
            $this->generateExpectedCases($line);
        }

        $case = $line->cases()->where('status', 'expected')->first();

        if (! $case) {
            throw new RuntimeException("All {$line->case_count} cases of \"{$line->description}\" are already in.");
        }

        $this->receiveCase($case);

        $received = $line->fresh()->receivedCases();
        $expected = (int) $line->case_count;

        if ($received >= $expected) {
            $line->update(['line_status' => 'received']);
        }

        return [
            'line'     => $line->fresh(),
            'received' => $received,
            'expected' => $expected,
            'complete' => $received >= $expected,
        ];
    }

    /**
     * Receive a single case by barcode. Looks up the case, marks it received,
     * updates stock, and recalculates average cost.
     *
     * @throws RuntimeException if barcode not found or case already received.
     */
    public function receiveCaseByBarcode(string $barcode): InventoryCase
    {
        $case = InventoryCase::findByBarcode($barcode);

        if (! $case) {
            throw new RuntimeException("No case found with barcode: {$barcode}");
        }

        if ($case->status !== 'expected') {
            throw new RuntimeException("Case {$barcode} has already been received.");
        }

        return $this->receiveCase($case);
    }

    /**
     * Receive a specific case, crediting its contents to the line's mapped location.
     *
     * @throws RuntimeException if line is not mapped to an item and location.
     */
    public function receiveCase(InventoryCase $case): InventoryCase
    {
        $line = $case->palletLine()->with(['inventoryItem', 'location'])->firstOrFail();

        if (! $line->inventory_item_id || ! $line->inventory_location_id) {
            throw new RuntimeException("Pallet line #{$line->line_number} is not yet mapped to an item and location. Map it before receiving.");
        }

        $item     = $line->inventoryItem;
        $location = $line->location;
        $qty      = (float) $line->quantity_per_case;
        $unitCost = (float) $line->unit_cost;

        return DB::transaction(function () use ($case, $item, $location, $qty, $unitCost, $line) {
            // Recheck under a database lock: a repeated request must never credit stock twice.
            $case = InventoryCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($case->status !== 'expected') {
                throw new RuntimeException('This case has already been received. Stock was not changed.');
            }
            $case->update([
                'status'            => 'received',
                'quantity_received' => $qty,
                'received_at'       => now(),
                'received_by'       => Auth::id(),
            ]);

            $this->creditStock($item, $location, $qty, $unitCost, $case, $line);

            return $case->fresh();
        });
    }

    /**
     * Bulk-receive all unmapped/uncreated cases for a pallet line.
     * Creates the expected cases if they don't exist yet, then receives them all
     * in a single transaction (one stock update + one WAC recalculation instead
     * of one-per-case).
     *
     * @throws RuntimeException if line is not mapped.
     */
    /**
     * @param float $allocatedExtraCost This line's share of the pallet's
     *        shipping and payment fees, spread over the units it brings in.
     */
    public function receiveAllCasesForLine(PalletLine $line, float $allocatedExtraCost = 0): int
    {
        if (! $line->inventory_item_id || ! $line->inventory_location_id) {
            throw new RuntimeException("Line #{$line->line_number} must be mapped to an item and location before bulk-receiving.");
        }

        $expectedCases = $line->cases()->where('status', 'expected')->get();

        if ($expectedCases->isEmpty()) {
            $this->generateExpectedCases($line);
            $expectedCases = $line->cases()->where('status', 'expected')->get();
        }

        if ($expectedCases->isEmpty()) {
            return 0;
        }

        return $this->receiveCaseBatch($line, $expectedCases, $allocatedExtraCost);
    }

    /**
     * Receive only part of a pallet line.
     *
     * Keeps the existing per-case audit trail, but performs the selected quantity
     * as one stock/cost transaction instead of looping through receiveCase().
     *
     * @return array{received_now:int, received_total:int, expected:int, remaining:int, complete:bool}
     */
    public function receiveCasesForLine(PalletLine $line, int $caseCount): array
    {
        if ($caseCount < 1) {
            throw new RuntimeException('Enter at least 1 case to receive.');
        }

        if (! $line->isFullyMapped()) {
            throw new RuntimeException("Line #{$line->line_number} must be mapped to an item and location before receiving.");
        }

        $existingCases = $line->cases()->count();
        if ($existingCases === 0) {
            $this->generateExpectedCases($line);
        }

        $remaining = $line->cases()->where('status', 'expected')->count();
        if ($remaining < 1) {
            throw new RuntimeException("Line #{$line->line_number} is already fully received.");
        }

        if ($caseCount > $remaining) {
            throw new RuntimeException("Only {$remaining} case(s) remain on line #{$line->line_number}.");
        }

        $cases = $line->cases()
            ->where('status', 'expected')
            ->orderBy('id')
            ->limit($caseCount)
            ->get();

        $receivedNow = $this->receiveCaseBatch($line, $cases);
        $receivedTotal = $line->cases()->where('status', '!=', 'expected')->count();
        $expected = (int) $line->case_count;
        $complete = $receivedTotal >= $expected;

        $line->forceFill(['line_status' => $complete ? 'received' : 'pending'])->save();

        $pallet = $line->pallet()->first();
        if ($pallet && ! $complete && ! in_array($pallet->status, ['received', 'processed'], true)) {
            $pallet->markReceivingStarted();
        }

        return [
            'received_now' => $receivedNow,
            'received_total' => $receivedTotal,
            'expected' => $expected,
            'remaining' => max(0, $expected - $receivedTotal),
            'complete' => $complete,
        ];
    }

    /**
     * Receive a collection of cases belonging to the same line in one transaction.
     * Avoids N separate transactions, N PalletLine reloads, and N WAC updates.
     */
    private function receiveCaseBatch(PalletLine $line, \Illuminate\Support\Collection $cases, float $allocatedExtraCost = 0): int
    {
        $line->loadMissing(['inventoryItem', 'location']);

        $item     = $line->inventoryItem;
        $location = $line->location;
        $qty      = (float) $line->quantity_per_case;
        $unitCost = (float) $line->unit_cost;
        $count    = $cases->count();
        $now      = now();
        $userId   = Auth::id();
        $totalQty = $qty * $count;

        // Landed cost: the invoice price plus this unit's share of shipping
        // and payment fees. This is what the weighted average is built from.
        $extraCostPerUnit = $totalQty > 0 ? $allocatedExtraCost / $totalQty : 0;
        $totalUnitCost    = $unitCost + $extraCostPerUnit;

        return DB::transaction(function () use ($cases, $item, $location, $qty, $unitCost, $line, $now, $userId, $count, $totalQty, $allocatedExtraCost, $extraCostPerUnit, $totalUnitCost) {
            // Another receiver may have committed these cases since they were selected.
            $cases = InventoryCase::query()->whereIn('id', $cases->pluck('id'))
                ->where('status', 'expected')->orderBy('id')->lockForUpdate()->get();
            $count = $cases->count();
            if ($count === 0) return 0;
            $totalQty = $qty * $count;
            // Preserve the original per-unit allocation if another receiver
            // claimed part of the batch before we obtained the case locks.
            $allocatedExtraCost = $extraCostPerUnit * $totalQty;
            $totalUnitCost = $unitCost + $extraCostPerUnit;

            // Bulk-mark all cases received
            InventoryCase::whereIn('id', $cases->pluck('id'))
                ->update([
                    'status'            => 'received',
                    'quantity_received' => $qty,
                    'received_at'       => $now,
                    'received_by'       => $userId,
                ]);

            // Single stock increment for the whole batch
            $stock = InventoryStock::firstOrCreate(
                ['inventory_item_id' => $item->id, 'inventory_location_id' => $location->id],
                ['quantity' => 0]
            );
            $stock = InventoryStock::lockForUpdate()->findOrFail($stock->id);
            if (config('inventory-costing.fifo', false)) {
                app(InventoryLotService::class)->assertFifoReady($item, $location->id);
                if ($totalUnitCost <= 0) throw new \RuntimeException('Verify the pallet invoice cost before FIFO receiving.');
            }
            $before = (float) $stock->quantity;
            $stock->increment('quantity', $totalQty);

            // Bulk-insert movement records (movements are the audit trail)
            InventoryMovement::insert($cases->values()->map(fn ($case, $index) => [
                'inventory_item_id' => $item->id,
                'from_location_id'  => null,
                'to_location_id'    => $location->id,
                'quantity'          => $qty,
                'quantity_before'   => $before + $qty * $index,
                'quantity_after'    => $before + $qty * ($index + 1),
                'unit_cost'         => $totalUnitCost,
                'movement_type'     => 'opening',
                'reason'            => "Received via pallet #{$line->pallet_id}, line #{$line->line_number}" . ($allocatedExtraCost > 0 ? " (shipping + fees: $" . number_format($allocatedExtraCost, 2) . ")" : ""),
                'reference_type'    => 'inventory_case',
                'reference_id'      => $case->id,
                'created_by'        => $userId,
                'created_at'        => $now,
                'updated_at'        => $now,
            ])->toArray());

            // Single cost update for the entire batch, including allocated shipping cost
            $this->receiveCost($item, $totalQty, $totalUnitCost, $line, $location);

            return $count;
        });
    }

    /**
     * Receive an entire pallet at once (all mapped lines, all cases).
     * All lines are processed inside a single outer transaction so a mid-pallet
     * failure does not leave partial stock committed.
     * Updates all line statuses to 'received'.
     *
     * @throws RuntimeException if any line is unmapped.
     */
    public function receivePallet(Pallet $pallet): array
    {
        $pallet->load(['lines.cases', 'lines.inventoryItem', 'lines.location']);

        $unmapped = $pallet->lines->filter(fn ($l) => ! $l->isFullyMapped());
        if ($unmapped->isNotEmpty()) {
            $lineNums = $unmapped->pluck('line_number')->join(', ');
            throw new RuntimeException("Lines {$lineNums} are not fully mapped. Map all lines before bulk-receiving the pallet.");
        }

        return DB::transaction(function () use ($pallet) {
            $received = 0;

            // Shipping and payment fees are costs of getting the stock here
            // rather than costs of any one line, so they are spread across the
            // units received. By quantity, not by line: ten cheap units and one
            // expensive one shipped in the same box cost the same to ship.
            $totalLineQuantity = (float) $pallet->lines->sum(fn ($l) => (float) $l->quantity_per_case * (int) $l->case_count);
            $extraCost = $pallet->landedCostExtras();

            foreach ($pallet->lines as $line) {
                $lineQuantity = (float) $line->quantity_per_case * (int) $line->case_count;
                $allocatedExtra = $totalLineQuantity > 0 ? ($extraCost * $lineQuantity / $totalLineQuantity) : 0;

                $received += $this->receiveAllCasesForLine($line, $allocatedExtra);
                // Update line status to received
                $line->update(['line_status' => 'received']);
            }

            $pallet->update(['status' => 'received']);

            return ['cases_received' => $received, 'lines_processed' => $pallet->lines->count()];
        });
    }

    /**
     * Generate the expected InventoryCase stubs for a pallet line using a single
     * bulk insert instead of one INSERT per case.
     */
    public function generateExpectedCases(PalletLine $line): void
    {
        $existing = $line->cases()->count();
        $needed   = (int) $line->case_count - $existing;

        if ($needed <= 0) {
            return;
        }

        $now  = now()->toDateTimeString();
        $rows = [];
        for ($i = 0; $i < $needed; $i++) {
            $rows[] = [
                'pallet_line_id' => $line->id,
                'barcode'        => null,
                'status'         => 'expected',
                'created_at'     => $now,
                'updated_at'     => $now,
            ];
        }

        InventoryCase::insert($rows);
    }

    /**
     * Credit stock and recalculate weighted average cost.
     */
    private function creditStock(Product $item, InventoryLocation $location, float $qty, float $unitCost, InventoryCase $case, PalletLine $line): void
    {
        try {
            $stock = InventoryStock::firstOrCreate(
                ['inventory_item_id' => $item->id, 'inventory_location_id' => $location->id],
                ['quantity' => 0]
            );
        } catch (\Illuminate\Database\QueryException $e) {
            // Concurrent receive beat us to the INSERT; re-fetch the now-existing row
            $stock = InventoryStock::where('inventory_item_id', $item->id)
                ->where('inventory_location_id', $location->id)
                ->firstOrFail();
        }

        $stock = InventoryStock::lockForUpdate()->findOrFail($stock->id);
        if (config('inventory-costing.fifo', false)) {
            app(InventoryLotService::class)->assertFifoReady($item, $location->id);
            if ($unitCost <= 0) throw new \RuntimeException('Verify the pallet invoice cost before FIFO receiving.');
        }
        $before = (float) $stock->quantity;
        $stock->increment('quantity', $qty);

        InventoryMovement::create([
            'inventory_item_id' => $item->id,
            'from_location_id'  => null,
            'to_location_id'    => $location->id,
            'quantity'          => $qty,
            'quantity_before'   => $before,
            'quantity_after'    => $before + $qty,
            'unit_cost'         => $unitCost,
            'movement_type'     => 'opening',
            'reason'            => "Received via pallet #{$line->pallet_id}, line #{$line->line_number}",
            'reference_type'    => 'inventory_case',
            'reference_id'      => $case->id,
            'created_by'        => Auth::id(),
        ]);

        $this->receiveCost($item, $qty, $unitCost, $line, $location);
    }

    /**
     * Track this receipt: total volume always, a cost lot only when a real
     * cost was paid (free samples etc. still count toward volume, but a
     * costless lot would only corrupt the average).
     */
    private function receiveCost(Product $item, float $qty, float $unitCost, PalletLine $line, InventoryLocation $location): void
    {
        DB::table('products')->where('id', $item->id)->increment('total_units_received', $qty);
        $item->total_units_received = (float) $item->total_units_received + $qty;

        // PalletLine currently defaults omitted cost to zero; it cannot distinguish
        // a free pallet from a missing invoice cost. Keep those gaps visible.
        if ($unitCost <= 0) return;

        app(InventoryLotService::class)->openReceipt($item, $qty, $unitCost, [
            'pallet_line_id' => $line->id,
            'received_by'    => Auth::id(),
            'location_id'    => $location->id,
        ]);
    }
}

