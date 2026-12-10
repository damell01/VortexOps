<x-filament-panels::page>
    @php
        $loan = $this->record;
        $payments = $loan->payments()->orderByDesc('id')->paginate(20);
        $money = fn ($amount) => '$'.number_format((float) $amount, 2);
    @endphp
    <x-filament::section>
        <x-slot name="heading">{{ $loan->label }}</x-slot>
        <x-slot name="description">{{ $loan->streamer?->name ?? 'Former team member' }} · {{ \App\Models\StreamerLoan::statusLabels()[$loan->status] ?? $loan->status }}</x-slot>
        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-sm text-gray-500">Original amount</dt><dd class="text-xl font-semibold">{{ $money($loan->original_amount) }}</dd></div>
            <div><dt class="text-sm text-gray-500">Remaining balance</dt><dd class="text-xl font-semibold">{{ $money($loan->remaining_balance) }}</dd></div>
            <div><dt class="text-sm text-gray-500">Scheduled repayment</dt><dd class="text-xl font-semibold">{{ $money($loan->weekly_repayment) }}</dd><span class="text-sm">{{ ucfirst($loan->repayment_frequency ?: 'weekly') }}</span></div>
            <div><dt class="text-sm text-gray-500">Automatic payroll deductions</dt><dd class="font-semibold">{{ $loan->deduct_from_payout ? 'Enabled' : 'Disabled' }}</dd></div>
        </dl>
        @if($loan->notes)<p class="mt-4 whitespace-pre-wrap text-sm">{{ $loan->notes }}</p>@endif
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Payment history</x-slot>
        <x-slot name="description">Recorded repayments, including payroll deductions and payments made outside payroll.</x-slot>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b border-gray-200 dark:border-gray-700"><th class="p-3" scope="col">Date</th><th class="p-3" scope="col">Amount</th><th class="p-3" scope="col">Source</th><th class="p-3" scope="col">Note</th></tr></thead>
                <tbody>
                    @forelse($payments as $payment)
                        <tr class="border-b border-gray-200 dark:border-gray-700"><td class="p-3">{{ $payment->payment_date?->format('M j, Y') }}</td><td class="p-3 font-semibold">{{ $money($payment->amount) }}</td><td class="p-3">{{ ucfirst($payment->source ?? 'unknown') }}</td><td class="p-3">{{ $payment->note ?: '—' }}</td></tr>
                    @empty
                        <tr><td colspan="4" class="p-4 text-gray-500">No payments recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $payments->links() }}
    </x-filament::section>
</x-filament-panels::page>
