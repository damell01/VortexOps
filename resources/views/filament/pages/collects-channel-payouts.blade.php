<x-filament-panels::page>
    <x-filament::section>
        <x-filament::tabs label="Business">
            <x-filament::tabs.item :active="$businessTab === 'collects'" wire:click="$set('businessTab', 'collects')">Collects</x-filament::tabs.item>
            <x-filament::tabs.item :active="$businessTab === 'estill'" wire:click="$set('businessTab', 'estill')">Estill Distribution</x-filament::tabs.item>
        </x-filament::tabs>
        <p>Recorded show-linked payouts for {{ $businessTab === 'estill' ? 'Estill Distribution across all channels' : 'Collects on Breaks and Cards' }}. Tips and payroll ledger deductions are shown separately, not added to recorded payout again. Draft amounts are provisional. Payments without a show are excluded.</p>
        <div class="flex flex-wrap gap-4 mt-4">
            <label>From <input type="date" wire:model.live="from"></label>
            <label>Through <input type="date" wire:model.live="until"></label>
            <x-filament::button wire:click="export">Export CSV</x-filament::button>
        </div>
        @error('from') <p>{{ $message }}</p> @enderror
        @error('until') <p>{{ $message }}</p> @enderror
    </x-filament::section>
    <x-filament::section>
        @foreach($this->rows->groupBy('channel') as $channel=>$rows)
            <p class="font-semibold">{{ $channel }}: ${{ number_format($rows->sum('payout'),2) }}</p>
        @endforeach
        <p class="font-bold">Combined recorded payout: ${{ number_format($this->rows->sum('payout'),2) }}</p>
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr>@foreach(['Streamer','Channel','Status','Shows','Tips included','Ledger deductions','Recorded payout'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
        @forelse($this->rows as $row)
            <tr class="border-t">@foreach($row as $key=>$value)<td class="p-3">{{ in_array($key,['tips','deductions','payout']) ? '$'.number_format($value,2) : $value }}</td>@endforeach</tr>
        @empty <tr><td colspan="7">No matching payouts.</td></tr> @endforelse
        </tbody></table></div>
    </x-filament::section>
</x-filament-panels::page>
