<div class="vx-inventory-history-drawer space-y-3" style="min-width:0;overflow-wrap:anywhere">
    <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
        <h3 class="text-base font-semibold">{{ $item->name }}</h3>
        <p class="text-xs text-gray-500">{{ $item->sku }} · Latest 100 stock changes</p>
        <div class="mt-3 text-sm">
            <span class="text-gray-500">Current average unit cost</span>
            <strong class="ml-1">{{ $item->costBasis() !== null ? '$'.number_format((float) $item->costBasis(), 2) : 'Unavailable' }}</strong>
            <p class="text-xs text-gray-500">Current cost is not necessarily the original receipt price.</p>
        </div>
    </div>
    @forelse($movements as $movement)
        <article class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <strong class="text-sm">{{ \App\Models\InventoryMovement::movementTypeLabels()[$movement->movement_type] ?? $movement->movement_type }}</strong>
                <span class="font-semibold {{ $movement->isDecrease() ? 'text-danger-600' : 'text-success-600' }}">{{ $movement->changeLabel(2) }} units</span>
            </div>
            <p class="mt-1 text-xs text-gray-500">{{ $movement->created_at?->copy()->timezone(\App\Support\BusinessTime::zone())->format('M j, Y g:i A') }} · {{ $movement->createdByUser?->name ?? 'System' }}</p>
            @if($movement->reason)<p class="mt-1 text-sm">{{ $movement->reason }}</p>@endif
            @if($movement->signedChange() > 0 && ! $movement->from_location_id)
                @php
                    $receipt = $movement->unit_cost;
                    if ($receipt === null && $movement->lot && $movement->lot->source === \App\Models\InventoryLot::SOURCE_RECEIVED && (int) $movement->lot->product_id === (int) $item->id) {
                        $receipt = $movement->lot->unit_cost;
                    }
                    $reference = $movement->reference_unit_cost;
                @endphp
                <dl class="mt-2 space-y-1 text-sm">
                    <div class="flex flex-wrap justify-between gap-1">
                        <dt class="text-gray-500">{{ $receipt !== null ? 'Receipt unit cost' : ($reference !== null ? 'Cost on file at movement' : 'Current cost reference') }}</dt>
                        <dd class="font-semibold">
                            @if(($cost = $receipt ?? $reference ?? $item->costBasis()) !== null)
                                ${{ number_format((float) $cost, 2) }}
                            @else
                                Unavailable
                            @endif
                        </dd>
                    </div>
                    @if($receipt !== null)
                        <div class="flex flex-wrap justify-between gap-1"><dt class="text-gray-500">Total receipt cost</dt><dd class="font-semibold">${{ number_format((float) $receipt * $movement->signedChange(), 2) }}</dd></div>
                    @else
                        <p class="text-xs text-gray-500">Original receipt price was not recorded. Reference only.</p>
                    @endif
                </dl>
            @endif
            @if($movement->quantity_before !== null && $movement->quantity_after !== null)
                <p class="mt-2 text-sm">Stock: {{ number_format((float) $movement->quantity_before, 2) }} → {{ number_format((float) $movement->quantity_after, 2) }}</p>
            @endif
            <p class="mt-1 text-xs text-gray-500">
                @if($movement->fromLocation) From {{ $movement->fromLocation->name }} @endif
                @if($movement->toLocation) To {{ $movement->toLocation->name }} @endif
            </p>
        </article>
    @empty
        <p class="rounded-xl bg-gray-50 p-4 text-sm dark:bg-gray-800">No stock changes are recorded for this item yet.</p>
    @endforelse
</div>
