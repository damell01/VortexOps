<x-filament-panels::page>
    <x-filament::section>
        <p>Review approved ledger amounts that were not fully applied to payroll. Negative ledger amounts are charges and positive amounts are credits. Payroll deductions are shown as positive amounts.</p>
        <p class="mt-2 text-sm">Track-only and waived amounts are for reference. A partial deduction can reflect an intentional split and does not schedule another deduction.</p>
        <div class="mt-4 flex flex-wrap items-end gap-4">
            <label class="grid gap-1">
                <span>From (UTC)</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="from" />
                </x-filament::input.wrapper>
            </label>
            <label class="grid gap-1">
                <span>Through (UTC)</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="until" />
                </x-filament::input.wrapper>
            </label>
            <label class="grid gap-1">
                <span>Streamer</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="streamer">
                        <option value="">All streamers</option>
                        @foreach ($this->streamers as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label class="grid gap-1">
                <span>Status</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="status">
                        <option value="">All statuses</option>
                        @foreach (\App\Services\LedgerChargeReport::UNCHARGED_STATUSES as $label)
                            <option>{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <x-filament::button wire:click="export" wire:loading.attr="disabled">Export CSV</x-filament::button>
        </div>
        @foreach (['from', 'until', 'streamer', 'status'] as $field)
            @error($field)
                <p role="alert" class="mt-2 text-sm text-danger-600">{{ $message }}</p>
            @enderror
        @endforeach
    </x-filament::section>
    <x-filament::section>
        @foreach ($this->rows->groupBy('report_status') as $label => $rows)
            <p class="font-semibold">{{ $label }} · {{ $rows->count() }} entries · ${{ number_format($rows->sum('remaining_amount'), 2) }} undeducted</p>
        @endforeach
        <div class="overflow-x-auto" role="region" aria-label="Uncharged ledger entries" tabindex="0">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        @foreach (['Date (UTC)', 'Streamer', 'Channel', 'Show', 'Status', 'Ledger amount', 'Payroll deduction', 'Undeducted'] as $heading)
                            <th scope="col" class="p-3 text-left">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($this->rows as $row)
                        <tr class="border-t" wire:key="uncharged-ledger-{{ $row->id }}-{{ $row->streamer_id }}">
                            <td class="p-3">{{ $row->created_date }}</td>
                            <td class="p-3">{{ $row->streamer }}</td>
                            <td class="p-3">{{ $row->channel }}</td>
                            <td class="p-3">{{ $row->show_title }}</td>
                            <td class="p-3">{{ $row->report_status }}</td>
                            <td class="p-3">${{ number_format($row->amount, 2) }}</td>
                            <td class="p-3">${{ number_format($row->deducted_amount, 2) }}</td>
                            <td class="p-3">${{ number_format($row->remaining_amount, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="p-4">No matching entries.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
