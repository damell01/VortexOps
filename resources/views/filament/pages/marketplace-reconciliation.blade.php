<x-filament-panels::page>
    <x-filament::section>
        <p>Assign a Marketplace sale directly to a streamer, to house sales, or link it to a show where it was already included in the streamer report. House and linked-show sales do not create a separate payout or change inventory.</p>
        <label>Orders <select wire:model.live="filter"><option value="unassigned">Unassigned</option><option value="assigned">Assigned</option><option value="house">House sales</option><option value="show">Included in show</option><option value="all">All</option></select></label>
    </x-filament::section>
    @if($orderId)
        <x-filament::section heading="Assign marketplace order">
            <form wire:submit="assign" class="space-y-4">
                <label class="block">Assignment type <select wire:model.live="target"><option value="streamer">Streamer / unassigned</option><option value="house">House sale</option><option value="show">Included in streamer report</option></select></label>
                @if($target === 'streamer')
                <label>Streamer <select wire:model="streamerId"><option value="">Unassigned</option>@foreach($this->streamers as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                @elseif($target === 'house')
                    <label class="block">Business <select wire:model="houseBusinessId"><option value="">Select business</option>@foreach($this->houseBusinesses as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                    <p class="text-sm text-gray-500">Business revenue only. No individual payout.</p>
                @else
                    <label class="block">Find show <input type="search" wire:model.live.debounce.300ms="showSearch" placeholder="Search title or date"></label>
                    <label class="block">Existing show <select wire:model="includedShowId"><option value="">Select show</option>@foreach($this->linkableShows as $show)<option value="{{ $show->id }}">{{ $show->show_date }} · {{ $show->title }}</option>@endforeach</select></label>
                    <p class="text-sm text-gray-500">Confirm this sale is already included in the selected report. Linking does not add revenue, product cost or pay again.</p>
                @endif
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
        <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr>@foreach(['Order','Date','Channel','Item','Subtotal','Ledger net','Tips','Corrections included','Reconciliation','Status','Assignment','Accounting inputs','Action'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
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
                        @if($order->streamer_id === null && !$order->house_business_id && !$order->included_show_id && $earnings[$order->id]['ownership_evidence'])
                            <p>{{ $earnings[$order->id]['ownership_evidence'] }}. Review the owner before assigning.</p>
                        @endif
                    </td>
                    <td>{{ $order->status }}</td>
                    <td>{{ $order->house_business_id ? 'House · '.$order->house_business : ($order->included_show_id ? 'Included in show · '.$order->linked_show : ($order->streamer ?? 'Unassigned')) }}</td>
                    <td>{{ $order->house_business_id || $order->included_show_id ? 'No separate payout' : ($order->accounting_product_cost === null || $order->accounting_burden === null ? 'Review if required by pay rule' : 'Recorded') }}</td>
                    <td><x-filament::button size="sm" wire:click="selectOrder({{ $order->id }})">{{ $order->streamer_id || $order->house_business_id || $order->included_show_id ? 'Review' : 'Assign' }}</x-filament::button></td>
                </tr>
            @empty
                <tr><td colspan="13" class="p-3">No matching orders.</td></tr>
            @endforelse
        </tbody></table></div>
        {{ $this->orders->links() }}
    </x-filament::section>
</x-filament-panels::page>
