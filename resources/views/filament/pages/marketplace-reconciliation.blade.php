<x-filament-panels::page>
    <div class="vx-marketplace" data-vx-no-pagination>
    <style>
    .vx-marketplace{display:grid;gap:12px;min-width:0;width:100%;font-size:13px}.vx-marketplace .fi-section-content{padding:14px}.vx-marketplace .market-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.vx-marketplace .market-toolbar p{max-width:70ch;line-height:1.5;color:var(--vxw-muted,#64748b)}.vx-marketplace .market-tabs{display:flex;gap:5px;flex-wrap:wrap}.vx-marketplace .market-tabs button{padding:7px 12px;border:1px solid var(--vxw-border,#e3ddeb);border-radius:7px;font-size:13px;font-weight:600}.vx-marketplace .market-tabs button[aria-pressed=true]{background:#6941b5;color:white;border-color:#6941b5}.vx-marketplace .market-scroll{overflow-x:auto;max-width:100%;min-width:0;border:1px solid var(--vxw-border,#e3ddeb);border-radius:8px}.vx-marketplace table{width:100%;border-spacing:0;border-collapse:separate;table-layout:auto;font-size:12px}.vx-marketplace table thead,.vx-marketplace table tr,.vx-marketplace table th{position:static!important;inset:auto!important;transform:none!important}.vx-marketplace table thead{display:table-header-group!important}.vx-marketplace table tr{display:table-row!important}.vx-marketplace table th,.vx-marketplace table td{display:table-cell!important;padding:9px 10px;vertical-align:middle;border-bottom:1px solid var(--vxw-border,#e3ddeb);line-height:1.4}.vx-marketplace table th{background:color-mix(in srgb,var(--vxw-surface,#fff) 90%,#6941b5);font-weight:650;white-space:normal;text-align:left}.vx-marketplace tbody tr:nth-child(even){background:color-mix(in srgb,var(--vxw-surface,#fff) 96%,#6941b5)}.vx-marketplace .market-money{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.vx-marketplace .market-item{min-width:180px;max-width:300px;overflow-wrap:anywhere}.vx-marketplace .market-date{white-space:nowrap}.vx-marketplace .market-meta{display:block;color:var(--vxw-muted,#64748b);font-size:11px;line-height:1.4}.vx-marketplace .market-pill{display:inline-block;padding:3px 7px;border-radius:6px;background:color-mix(in srgb,var(--vxw-surface,#fff) 86%,#a78bfa);font-size:11px;font-weight:600}.vx-marketplace .market-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:12px;align-items:end}.vx-marketplace .market-form label{display:grid;gap:5px;font-weight:600}.vx-marketplace .market-form :is(input,select,textarea){width:100%;border:1px solid var(--vxw-border,#d1d5db);border-radius:7px;padding:8px;background:var(--vxw-surface,#fff);color:inherit}.vx-marketplace .market-form textarea{min-height:60px}.vx-marketplace .market-form .market-wide{grid-column:1/-1}.vx-marketplace .market-scroll .fi-btn{white-space:nowrap}.vx-marketplace .vx-mobile-pages{display:none!important}.vx-marketplace tr.vx-mobile-page-hidden{display:table-row!important}
    </style>
    <x-filament::section>
        <div class="market-toolbar"><div><strong>Review and assign Marketplace orders</strong><p>Assign to a streamer, house sales or an existing show. House and linked-show sales do not create a separate payout.</p></div><div class="market-tabs" role="group" aria-label="Order filter">@foreach(['unassigned'=>'Unassigned','assigned'=>'Assigned','house'=>'House sales','show'=>'Included in show','all'=>'All'] as $key=>$label)<button type="button" wire:click="$set('filter','{{ $key }}')" aria-pressed="{{ $filter===$key?'true':'false' }}">{{ $label }}</button>@endforeach</div></div>
    </x-filament::section>
    @if($orderId)
        <x-filament::section heading="Assign marketplace order">
            <form wire:submit="assign" class="market-form">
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
                <label class="market-wide">Reason (optional) <textarea class="w-full" wire:model="reason" maxlength="1000"></textarea></label>
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                <x-filament::button type="submit">Save assignment</x-filament::button>
            </form>
            @if(auth()->user()->isOwner() && $this->orders->getCollection()->contains(fn($order)=>(int)$order->id===$orderId && $order->streamer_id !== null))
                <form wire:submit="saveAccounting" class="market-form">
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
        <div class="market-scroll" role="region" aria-label="Marketplace orders" tabindex="0"><table><thead><tr>@foreach(['Order','Date','Channel','Item','Subtotal','Ledger net','Tips','Corrections included','Reconciliation','Status','Assignment','Accounting inputs','Action'] as $heading)<th scope="col" class="p-3 text-left">{{ $heading }}</th>@endforeach</tr></thead><tbody>
            @forelse($this->orders as $order)
                <tr class="border-t">
                    <td><strong>{{ $order->whatnot_order_id }}</strong></td>
                    <td class="market-date">{{ $order->ordered_at ? \Illuminate\Support\Carbon::parse($order->ordered_at)->format("M j, Y") : "—" }}<span class="market-meta">{{ $order->ordered_at ? \Illuminate\Support\Carbon::parse($order->ordered_at)->format("g:i A") : "" }}</span></td>
                    <td>{{ $order->channel }}</td>
                    <td class="market-item">{{ $order->item_name ?? 'Not available' }}</td>
                    <td class="market-money">{{ \App\Support\AccountingDisplay::money($order->subtotal) }}</td>
                    @foreach (['net', 'tips', 'corrections'] as $field)
                        @php($amount = $earnings[$order->id][$field])
                        <td class="market-money">{{ \App\Support\AccountingDisplay::money($amount) }}</td>
                    @endforeach
                    <td>
                        {{ $earnings[$order->id]['state'] }}
                        @if($order->streamer_id === null && !$order->house_business_id && !$order->included_show_id && $earnings[$order->id]['ownership_evidence'])
                            <span class="market-meta">{{ $earnings[$order->id]['ownership_evidence'] }}</span>
                        @endif
                    </td>
                    <td><span class="market-pill">{{ $order->status }}</span></td>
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
    </div>
</x-filament-panels::page>
