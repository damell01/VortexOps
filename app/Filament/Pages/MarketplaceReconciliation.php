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
            ->when($this->filter === 'unassigned', fn ($q) => $q->whereNull('o.streamer_id'))
            ->when($this->filter === 'assigned', fn ($q) => $q->whereNotNull('o.streamer_id'))
            ->select('o.*', 'c.name as channel', 's.name as streamer')->orderByDesc('o.ordered_at')->orderByDesc('o.id')->paginate(25);
    }

    #[Computed]
    public function streamers()
    {
        abort_unless(static::canAccess(), 403);

        return Streamer::where('member_type', 'streamer')->where('status', 'active')->orderBy('name')->pluck('name', 'id');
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
        $this->assignmentRevision = $revision;
        $this->reason = '';
    }

    public function assign(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->reason = trim($this->reason);
        $this->validate(['orderId' => 'required|integer', 'streamerId' => 'nullable|integer', 'reason' => 'required|string|max:1000']);
        DB::transaction(function () {
            $order = $this->scopedOrders()->where('o.id', $this->orderId)->lockForUpdate()->first();
            abort_unless($order, 404);
            if ($this->revision($order->id) !== $this->assignmentRevision) {
                throw ValidationException::withMessages(['orderId' => 'The assignment changed. Reopen this order before saving.']);
            }
            if ((int) $order->streamer_id === (int) $this->streamerId) {
                return;
            }
            if ($this->streamerId !== null) {
                if (! Streamer::whereKey($this->streamerId)->where('member_type', 'streamer')->where('status', 'active')->exists()) {
                    throw ValidationException::withMessages(['streamerId' => 'Select an active streamer.']);
                }
                $state = app(MarketplaceEarnings::class)->forOrders([$order])[$order->id]['state'];
                if (in_array($state, MarketplaceEarnings::BLOCKED_STATES, true)) {
                    throw ValidationException::withMessages(['orderId' => 'Resolve the reconciliation status before assigning: '.$state.'.']);
                }
            }
            DB::table('marketplace_assignment_history')->insert([
                'marketplace_order_id' => $order->id,
                'previous_streamer_id' => $order->streamer_id,
                'streamer_id' => $this->streamerId,
                'actor_id' => auth()->id(),
                'reason' => $this->reason,
                'created_at' => now(),
            ]);
            DB::table('marketplace_orders')->where('id', $order->id)->update([
                'streamer_id' => $this->streamerId,
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'assignment_note' => $this->reason,
                'updated_at' => now(),
            ]);
        });
        $this->reset('orderId', 'assignmentRevision', 'streamerId', 'reason');
        unset($this->orders);
        Notification::make()->title('Marketplace attribution saved')->success()->send();
    }
}
