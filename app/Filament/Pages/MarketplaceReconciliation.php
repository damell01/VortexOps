<?php
namespace App\Filament\Pages;

use App\Support\NavVisibility;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;

class MarketplaceReconciliation extends Page
{
    use WithPagination;
    protected static ?string $title = 'Marketplace Sales';
    protected static string|\UnitEnum|null $navigationGroup = 'Payroll';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';
    public string $filter = 'unassigned';
    public ?int $orderId = null;
    public ?int $streamerId = null;
    public string $reason = '';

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

    public function mount(): void { abort_unless(static::canAccess(),403); }
    public function getView(): string { return 'filament.pages.marketplace-reconciliation'; }
    public function updatedFilter(): void { $this->resetPage(); }

    #[Computed]
    public function orders()
    {
        abort_unless(static::canAccess(),403);
        return DB::table('marketplace_orders as o')->join('whatnot_channels as c','c.id','=','o.whatnot_channel_id')
            ->leftJoin('streamers as s','s.id','=','o.streamer_id')
            ->when($this->filter === 'unassigned',fn($q)=>$q->whereNull('o.streamer_id'))
            ->when($this->filter === 'assigned',fn($q)=>$q->whereNotNull('o.streamer_id'))
            ->select('o.*','c.name as channel','s.name as streamer')->orderByDesc('o.ordered_at')->orderByDesc('o.id')->paginate(25);
    }

    #[Computed]
    public function streamers()
    {
        abort_unless(static::canAccess(),403);
        return \App\Models\Streamer::where('member_type','streamer')->where('status','active')->orderBy('name')->pluck('name','id');
    }

    public function selectOrder(int $id): void
    {
        abort_unless(static::canAccess(),403);
        $order = DB::table('marketplace_orders')->where('id',$id)->first();
        abort_unless($order,404);
        $this->orderId = $id;
        $this->streamerId = $order->streamer_id;
        $this->reason = '';
    }

    public function assign(): void
    {
        abort_unless(static::canAccess(),403);
        $this->validate(['orderId'=>'required|integer|exists:marketplace_orders,id','streamerId'=>'nullable|integer','reason'=>'required|string|max:1000']);
        DB::transaction(function () {
            $order = DB::table('marketplace_orders')->where('id',$this->orderId)->lockForUpdate()->first();
            abort_unless($order,404);
            if ($this->streamerId !== null) {
                abort_unless(\App\Models\Streamer::whereKey($this->streamerId)->where('member_type','streamer')->where('status','active')->exists(),422);
                abort_if(DB::table('whatnot_show_orders')->where('whatnot_order_id',$order->whatnot_order_id)->exists(),409,'Order already belongs to a show.');
            }
            if ((int)$order->streamer_id === (int)$this->streamerId) return;
            DB::table('marketplace_assignment_history')->insert(['marketplace_order_id'=>$order->id,'previous_streamer_id'=>$order->streamer_id,'streamer_id'=>$this->streamerId,'actor_id'=>auth()->id(),'reason'=>$this->reason,'created_at'=>now()]);
            DB::table('marketplace_orders')->where('id',$order->id)->update(['streamer_id'=>$this->streamerId,'assigned_by'=>auth()->id(),'assigned_at'=>now(),'assignment_note'=>$this->reason,'updated_at'=>now()]);
        });
        $this->reset('orderId','streamerId','reason');
        unset($this->orders);
        \Filament\Notifications\Notification::make()->title('Marketplace attribution saved')->success()->send();
    }
}
