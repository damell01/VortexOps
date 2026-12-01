<div class="vx-stock-history space-y-3">
    <div>
        <h3 class="text-lg font-semibold">{{ $item->name }}</h3>
        <p class="text-sm text-gray-500">{{ $item->sku }} · Latest 100 recorded stock changes</p>
    </div>
    @forelse($movements as $movement)
        <article class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <strong>{{ \App\Models\InventoryMovement::movementTypeLabels()[$movement->movement_type] ?? $movement->movement_type }}</strong>
                <span class="font-semibold">{{ $movement->changeLabel(2) }} units</span>
            </div>
            <p class="mt-1 text-sm">{{ $movement->reason ?: 'No reason recorded' }}</p>
            @if($movement->signedChange() > 0 && ! $movement->from_location_id)
                <dl class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                    <div class="flex gap-1">
                        <dt>{{ $movement->unit_cost === null && $movement->reference_unit_cost !== null ? 'Unit cost on file' : 'Receipt unit cost' }}</dt>
                        <dd class="font-medium">
                            @if(($cost = $movement->unit_cost ?? $movement->reference_unit_cost) !== null)
                                ${{ number_format((float) $cost, 2) }}
                            @else
                                Not recorded at time of movement
                            @endif
                        </dd>
                    </div>
                    @if($movement->unit_cost !== null)
                        <div class="flex gap-1"><dt>Total receipt cost</dt><dd class="font-medium">${{ number_format((float) $movement->unit_cost * $movement->signedChange(), 2) }}</dd></div>
                    @endif
                    @if($movement->quantity_before !== null && $movement->quantity_after !== null)
                        <div class="flex gap-1">
                            <dt>Location quantity</dt>
                            <dd class="font-medium">{{ number_format((float) $movement->quantity_before, 2) }} → {{ number_format((float) $movement->quantity_after, 2) }}</dd>
                        </div>
                    @endif
                </dl>
            @endif
            <p class="mt-1 text-xs text-gray-500">
                @if($movement->fromLocation) From {{ $movement->fromLocation->name }} @endif
                @if($movement->toLocation) To {{ $movement->toLocation->name }} @endif
                · {{ $movement->created_at?->copy()->timezone(\App\Support\BusinessTime::zone())->format('M j, Y g:i A') }}
                · {{ $movement->createdByUser?->name ?? 'System' }}
            </p>
        </article>
    @empty
        <p class="rounded-xl bg-gray-50 p-4 text-sm dark:bg-gray-800">No stock changes are recorded for this item yet.</p>
    @endforelse
</div>
