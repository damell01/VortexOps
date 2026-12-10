<x-filament-panels::page>
    <x-filament::section>
        <p>Approved ledger entries not settled through payroll. Track-only and waived entries are not collectible balances. Negative amounts are charges; positive amounts are credits.</p>
        <div class="flex flex-wrap gap-4 mt-4">
            <label>From <input type="date" wire:model.live="from"></label>
            <label>Through <input type="date" wire:model.live="until"></label>
            <label>Streamer <select wire:model.live="streamer"><option value="">All</option>@foreach(\App\Models\Streamer::orderBy('name')->pluck('name','id') as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Status <select wire:model.live="status"><option value="">All</option>@foreach(['Outstanding','Pending draft','Carried forward','Track only','Waived'] as $label)<option>{{ $label }}</option>@endforeach</select></label>
            <x-filament::button wire:click="export">Export CSV</x-filament::button>
        </div>
        @error('from') <p>{{ $message }}</p> @enderror
        @error('until') <p>{{ $message }}</p> @enderror
    </x-filament::section>
    <x-filament::section>
        @foreach($this->rows->groupBy('report_status') as $label=>$rows)
            <p class="font-semibold">{{ $label }}: {{ $rows->count() }} entries · ${{ number_format($rows->sum('amount'),2) }}</p>
        @endforeach
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr>@foreach(['Date','Streamer','Channel','Show','Status','Amount'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
        @forelse($this->rows as $row)
            <tr class="border-t"><td class="p-3">{{ $row->created_date }}</td><td>{{ $row->streamer }}</td><td>{{ $row->channel }}</td><td>{{ $row->show_title }}</td><td>{{ $row->report_status }}</td><td>${{ number_format($row->amount,2) }}</td></tr>
        @empty <tr><td colspan="6" class="p-4">No matching entries.</td></tr> @endforelse
        </tbody></table></div>
    </x-filament::section>
</x-filament-panels::page>
