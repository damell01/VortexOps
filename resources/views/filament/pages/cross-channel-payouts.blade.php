<x-filament-panels::page>
    <x-filament::section>
        <p>Recorded payroll lines for pay runs fully contained in the selected dates. Included tips and deductions are informational components, not additional amounts to add or subtract from recorded pay. Unallocated lines have no recorded originating channel.</p>
        <div class="flex flex-wrap gap-4 mt-4">
            <label>From <input type="date" wire:model.live="from"></label>
            <label>Through <input type="date" wire:model.live="until"></label>
            <label>Business <select wire:model.live="business"><option value="">All</option>@foreach(\App\Models\Business::orderBy('name')->pluck('name','id') as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Channel <select wire:model.live="channel"><option value="">All</option><option value="unallocated">Unallocated</option>@foreach(\App\Models\WhatnotChannel::orderBy('name')->pluck('name','id') as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Run status <select wire:model.live="status">@foreach(['all','draft','finalized','submitted_to_adp','paid'] as $status)<option value="{{ $status }}">{{ ucfirst(str_replace('_',' ',$status)) }}</option>@endforeach</select></label>
            <x-filament::button wire:click="export">Export CSV</x-filament::button>
        </div>
        @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
    </x-filament::section>
    <x-filament::section>
        @foreach($this->rows->groupBy('run_status') as $status=>$rows)
            <p>{{ ucfirst($status) }} recorded payout: ${{ number_format($rows->sum('recorded_payout'),2) }}</p>
        @endforeach
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr>@foreach(['Run','Status','Streamer','Channel','Type','Recorded payout','Tips included','Loan deductions','Ledger deductions'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
        @forelse($this->rows as $row)
            <tr class="border-t"><td>{{ $row['run_id'] }}</td><td>{{ $row['run_status'] }}</td><td>{{ $row['streamer'] }}</td><td>{{ $row['channel'] }}</td><td>{{ $row['payout_type'] }}</td>@foreach(['recorded_payout','included_tips','recorded_loan_deductions','recorded_ledger_deductions'] as $field)<td>${{ number_format($row[$field],2) }}</td>@endforeach</tr>
        @empty <tr><td colspan="9">No matching payout lines.</td></tr>@endforelse
        </tbody></table></div>
    </x-filament::section>
</x-filament-panels::page>
