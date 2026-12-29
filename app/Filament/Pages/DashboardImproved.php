<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\DashboardNeedsAttentionWidget;
use App\Filament\Widgets\DashboardShowsKpiWidget;
use App\Filament\Widgets\FulfillmentInventoryWidget;
use App\Filament\Widgets\RecentShowsWidget;
use App\Filament\Widgets\StreamerInventoryWidget;
use App\Filament\Widgets\StreamerOverviewWidget;
use App\Filament\Widgets\StreamerProfitShareWidget;
use App\Filament\Widgets\StreamerShowsToReviewWidget;
use App\Filament\Widgets\UpcomingShowsWidget;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Payout;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\Show;
use App\Models\StreamerLogEntry;
use App\Models\StreamerLogItem;
use Illuminate\Support\Facades\Schema;
use App\Support\ChannelContext;
use Filament\Pages\Dashboard;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class DashboardImproved extends Dashboard
{
    public function getView(): string
    {
        return 'filament.pages.dashboard-improved';
    }

    /**
     * Fulfillment team members (packers and the fulfillment admin) start on
     * Fulfillment Home: their stations, ready shows and the sign-off queue.
     */
    public function mount(): void
    {
        if ($url = self::fulfillmentLandingUrl(auth()->user())) {
            $this->redirect($url);
        }
    }

    public static function fulfillmentLandingUrl(?\App\Models\User $user): ?string
    {
        $fulfillmentOnly = $user && ($user->isFulfillment() || $user->isFulfillmentAdmin())
            && ! $user->hasAnyRole(['admin', 'super_admin']) && ! $user->isOwner() && ! $user->usesStreamerDashboard();
        return $fulfillmentOnly && ! $user->isStreamerAssistant()
            && \App\Support\FulfillmentAccess::moduleEnabled()
            && \App\Support\FulfillmentAccess::isMember($user)
            && ! \App\Support\NavVisibility::isHiddenForUser(FulfillmentHome::class, $user)
            ? FulfillmentHome::getUrl(panel: 'admin') : null;
    }

    public function getHeading(): string|\Illuminate\Contracts\Support\Htmlable|null
    {
        $user = auth()->user();
        if ($user?->isAdmin() && ! $user->usesStreamerDashboard()) return 'Operations Dashboard';
        return $user?->usesStreamerDashboard() ? null : parent::getHeading();
    }

    public function getSubheading(): ?string
    {
        $user = auth()->user();
        if ($user?->isStreamerAssistant()) return 'Clock in, clock out, and view your paid pay runs';
        if (! $user?->usesStreamerDashboard() && ($user?->isFulfillment() || $user?->isFulfillmentAdmin()) && ! $user?->hasAnyRole(['admin', 'super_admin']) && ! $user?->isOwner()) return $user->isFulfillmentAdmin() ? 'Stations, shipments, and team issues' : 'Assigned packing work and shifts';
        if ($user?->usesStreamerDashboard() || $user?->isAdmin()) return null;
        return $this->getDashboardContextLabel().' operations center';
    }

    /** Branded context transferred into the compact admin hero. */
    public function getDashboardContextLabel(): string
    {
        $channel = ChannelContext::current();
        return $channel?->display_title ?: $channel?->name ?: 'Vortex Breaks';
    }

    /** For a streamer: how many show reports are waiting on them. */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();
        if (! $user?->usesStreamerDashboard() || ! $user->streamer) {
            return null;
        }
        $count = \App\Livewire\StreamerHome::toCompleteCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public function getWidgets(): array
    {
        if ((bool) Setting::get('demo_mode', false)) return [];

        $user = auth()->user();

        if ($user?->isStreamerAssistant()) return [];

        if ($user?->usesStreamerDashboard()) {
            return [
                StreamerOverviewWidget::class,
                StreamerInventoryWidget::class,
                StreamerShowsToReviewWidget::class,
                StreamerProfitShareWidget::class,
                RecentShowsWidget::class,
            ];
        }

        if (! $user?->usesStreamerDashboard() && ($user?->isFulfillment() || $user?->isFulfillmentAdmin()) && ! $user?->hasAnyRole(['admin', 'super_admin']) && ! $user?->isOwner()) {
            return [
                // Dedicated fulfillment dashboard cards render in the page view.
            ];
        }

        if ($user?->isAdmin() && ! $user->usesStreamerDashboard()) {
            return [
                DashboardShowsKpiWidget::class,
                \App\Filament\Widgets\GoalsProgressWidget::class,
                UpcomingShowsWidget::class,
                DashboardNeedsAttentionWidget::class,
                RecentShowsWidget::class,
            ];
        }

        return [];
    }


    public function addAssistantManualTimeAction(): Action
    {
        return Action::make('addAssistantManualTime')
            ->label('Add missed time')
            ->icon('heroicon-m-plus')
            ->color('primary')
            ->visible(fn () => (bool) auth()->user()?->isStreamerAssistant())
            ->modalHeading('Submit missed time')
            ->modalDescription('Manual entries require an admin to approve them before they count toward payroll.')
            ->modalSubmitActionLabel('Submit for approval')
            ->schema([
                DateTimePicker::make('in')->label('Clock in')->timezone(auth()->user()?->timezone ?: config('app.timezone'))->seconds(false)->required(),
                DateTimePicker::make('out')->label('Clock out')->timezone(auth()->user()?->timezone ?: config('app.timezone'))->seconds(false)->required()->after('in'),
                Select::make('reason')->label('Reason for work')->options(\App\Models\TimeEntry::REASONS)->required(),
                Textarea::make('why')->label('Why was this time missed?')->rows(3)->required()->maxLength(500),
            ])
            ->action(function (array $data, Action $action): void {
                abort_unless(auth()->user()?->isStreamerAssistant(), 403);
                $user = auth()->user();
                try {
                    app(\App\Services\TimeTrackingService::class)->addManual(
                        $user, $user,
                        Carbon::parse($data['in'], $user->timezone ?: config('app.timezone')),
                        Carbon::parse($data['out'], $user->timezone ?: config('app.timezone')),
                        $data['why'], null, $data['reason']
                    );
                } catch (ValidationException $e) {
                    Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();
                    $action->halt();
                }
                $this->assistantTimePage = 1;
                Notification::make()->title('Time submitted for admin approval')->success()->send();
            });
    }

    public int $assistantPayPage = 1;
    public int $assistantTimePage = 1;

    public function previousAssistantTimePage(): void
    {
        $this->assistantTimePage = max(1, $this->assistantTimePage - 1);
    }

    public function nextAssistantTimePage(): void
    {
        $this->assistantTimePage++;
    }


    public function previousAssistantPayPage(): void
    {
        $this->assistantPayPage = max(1, $this->assistantPayPage - 1);
    }

    public function nextAssistantPayPage(): void
    {
        $this->assistantPayPage++;
    }

    public function getViewData(): array
    {
        $user = auth()->user();
        $data = ['roleMode' => 'user'];
        if ($user?->isStreamerAssistant()) {
            return [
                'roleMode' => 'assistant',
                'assistantPaidTotal' => \App\Support\AssistantPaidPay::query($user)->sum('calculated_payout'),
                'assistantTimeEntries' => \App\Models\TimeEntry::query()->where('user_id', $user->id)
                    ->with('show:id,title')->orderByDesc('clocked_in_at')
                    ->paginate(10, ['*'], 'assistantTimePage', max(1, $this->assistantTimePage)),
                'assistantWeekMinutes' => \App\Models\TimeEntry::query()->where('user_id', $user->id)
                    ->where('clocked_in_at', '>=', now()->startOfWeek())->whereNotNull('clocked_out_at')
                    ->get()->sum(fn ($entry) => (int) ($entry->duration_minutes ?? 0)),
                'assistantRecentPay' => \App\Support\AssistantPaidPay::query($user)->with('batch')->latest('id')
                    ->paginate(10, ['*'], 'assistantPayPage', max(1, $this->assistantPayPage)),
            ];
        }

        if ($user?->isAdmin() && ! $user->usesStreamerDashboard()) {
            $data['roleMode'] = 'admin';
            $data['inventoryHealth'] = $this->inventoryHealth();
            $data['recentInventoryActivity'] = $this->recentInventoryActivity();
            $data['adminSummary'] = $this->adminSummary();
            $data['dashboardOverview'] = $this->dashboardOverview();
        }

        if ($user?->usesStreamerDashboard()) {
            $data['roleMode'] = 'streamer';
            $streamerId = $user->streamer?->id ?? 0;
            $locationIds = $user->streamer?->inventoryLocations()->pluck('id') ?? collect();

            $assignedShows = Show::query()
                ->inChannelContext()
                ->whereHas('streamers', fn ($q) => $q->where('streamers.id', $streamerId));

            $nextShow = (clone $assignedShows)
                ->whereDate('show_date', '>=', today())
                ->orderBy('show_date')
                ->orderBy('start_time')
                ->first();

            $unreportedEndedShows = (clone $assignedShows)
                ->whereDate('show_date', '<=', today())
                ->whereNotIn('status', ['closed', 'cancelled'])
                ->whereDoesntHave('streamerLogEntry', fn ($q) => $q->whereNotNull('submitted_at'))
                ->tap(fn ($q) => \App\Support\ShowReportingGoLive::scope($q))
                ->count();

            $data += [
                'roleMode' => 'streamer',
                'nextShow' => $nextShow,
                'reportsDue' => $unreportedEndedShows,
                'pendingPayouts' => Payout::where('streamer_id', $streamerId)->where('status', 'approved')->count(),
                'changesRequested' => StreamerLogEntry::where('streamer_id', $streamerId)->where('status', 'changes_requested')->count(),
                'monthShowCount' => (clone $assignedShows)->whereBetween('show_date', [now()->startOfMonth(), now()->endOfMonth()])->count(),
                'monthGross' => (clone $assignedShows)->whereBetween('show_date', [now()->startOfMonth(), now()->endOfMonth()])->sum('gross_revenue'),
                'recordedPaid' => Payout::where('streamer_id', $streamerId)->where('status', 'paid')->sum('calculated_payout'),
                'approvedUnpaid' => Payout::where('streamer_id', $streamerId)->where('status', 'approved')->sum('calculated_payout'),
                'recentItemEntries' => StreamerLogItem::with(['inventoryItem', 'logEntry.show'])->whereHas('logEntry', fn ($q) => $q->where('streamer_id', $streamerId)->whereHas('show', fn ($show) => $show->inChannelContext()))->latest()->limit(5)->get(),
                'inventoryCount' => InventoryItem::whereHas('stock', fn ($q) => $q->whereIn('inventory_location_id', $locationIds)->where('quantity', '>', 0))->where('is_active', true)->count(),
                'inventoryUnits' => (float) \App\Models\InventoryStock::whereIn('inventory_location_id', $locationIds)->sum('quantity'),
                'giveawayUnits30' => (int) StreamerLogItem::where('disposition', 'giveaway')
                    ->whereHas('logEntry', fn ($q) => $q->where('streamer_id', $streamerId)->where('created_at', '>=', now()->subDays(30)))
                    ->sum('quantity'),
            ];
        } elseif (! $user?->usesStreamerDashboard() && ($user?->isFulfillment() || $user?->isFulfillmentAdmin()) && ! $user?->hasAnyRole(['admin', 'super_admin']) && ! $user?->isOwner()) {
            // Workers who cannot access the dedicated workspace must not see the
            // obsolete fallback dashboard or links that lead straight to a 403.
            if (! $user->isFulfillmentAdmin() && (! FulfillmentHome::canAccess()
                || \App\Support\NavVisibility::isHiddenForUser(FulfillmentHome::class, $user))) {
                $reason = match (true) {
                    ! \App\Support\FulfillmentAccess::moduleEnabled() => 'The Fulfillment Center is disabled.',
                    ! \App\Support\FulfillmentAccess::isMember($user) => 'Your fulfillment worker profile is not active.',
                    default => 'Your role does not currently have access to the Fulfillment Center.',
                };
                return ['roleMode' => 'fulfillment-unavailable', 'fulfillmentUnavailableReason' => $reason];
            }
            $data['roleMode'] = 'fulfillment';
            // Match the fulfillment resource's approved-report visibility gate.
            $showsQuery = \App\Filament\Resources\FulfillmentResource::getEloquentQuery()
                ->whereNotIn('shows.status', ['closed', 'cancelled']);
            if (! $user?->isFulfillmentAdmin()) {
                $showsQuery->whereHas('fulfillmentUsers', fn ($q) => $q->where('users.id', $user->id));
            }

            $showIds = (clone $showsQuery)->pluck('shows.id');
            $shipmentQuery = Shipment::whereIn('show_id', $showIds);

            $activeRuns = \Illuminate\Support\Facades\DB::table('fulfillment_runs')
                ->whereIn('show_id', $showIds)->where('status', 'packing');
            $activeRunIds = (clone $activeRuns)->pluck('id');
            $data['fulfillmentIsManager'] = (bool) $user?->isFulfillmentAdmin();
            $data['fulfillmentActiveStations'] = (clone $activeRuns)->count();
            $data['fulfillmentPendingBuyers'] = \Illuminate\Support\Facades\DB::table('fulfillment_run_buyers')
                ->whereIn('run_id', $activeRunIds)->where('status', 'waiting')->count();
            $data['fulfillmentOpenIssues'] = \Illuminate\Support\Facades\DB::table('fulfillment_flags')
                ->whereIn('show_id', $showIds)->where('status', 'open')->count();
            $data['fulfillmentRecentRuns'] = \Illuminate\Support\Facades\DB::table('fulfillment_runs as runs')
                ->join('shows', 'shows.id', '=', 'runs.show_id')
                ->join('fulfillment_stations as stations', 'stations.id', '=', 'runs.station_id')
                ->whereIn('runs.show_id', $showIds)->where('runs.status', 'packing')
                ->select('runs.show_id', 'runs.started_at', 'shows.title', 'stations.name as station_name')
                ->orderByDesc('runs.started_at')->limit(8)->get();
            $data += [
                'roleMode' => 'fulfillment',
                'showsToFulfill' => (clone $showsQuery)->where(function ($q) {
                    $q->whereHas('shipments', fn ($s) => $s->whereRaw("LOWER(COALESCE(status, '')) <> 'delivered'"))
                        ->orWhereHas('orders', fn ($o) => $o->whereNotIn('shipping_status', ['shipped', 'delivered']));
                })->count(),
                'openShipments' => (clone $shipmentQuery)->whereRaw("LOWER(COALESCE(status, '')) <> 'delivered'")->count(),
                'deliveredToday' => (clone $shipmentQuery)->whereRaw("LOWER(COALESCE(status, '')) = 'delivered'")->whereDate('updated_at', today())->count(),
                'unassignedShows' => $user?->isFulfillmentAdmin()
                    ? Show::query()->inChannelContext()->whereHas('shipments')->whereDoesntHave('fulfillmentUsers')->whereNotIn('status', ['closed', 'cancelled'])->count()
                    : 0,
            ];
        }

        return $data;
    }


    private function dashboardOverview(): array
    {
        $local = now()->timezone(auth()->user()?->timezone ?: config('app.timezone'));
        // Channel Performance covers the current month only.
        $start = $local->copy()->startOfMonth();
        $months = [['key'=>$start->format('Y-m'), 'label'=>$start->format('M')]];
        $channelId = ChannelContext::currentId();
        // Net matches Show::profitAndLoss(): settled Whatnot earnings, or Whatnot's
        // estimate until a show settles, so recent months don't read as zero.
        $data = \Illuminate\Support\Facades\Cache::remember(
            'dashboard:reference:v4:'.($channelId ?? 'all').':'.$local->toDateString(), 60,
            function () use ($start, $local, $months, $channelId) {
                $rows = Show::query()->inChannelContext()->whereNotIn('status', ['cancelled'])
                    ->whereBetween('show_date', [$start->toDateString(), $local->copy()->endOfDay()->toDateTimeString()])
                    ->selectRaw('whatnot_channel_id, SUBSTR(show_date, 1, 7) as month, COALESCE(SUM(gross_revenue),0) as gross, COALESCE(SUM(COALESCE(completed_earnings, whatnot_net, 0)),0) as net')
                    ->groupBy('whatnot_channel_id')->groupByRaw('SUBSTR(show_date, 1, 7)')->get();
                $channels = \App\Models\WhatnotChannel::whereIn('id', $rows->pluck('whatnot_channel_id')->filter()->unique())->orderBy('name')->get(['id','name']);
                $series = [];
                $colors = ['#7c3aed','#3b82f6','#ec4899','#10b981','#f59e0b'];
                foreach ($channels as $index => $channel) {
                    $byMonth = $rows->where('whatnot_channel_id', $channel->id)->keyBy('month');
                    $values = [];
                    foreach (['gross','net'] as $metric) {
                        $values[$metric] = array_map(fn ($month) => (float) ($byMonth->get($month['key'])?->getAttribute($metric) ?? 0), $months);
                    }
                    $series[] = ['name'=>$channel->name,'color'=>$colors[$index % count($colors)],'values'=>$values];
                }
                if (! $channelId && $rows->whereNull('whatnot_channel_id')->isNotEmpty()) {
                    $byMonth = $rows->whereNull('whatnot_channel_id')->keyBy('month');
                    $values = [];
                    foreach (['gross','net'] as $metric) {
                        $values[$metric] = array_map(fn ($month) => (float) ($byMonth->get($month['key'])?->getAttribute($metric) ?? 0), $months);
                    }
                    $series[] = ['name'=>'Unassigned channel','color'=>'#94a3b8','values'=>$values];
                }
                return [
                    'series'=>$series,
                    'shows_today'=>Show::query()->inChannelContext()->whereDate('show_date',$local->toDateString())->whereNotIn('status',['cancelled'])->count(),
                    'open_deliveries'=>\App\Models\Pallet::whereIn('status',['staged','receiving'])->count(),
                    'reviews'=>StreamerLogEntry::query()->inChannelContext()->where('status','streamer_reviewed')->where('approval_status','pending_approval')->whereNotNull('submitted_at')->count(),
                    'active_channels'=>\App\Models\WhatnotChannel::where('status','active')->when($channelId, fn ($q) => $q->whereKey($channelId))->count(),
                ];
            }
        );
        $today = [];
        foreach ([
            [\App\Filament\Pages\Shows::class, 'Shows today', 'shows_today'],
            [\App\Filament\Resources\PalletResource::class, 'Open deliveries', 'open_deliveries'],
            [\App\Filament\Resources\StreamerLogResource::class, 'Reports awaiting review', 'reviews'],
            [\App\Filament\Pages\Shows::class, 'Active channels', 'active_channels'],
        ] as [$page, $label, $key]) {
            if ($page::canAccess()) $today[] = ['label'=>$label,'count'=>$data[$key],'url'=>$page::getUrl()];
        }
        // Live is a minute-by-minute fact, so it is counted outside the cache above.
        // Yesterday is included: a show that started last night can still be on air past midnight.
        if (\App\Filament\Pages\Shows::canAccess()) {
            $liveNow = Show::query()->inChannelContext()->whereNotIn('status', ['cancelled'])->whereNotNull('start_time')
                ->whereDate('show_date', '>=', $local->copy()->subDay()->toDateString())->whereDate('show_date', '<=', $local->toDateString())
                ->get(['id', 'show_date', 'start_time', 'end_time', 'show_duration', 'status'])
                ->filter(fn (Show $show) => $show->isLive())->count();
            if ($liveNow > 0) array_unshift($today, ['label'=>'Live now','count'=>$liveNow,'url'=>\App\Filament\Pages\Shows::getUrl(),'live'=>true]);
        }
        return $data + [
            'today'=>$today, 'months'=>$months,
            'date'=>$local->format('M j, Y'), 'period'=>$local->format('F Y').' so far',
        ];
    }

    private function adminSummary(): array
    {
        try {
            $start = now()->subDays(29)->startOfDay();
            $shows = Show::query()->inChannelContext()
                ->whereBetween('show_date', [$start->toDateString(), now()->endOfDay()->toDateTimeString()])
                ->whereNotIn('status', ['cancelled'])
                ->selectRaw('COUNT(*) as show_count, COALESCE(SUM(gross_revenue), 0) as gross, COALESCE(SUM(whatnot_net), 0) as net')
                ->first();

            $inventory = InventoryStock::query()
                ->join('products', 'products.id', '=', 'inventory_stock.inventory_item_id')
                ->whereNull('products.deleted_at')
                ->selectRaw('COALESCE(SUM(inventory_stock.quantity * COALESCE(products.average_cost, 0)), 0) as inventory_value, COALESCE(SUM(inventory_stock.quantity), 0) as units')
                ->first();

            return [
                'shows' => (int) $shows->show_count,
                'gross' => (float) $shows->gross,
                'net' => (float) $shows->net,
                'inventory_value' => (float) $inventory->inventory_value,
                'units' => (float) $inventory->units,
                'unassigned' => Show::query()->inChannelContext()->whereDate('show_date', '>=', today())->whereDoesntHave('streamers')->whereNotIn('status', ['cancelled','closed'])->count(),
                'upcoming' => Show::query()->inChannelContext()->whereDate('show_date', '>=', today())->whereNotIn('status', ['cancelled','closed'])->orderBy('show_date')->limit(5)->get(['id','title','show_date','start_time']),
            ];
        } catch (\Throwable) {
            return ['shows'=>0,'gross'=>0,'net'=>0,'inventory_value'=>0,'units'=>0,'unassigned'=>0,'upcoming'=>collect()];
        }
    }

    private function inventoryHealth(): array
    {
        try {
            $visible = \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user());
            $stock = InventoryStock::query()
                ->when($visible !== null, fn ($q) => $q->whereIn('inventory_location_id', $visible))
                ->selectRaw('inventory_item_id, SUM(quantity) as qty')
                ->groupBy('inventory_item_id');

            $totals = InventoryItem::query()
                ->where('products.is_active', true)
                ->leftJoinSub($stock->toBase(), 'dashboard_stock', 'dashboard_stock.inventory_item_id', '=', 'products.id')
                ->when($visible !== null, fn ($q) => $q->whereNotNull('dashboard_stock.inventory_item_id'))
                ->selectRaw('COUNT(*) as total, COALESCE(SUM(CASE WHEN COALESCE(dashboard_stock.qty, 0) > 0 THEN 1 ELSE 0 END), 0) as in_stock')
                ->selectRaw('COALESCE(SUM(CASE WHEN dashboard_stock.qty > 0 AND dashboard_stock.qty <= products.reorder_level THEN 1 ELSE 0 END), 0) as low_stock')
                ->first();
            $in = (int) $totals->in_stock;
            $out = (int) $totals->total - $in;
            $low = (int) $totals->low_stock;
            return compact('in', 'low', 'out');
        } catch (\Throwable) { return ['in' => 0, 'low' => 0, 'out' => 0]; }
    }

    private function recentInventoryActivity(): array
    {
        try {
            $visible = \App\Support\InventoryVisibility::shownLocationIdsFor(auth()->user());
            $movements = InventoryMovement::query()
                ->when($visible !== null, fn ($q) => $q->where(function ($locations) use ($visible) {
                    $locations->whereIn('from_location_id', $visible)->orWhereIn('to_location_id', $visible);
                }))
                ->with('item')
                // A deleted item's history is kept but not shown here, like
                // Recent Movements: listing it reads as the delete not working.
                ->whereHas('item')
                ->latest()
                ->limit(100)
                ->get();

            return $movements
                ->groupBy(function (InventoryMovement $m): string {
                    // Rows written by the same stock operation belong together
                    // in activity UI. Keep the raw movement rows untouched for
                    // audit/history, but show the user the business quantity.
                    return implode('|', [
                        $m->inventory_item_id,
                        $m->movement_type,
                        $m->from_location_id,
                        $m->to_location_id,
                        trim((string) $m->reason),
                        $m->created_by,
                        $m->created_at?->format('Y-m-d H:i') ?? 'unknown',
                    ]);
                })
                ->map(function ($group) {
                    /** @var InventoryMovement $m */
                    $m = $group->first();
                    // Quantity is stored unsigned; the direction comes from the
                    // movement itself (before/after, or which way it moved), the
                    // same rule the Inventory Log uses. A move between two
                    // locations changes no total, so it carries no sign.
                    $transfer = $m->from_location_id && $m->to_location_id && $m->quantity_before === null;
                    return [
                        'name' => $m->item?->name ?: 'Inventory item',
                        'qty' => (float) $group->sum(fn (InventoryMovement $row) => $row->signedChange()),
                        'transfer' => (bool) $transfer,
                        'type' => ucfirst(str_replace('_', ' ', (string) $m->movement_type)),
                        'time' => $m->created_at?->diffForHumans(),
                        '_at' => $m->created_at,
                    ];
                })
                ->sortByDesc('_at')
                ->take(5)
                ->map(fn (array $row) => collect($row)->except('_at')->all())
                ->values()
                ->all();
        } catch (\Throwable) { return []; }
    }
}
