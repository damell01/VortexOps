<x-filament-panels::page>
    <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-600 dark:text-gray-300">Open an inventory item and choose Promotions &amp; Donations to record a removal.</p>
            <label class="text-sm font-semibold">Year
                <select wire:model.live="year" class="rounded-lg border border-gray-300 bg-white px-3 py-2 dark:bg-gray-900">
                    @foreach($years as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
                </select>
            </label>
        </div>
        <div class="grid gap-3 sm:grid-cols-3" role="group" aria-label="Filter removals by category">
            @foreach(['' => 'All removals', 'inventory_promotion' => 'Promotions', 'inventory_donation' => 'Donations'] as $key => $label)
                @php $group = $key === '' ? $totals : $totals->only([$key]); @endphp
                <button type="button" wire:click="$set('category', '{{ $key }}')" aria-pressed="{{ $category === $key ? 'true' : 'false' }}"
                    @class(['rounded-xl border p-4 text-left', 'border-primary-500 bg-primary-50 dark:bg-primary-950' => $category === $key,
                        'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900' => $category !== $key])>
                    <span class="text-sm font-medium">{{ $label }} · {{ $group->sum('entries') }}</span>
                    <strong class="block text-xl tabular-nums">${{ number_format($group->sum('amount'), 2) }}</strong>
                </button>
            @endforeach
        </div>
        <p class="text-sm">Totals use inventory cost at removal across visible locations in the selected channel.
            @if($missing = $totals->sum('unpriced'))<strong>{{ $missing }} missing cost. Excluded from dollar totals.</strong>@endif
        </p>
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
            <table class="w-full text-left text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800"><tr>
                    @foreach(['Date','Item','Location','Allocation details','Quantity','Cost','Recorded by'] as $header)
                        <th scope="col" class="px-3 py-2">{{ $header }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <td class="whitespace-nowrap px-3 py-3">{{ \App\Support\BusinessTime::local($row->created_at)->format('M j, Y') }}</td>
                            <td class="px-3 font-semibold">{{ $row->itemIncludingDeleted?->name ?? 'Removed item' }}<small class="block">{{ $row->itemIncludingDeleted?->sku }}</small></td>
                            <td class="px-3">{{ $row->fromLocation?->name ?? '—' }}</td>
                            <td class="px-3" style="min-width:12rem;overflow-wrap:anywhere">{{ $row->reason }}</td>
                            <td class="px-3 tabular-nums">{{ $row->quantity }}</td>
                            <td class="px-3 tabular-nums">{{ $row->reference_unit_cost === null ? 'Unknown' : '$'.number_format($row->quantity * $row->reference_unit_cost, 2) }}</td>
                            <td class="px-3">{{ $row->createdByUser?->name ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-6 text-center">No matching removals in {{ $year }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
    </div>
</x-filament-panels::page>
