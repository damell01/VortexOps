<x-filament-panels::page>
    <x-filament::section>
        <p>Assign marketplace orders to the correct streamer. Subtotal is before fees; assignment does not create payroll or change inventory.</p>
        <label>Orders <select wire:model.live="filter"><option value="unassigned">Unassigned</option><option value="assigned">Assigned</option><option value="all">All</option></select></label>
    </x-filament::section>
    @if($orderId)
        <x-filament::section heading="Assign marketplace order">
            <form wire:submit="assign" class="space-y-4">
                <label>Streamer <select wire:model="streamerId"><option value="">Unassigned</option>@foreach($this->streamers as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                <label class="block">Reason or confirmation <textarea class="w-full" wire:model="reason" required maxlength="1000"></textarea></label>
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                <x-filament::button type="submit">Save assignment</x-filament::button>
            </form>
        </x-filament::section>
    @endif
    <x-filament::section>
        @php($earnings = app(\App\Services\MarketplaceEarnings::class)->forOrders($this->orders))
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr>@foreach(['Order','Date','Channel','Item','Subtotal','Ledger net','Tips','Corrections included','Reconciliation','Status','Streamer','Action'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
            @forelse($this->orders as $order)
                <tr class="border-t">
                    <td class="p-3">{{ $order->whatnot_order_id }}</td>
                    <td>{{ $order->ordered_at }}</td>
                    <td>{{ $order->channel }}</td>
                    <td>{{ $order->item_name ?? 'Not available' }}</td>
                    <td>{{ $order->subtotal === null ? '—' : '$'.number_format($order->subtotal, 2) }}</td>
                    @foreach (['net', 'tips', 'corrections'] as $field)
                        @php($amount = $earnings[$order->id][$field])
                        <td>{{ $amount === null ? '—' : '$'.number_format($amount, 2) }}</td>
                    @endforeach
                    <td>
                        {{ $earnings[$order->id]['state'] }}
                        @if($order->streamer_id === null && $earnings[$order->id]['ownership_evidence'])
                            <p>{{ $earnings[$order->id]['ownership_evidence'] }}. Review the owner before assigning.</p>
                        @endif
                    </td>
                    <td>{{ $order->status }}</td>
                    <td>{{ $order->streamer ?? 'Unassigned' }}</td>
                    <td><x-filament::button size="sm" wire:click="selectOrder({{ $order->id }})">Assign</x-filament::button></td>
                </tr>
            @empty
                <tr><td colspan="12" class="p-3">No matching orders.</td></tr>
            @endforelse
        </tbody></table></div>
        {{ $this->orders->links() }}
    </x-filament::section>
</x-filament-panels::page>
