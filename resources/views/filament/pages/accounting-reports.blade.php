<x-filament-panels::page>
    <x-filament::section>
        <x-filament::tabs label="Accounting report">
            @foreach(['sales'=>'Sales','payroll'=>'Payroll','loans'=>'Loan balances','repayments'=>'Loan repayments'] as $key=>$label)
                <x-filament::tabs.item :active="$tab === $key" wire:click="$set('tab','{{ $key }}')">{{ $label }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
        <p class="mt-4">{{ $tab === 'sales' ? 'Imported daily Whatnot estimated sales and earnings by channel; marketplace is a subset, not additional revenue.' : ($tab === 'loans' ? 'Current balances, not historical balances.' : ($tab === 'payroll' ? 'Non-draft payroll by pay-run ending date. Recorded payout includes applicable tips and deductions.' : 'Recorded loan payments by payment date.')) }}</p>
        <div class="flex flex-wrap gap-4 mt-4">
            @if($tab !== 'loans')
                <label>From <input type="date" wire:model.live="from"></label>
                <label>Through <input type="date" wire:model.live="until"></label>
            @endif
            <x-filament::button wire:click="export">Export CSV</x-filament::button>
        </div>
    </x-filament::section>
    <x-filament::section>
        <div class="overflow-x-auto"><table class="w-full text-sm">
            @if($this->rows->isNotEmpty())
                <thead><tr>@foreach(array_keys((array)$this->rows->first()) as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead>
            @endif
            <tbody>@forelse($this->rows as $row)<tr class="border-t">@foreach((array)$row as $value)<td class="p-3">{{ $value }}</td>@endforeach</tr>@empty<tr><td class="p-3">No records found.</td></tr>@endforelse</tbody>
        </table></div>
    </x-filament::section>
</x-filament-panels::page>
