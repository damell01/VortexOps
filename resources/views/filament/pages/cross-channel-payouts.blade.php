<x-filament-panels::page>
    @php
        $earnings = $this->earnings;
        $withholding = $this->withholding;
        $statuses = $this->statuses();
    @endphp
    <x-filament::section>
        <div class="mb-4 flex flex-wrap items-center gap-2" role="group" aria-label="Business filter">
            @foreach ($this->businesses() as $id => $name)
                <x-filament::button type="button" wire:key="payout-business-{{ $id }}" wire:click="selectBusiness({{ $id }})" :color="$businessId === $id ? 'primary' : 'gray'" :aria-pressed="$businessId === $id ? 'true' : 'false'">{{ $name }}</x-filament::button>
            @endforeach
        </div>
        <div class="flex flex-wrap items-end gap-4">
            <label class="block">From
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" /></x-filament::input.wrapper>
            </label>
            <label class="block">Through
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="until" /></x-filament::input.wrapper>
            </label>
            <label class="block">Channels
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="channelScope">
                        <option value="pair">Vortex Breaks + Vortex Cards</option>
                        <option value="all">All channels and unallocated pay</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label class="block">Pay run status
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="status">
                        @foreach ($statuses as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <x-filament::button wire:click="export" wire:loading.attr="disabled">Export CSV</x-filament::button>
        </div>
        @foreach ($errors->all() as $error)
            <p role="alert" class="mt-2 text-sm text-danger-600">{{ $error }}</p>
        @endforeach
        <p class="mt-4 text-sm">Includes pay runs whose full pay period falls within these dates. Draft amounts are provisional.</p>
    </x-filament::section>

    <x-filament::section heading="Channel payouts">
        <p class="mb-4 text-sm">Channel amounts include recorded tips and are shown before run-level loan and ledger withholding.</p>
        @if ($earnings->isNotEmpty())
            <p class="mb-4 font-semibold">
                {{ $channelScope === 'pair' ? 'Breaks + Cards' : 'All channel and unallocated pay' }}
                · ${{ number_format($earnings->sum('payout_before_withholding'), 2) }}
                (tips included ${{ number_format($earnings->sum('included_tips'), 2) }})
            </p>
        @endif
        @if ($channelScope === 'all' && $earnings->isNotEmpty())
            <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                @foreach (['Before withholding'=>$earnings->sum('payout_before_withholding'),'Tips included'=>$earnings->sum('included_tips'),'Recorded net payout'=>$earnings->sum('recorded_payout')] as $label=>$amount)
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700"><p class="text-sm">{{ $label }}</p><p class="text-xl font-semibold">${{ number_format($amount,2) }}</p></div>
                @endforeach
            </div>
        @endif
        @foreach ($earnings->groupBy('run_status') as $status => $lines)
            <div class="mb-4">
                <h3 class="font-semibold">{{ $statuses[$status] ?? $status }} total before withholding · ${{ number_format($lines->sum('payout_before_withholding'), 2) }}</h3>
                @foreach ($lines->groupBy('channel') as $channel => $channelLines)
                    <p>{{ $channel }} · ${{ number_format($channelLines->sum('payout_before_withholding'), 2) }} (tips included ${{ number_format($channelLines->sum('included_tips'), 2) }})</p>
                @endforeach
                @if ($channelScope === 'all')
                    <p>Recorded net payout · ${{ number_format($lines->sum('recorded_payout'), 2) }}</p>
                @endif
            </div>
        @endforeach
        <div class="overflow-x-auto">
            <table aria-label="Business payout lines" class="w-full text-sm">
                <thead><tr>
                    @foreach (['Pay run', 'Status', 'Streamer', 'Channel', 'Type', 'Before withholding', 'Included tips'] as $heading)
                        <th scope="col" class="p-2 text-left">{{ $heading }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                @forelse ($earnings as $row)
                    <tr class="border-t">
                        <td class="p-2">#{{ $row['run_id'] }} · {{ $row['week_start'] }} through {{ $row['week_end'] }}</td>
                        <td class="p-2">{{ $statuses[$row['run_status']] ?? $row['run_status'] }}</td>
                        <td class="p-2">{{ $row['streamer'] }}</td>
                        <td class="p-2">{{ $row['channel'] }}</td>
                        <td class="p-2">{{ str($row['payout_type'])->headline() }}</td>
                        <td class="p-2">${{ number_format($row['payout_before_withholding'], 2) }}</td>
                        <td class="p-2">${{ number_format($row['included_tips'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="p-2">No matching payout lines.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>

    @if ($withholding->isNotEmpty())
        <x-filament::section heading="Run-level withholding">
            <p class="mb-4 text-sm">Recorded payroll deductions across all channels for the selected runs. Channel-only ledger corrections are tracked separately in the applicable pay run.</p>
            <div class="overflow-x-auto">
                <table aria-label="Run-level withholding" class="w-full text-sm">
                    <thead><tr>
                        @foreach (['Pay run', 'Streamer', 'Loan withholding', 'Ledger withholding'] as $heading)
                            <th scope="col" class="p-2 text-left">{{ $heading }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                    @foreach ($withholding as $row)
                        <tr class="border-t">
                            <td class="p-2">#{{ $row['run_id'] }}</td>
                            <td class="p-2">{{ $row['streamer'] }}</td>
                            <td class="p-2">${{ number_format($row['recorded_loan_deductions'], 2) }}</td>
                            <td class="p-2">${{ number_format($row['recorded_ledger_deductions'], 2) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
