<?php

namespace App\Filament\Pages;

use App\Models\Streamer;
use App\Services\MarketplaceEarnings;
use App\Support\ChannelContext;
use App\Support\NavVisibility;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class MarketplaceReconciliation extends Page
{
    use WithPagination;

    protected static ?string $title = 'Marketplace Sales';

    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    public string $filter = 'unassigned';

    #[Locked]
    public ?int $orderId = null;

    #[Locked]
    public ?int $assignmentRevision = null;

    public ?int $streamerId = null;
    public string $target = 'streamer';
    public ?int $houseBusinessId = null;
    public ?int $includedShowId = null;
    public string $showSearch = '';

    public string $reason = '';
    public ?string $productCost = null;
    public ?string $compensation = null;
    public ?string $burden = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user && $user->isAdmin() && $user->canSeeBusinessFinancials()
            && ! NavVisibility::isHiddenForUser(static::class, $user);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getView(): string
    {
        return 'filament.pages.marketplace-reconciliation';
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function orders()
    {
        abort_unless(static::canAccess(), 403);

        return $this->scopedOrders()->join('whatnot_channels as c', 'c.id', '=', 'o.whatnot_channel_id')
            ->leftJoin('streamers as s', 's.id', '=', 'o.streamer_id')
            ->leftJoin('businesses as hb','hb.id','=','o.house_business_id')->leftJoin('shows as linked','linked.id','=','o.included_show_id')
            ->when($this->filter === 'unassigned', fn ($q) => $q->whereNull('o.streamer_id')->whereNull('o.house_business_id')->whereNull('o.included_show_id'))
            ->when($this->filter === 'assigned', fn ($q) => $q->where(fn($q)=>$q->whereNotNull('o.streamer_id')->orWhereNotNull('o.house_business_id')->orWhereNotNull('o.included_show_id')))
            ->when($this->filter === 'house',fn($q)=>$q->whereNotNull('o.house_business_id'))
            ->when($this->filter === 'show',fn($q)=>$q->whereNotNull('o.included_show_id'))
            ->select('o.*', 'c.name as channel', 's.name as streamer','hb.name as house_business','linked.title as linked_show')->orderByDesc('o.ordered_at')->orderByDesc('o.id')->paginate(25);
    }

    #[Computed]
    public function streamers()
    {
        abort_unless(static::canAccess(), 403);

        return Streamer::where('member_type', 'streamer')->where('status', 'active')->orderBy('name')->pluck('name', 'id');
    }

    #[Computed]
    public function houseBusinesses()
    {
        abort_unless(static::canAccess(),403);
        return DB::table('businesses')->orderBy('name')->pluck('name','id');
    }

    private function eligibleShows(object $order): Builder
    {
        return DB::table('shows as sh')->where('sh.whatnot_channel_id',$order->whatnot_channel_id)
            ->where('sh.is_operational',true)->where('sh.status','!=','cancelled')
            ->whereExists(fn($q)=>$q->from('streamer_log_entries as log')->whereColumn('log.show_id','sh.id'));
    }

    #[Computed]
    public function linkableShows()
    {
        abort_unless(static::canAccess(),403);
        $order = $this->scopedOrders()->where('o.id',$this->orderId)->first();
        if (!$order) return collect();
        return $this->eligibleShows($order)
            ->when(trim($this->showSearch)!=='',fn($q)=>$q->where(fn($q)=>$q->where('sh.title','like','%'.trim($this->showSearch).'%')->orWhere('sh.show_date','like','%'.trim($this->showSearch).'%')))
            ->orderByDesc('sh.show_date')->limit(100)->get(['sh.id','sh.title','sh.show_date']);
    }

    private function scopedOrders(): Builder
    {
        return DB::table('marketplace_orders as o')
            ->when(ChannelContext::currentId(), fn ($query, $channelId) => $query->where('o.whatnot_channel_id', $channelId));
    }

    private function revision(int $orderId): ?int
    {
        $revision = DB::table('marketplace_assignment_history')->where('marketplace_order_id', $orderId)->max('id');

        return $revision === null ? null : (int) $revision;
    }

    public function selectOrder(int $id): void
    {
        abort_unless(static::canAccess(), 403);
        [$order, $revision] = DB::transaction(function () use ($id) {
            $order = $this->scopedOrders()->where('o.id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);

            return [$order, $this->revision($id)];
        });
        $this->orderId = $id;
        $this->streamerId = $order->streamer_id;
        $this->houseBusinessId = $order->house_business_id;
        $this->includedShowId = $order->included_show_id;
        $this->target = $order->house_business_id ? 'house' : ($order->included_show_id ? 'show' : 'streamer');
        $this->showSearch = '';
        $this->assignmentRevision = $revision;
        $this->reason = '';
        $this->productCost = $order->accounting_product_cost;
        $this->compensation = $order->accounting_compensation;
        $this->burden = $order->accounting_burden ?? (\App\Support\ProfitShareFormula::ratePerShipment() === null ? '0.00' : null);
    }

    public function saveAccounting(): void
    {
        abort_unless(static::canAccess() && auth()->user()->isOwner(),403);
        $this->validate(['productCost'=>'required|numeric|decimal:0,2|min:0|max:99999999999.99','burden'=>'required|numeric|decimal:0,2|min:0|max:99999999999.99','reason'=>'required|string|max:1000']);
        DB::transaction(function () {
            $order = $this->scopedOrders()->where('o.id',$this->orderId)->lockForUpdate()->first();
            abort_unless($order,404);
            $business = Streamer::whereKey($order->streamer_id)->value('business_id');
            $earnings = app(MarketplaceEarnings::class)->forOrders([$order])[$order->id];
            if (!$business || $this->revision($order->id) !== $this->assignmentRevision || $earnings['net'] === null) {
                throw ValidationException::withMessages(['orderId'=>'Assigned order, matching revision and ledger earnings required.']);
            }
            if (DB::table('payouts')->where('marketplace_order_id',$order->id)->where('status','!=','draft')->exists()) {
                throw ValidationException::withMessages(['orderId'=>'This sale has a closed payout; review payroll before changing financial inputs.']);
            }
            $data = ['accounting_product_cost'=>$this->productCost,'accounting_burden'=>$this->burden,'accounting_streamer_id'=>$order->streamer_id,'accounting_business_id'=>$business];
            DB::table('marketplace_orders')->where('id',$order->id)->update($data+['updated_at'=>now()]);
            activity('accounting')->causedBy(auth()->user())->withProperties(['order_id'=>$order->id,'before'=>array_intersect_key((array)$order,$data),'after'=>$data,'reason'=>$this->reason])->log('Marketplace accounting updated');
        });
        unset($this->orders);
        Notification::make()->title('Marketplace accounting saved')->success()->send();
    }

    public function assign(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->reason = trim($this->reason) ?: 'Marketplace ownership confirmed by administrator';
        $this->validate(['orderId' => 'required|integer', 'streamerId' => 'nullable|integer', 'target'=>'required|in:streamer,house,show', 'houseBusinessId'=>'nullable|required_if:target,house|integer', 'includedShowId'=>'nullable|required_if:target,show|integer', 'reason' => 'required|string|max:1000']);
        DB::transaction(function () {
            $order = $this->scopedOrders()->where('o.id', $this->orderId)->lockForUpdate()->first();
            abort_unless($order, 404);
            if ($this->revision($order->id) !== $this->assignmentRevision) {
                throw ValidationException::withMessages(['orderId' => 'The assignment changed. Reopen this order before saving.']);
            }
            $streamer = $this->target === 'streamer' ? $this->streamerId : null;
            $house = $this->target === 'house' ? $this->houseBusinessId : null;
            $show = $this->target === 'show' ? $this->includedShowId : null;
            if ((int)$order->streamer_id === (int)$streamer && (int)$order->house_business_id === (int)$house && (int)$order->included_show_id === (int)$show) return;
            if (DB::table('payouts')->where('marketplace_order_id',$order->id)->exists()) {
                throw ValidationException::withMessages(['orderId'=>'This order is linked to payroll. Review the payout before changing its assignment.']);
            }
            if ($streamer !== null && !Streamer::whereKey($streamer)->where('member_type','streamer')->where('status','active')->exists()) {
                throw ValidationException::withMessages(['streamerId'=>'Select an active streamer.']);
            }
            if ($house !== null && !DB::table('businesses')->where('id',$house)->exists()) {
                throw ValidationException::withMessages(['houseBusinessId'=>'Select a valid business.']);
            }
            if ($show !== null && !$this->eligibleShows($order)->where('sh.id',$show)->exists()) {
                throw ValidationException::withMessages(['includedShowId'=>'Select a show on this channel with an existing streamer report.']);
            }
            if ($streamer !== null || $house !== null || $show !== null) {
                $state = app(MarketplaceEarnings::class)->forOrders([$order])[$order->id]['state'];
                // An existing show attribution is expected when documenting an already included sale.
                // Do not permit a second independent payout or house revenue entry for conflicted orders.
                $sameShowConflict = $show !== null && $state === 'Show conflict'
                    && DB::table('whatnot_show_orders')->where('whatnot_order_id',$order->whatnot_order_id)->where('show_id',$show)->exists()
                    && !DB::table('whatnot_show_orders')->where('whatnot_order_id',$order->whatnot_order_id)->where('show_id','!=',$show)->exists()
                    && !in_array(strtolower(trim($order->status ?? '')),['cancelled','canceled','failed'],true);
                if (in_array($state,MarketplaceEarnings::BLOCKED_STATES,true) && !$sameShowConflict) {
                    throw ValidationException::withMessages(['orderId'=>'Resolve the reconciliation status before assigning: '.$state.'.']);
                }
            }
            DB::table('marketplace_assignment_history')->insert([
                'marketplace_order_id' => $order->id,
                'previous_streamer_id' => $order->streamer_id,
                'previous_house_business_id'=>$order->house_business_id,'previous_included_show_id'=>$order->included_show_id,
                'streamer_id' => $streamer,
                'house_business_id'=>$house,'included_show_id'=>$show,
                'actor_id' => auth()->id(),
                'reason' => $this->reason,
                'created_at' => now(),
            ]);
            DB::table('marketplace_orders')->where('id', $order->id)->update([
                'streamer_id' => $streamer,
                'house_business_id'=>$house,'included_show_id'=>$show,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'assignment_note' => $this->reason,
                'accounting_product_cost'=>null,'accounting_compensation'=>null,'accounting_burden'=>null,'accounting_streamer_id'=>null,'accounting_business_id'=>null,
                'updated_at' => now(),
            ]);
        });
        $this->reset('orderId', 'assignmentRevision', 'streamerId', 'reason','target','houseBusinessId','includedShowId','showSearch');
        unset($this->orders);
        Notification::make()->title('Marketplace attribution saved')->success()->send();
    }
}
