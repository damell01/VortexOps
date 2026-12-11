<x-filament-panels::page>
    <x-filament::section>
        <p>Assign each Marketplace sale like an unassigned stream. Assigned sales enter the regular draft pay run when earnings and required inputs are available. No streamer show report is required; assignment does not change inventory.</p>
        <label>Orders <select wire:model.live="filter"><option value="unassigned">Unassigned</option><option value="assigned">Assigned</option><option value="all">All</option></select></label>
    </x-filament::section>
    @if($orderId)
        <x-filament::section heading="Assign marketplace order">
            <form wire:submit="assign" class="space-y-4">
                <label>Streamer <select wire:model="streamerId"><option value="">Unassigned</option>@foreach($this->streamers as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                <label class="block">Reason (optional) <textarea class="w-full" wire:model="reason" maxlength="1000"></textarea></label>
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                <x-filament::button type="submit">Save assignment</x-filament::button>
            </form>
            @if(auth()->user()->isOwner() && $this->orders->getCollection()->contains(fn($order)=>(int)$order->id===$orderId && $order->streamer_id !== null))
                <form wire:submit="saveAccounting" class="space-y-4">
                    <p>For profit-share sales, confirm product cost and burden only when needed. VortexOps calculates compensation from the streamer's regular pay settings. Enter zero only if verified. No show report is needed.</p>
                    <label class="block">Product cost <input type="number" min="0" step=".01" wire:model="productCost" required></label>
                    <label class="block">Burden <input type="number" min="0" step=".01" wire:model="burden" required></label>
                    <label class="block">Accounting source / reason <textarea wire:model="reason" required maxlength="1000"></textarea></label>
                    <x-filament::button type="submit">Save accounting inputs</x-filament::button>
                </form>
            @endif
        </x-filament::section>
    @endif
    <x-filament::section>
        @php($earnings = app(\App\Services\MarketplaceEarnings::class)->forOrders($this->orders))
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr>@foreach(['Order','Date','Channel','Item','Subtotal','Ledger net','Tips','Corrections included','Reconciliation','Status','Streamer','Accounting inputs','Action'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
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
                    <td>{{ $order->accounting_product_cost === null || $order->accounting_burden === null ? 'Review if required by pay rule' : 'Recorded' }}</td>
                    <td><x-filament::button size="sm" wire:click="selectOrder({{ $order->id }})">{{ $order->streamer_id ? 'Review' : 'Assign' }}</x-filament::button></td>
                </tr>
            @empty
                <tr><td colspan="13" class="p-3">No matching orders.</td></tr>
            @endforelse
        </tbody></table></div>
        {{ $this->orders->links() }}
    </x-filament::section>
</x-filament-panels::page>
