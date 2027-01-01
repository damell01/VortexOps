<?php

namespace App\Filament\Pages;

use App\Models\FulfillmentRun;
use App\Models\FulfillmentShift;
use App\Models\FulfillmentStation;
use App\Models\Show;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\FulfillmentQueue;
use App\Services\FulfillmentRunService;
use App\Support\BusinessTime;
use App\Support\FulfillmentAccess;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Fulfillment Home: the floor at a glance. Live stations, shows ready to pack,
 * today's work and issues. Managers assign shows from here; members see their
 * own shows and shift.
 */
class FulfillmentHome extends Page
{
    use \App\Filament\Concerns\ReviewsFulfillmentSignoff;

    /** The page draws its own header. */
    public function getHeading(): string { return ''; }

    protected static ?string $title = 'Fulfillment';
    protected static ?string $slug = 'fulfillment';
    protected static bool $shouldRegisterNavigation = false;

    /** Dedicated onboarding: no general-purpose Users or role editor grant. */
    public function addFulfillmentWorkerAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('addFulfillmentWorker')
            ->label('Add fulfillment worker')
            ->icon('heroicon-o-user-plus')
            ->color('gray')
            ->visible(fn () => FulfillmentAccess::canCreateWorker(auth()->user()))
            ->modalHeading('Add a fulfillment worker')
            ->modalDescription('Creates an account with only the Fulfillment role. They can see their assigned shows and the shared packing pool. Payroll business and rates are set separately by authorized payroll admins.')
            ->modalSubmitActionLabel('Create worker')
            ->schema([
                \Filament\Forms\Components\TextInput::make('name')->required()->maxLength(255),
                \Filament\Forms\Components\TextInput::make('email')->email()->required()->maxLength(255)->unique(User::class, 'email'),
                \Filament\Forms\Components\TextInput::make('password')->password()->revealable()->minLength(8)->maxLength(255)
                    ->label('Temporary password (optional)')
                    ->helperText('Leave blank to let the worker choose a password from their invite. A temporary password must be changed at first sign-in.'),
                \Filament\Forms\Components\Toggle::make('send_invite')->label('Email them an invitation')->default(true),
            ])
            ->action(function (array $data): void {
                abort_unless(static::canAccess() && FulfillmentAccess::canCreateWorker(auth()->user()), 403);
                $worker = app(\App\Services\FulfillmentWorkerAccounts::class)->create(auth()->user(), $data);

                if ($data['send_invite'] ?? true) {
                    \App\Filament\Resources\UserResource::notifyInviteResult(
                        \App\Support\AccountInvite::send($worker, auth()->user()), $worker
                    );
                } elseif (!filled($data['password'] ?? null)) {
                    Notification::make()->title('Worker created; sign-in not set up yet')
                        ->body('Send an invite from Team & Members so the worker can set a password.')->warning()->persistent()->send();
                } else {
                    Notification::make()->title('Fulfillment worker created')->success()->send();
                }
                unset($this->teamOptions);
            });
    }

    /** Ready queue: all shows, long jobs (slow-pack) or the quick ones. */
    #[\Livewire\Attributes\Url(as: 'length')]
    public string $jobs = 'all';
    public string $queueSearch = '';
    /** Show date the pool is narrowed to: '' follows the business date, 'all' shows every day. */
    #[\Livewire\Attributes\Url(as: 'day', except: '')]
    public string $poolDay = '';
    public string $poolChannel = '';
    #[\Livewire\Attributes\Locked]
    public int $poolLimit = 40;

    /** Which part of the manager's home opens first (?view=): the queue, the stations or today's summary. Tabs switch in the browser. */
    public string $section = 'queue';

    /** "Where's this package?" — buyer, order number or tracking number. */
    public string $packageSearch = '';

    /**
     * Find a package by buyer (name starts with), Whatnot order number or tracking
     * number, and say where it is: which show, which buyer letter, packed or not,
     * by whom, and its shipment status. At most 8 results, newest show first.
     */
    #[\Livewire\Attributes\Computed]
    public function packageHits(): array
    {
        abort_unless(static::canAccess(), 403);
        $visibleShows = Show::query()->inChannelContext()->select('id')
            ->when(! $this->isManager(), fn ($q) => $q->whereHas('fulfillmentUsers', fn ($users) => $users->whereKey(auth()->id())));
        $term = trim(ltrim($this->packageSearch, '@#'));
        if (mb_strlen($term) < 3) return [];
        $like = str_replace('%', '', $term); // '_' matches any one character, harmless here

        $orders = \App\Models\WhatnotShowOrder::query()
            ->select('id', 'show_id', 'whatnot_order_id', 'buyer_username', 'tracking_number', 'shipping_status', 'item_name')
            ->whereIn('show_id', $visibleShows)
            ->where(fn ($q) => $q->where('whatnot_order_id', $term)
                ->orWhere('tracking_number', 'like', $like.'%')
                ->orWhere('buyer_username', 'like', $like.'%'))
            ->orderByDesc('show_id')->limit(40)->get();

        $shipments = \App\Models\Shipment::query()
            ->select('id', 'show_id', 'whatnot_order_id', 'buyer_username', 'tracking_number', 'status', 'carrier')
            ->whereIn('show_id', $visibleShows)
            ->where(fn ($q) => $q->where('tracking_number', 'like', $like.'%')->orWhere('buyer_username', 'like', $like.'%'))
            ->orderByDesc('show_id')->limit(20)->get();

        // One row per buyer per show.
        $groups = [];
        foreach ($orders as $o) {
            $k = $o->show_id.'|'.mb_strtolower((string) $o->buyer_username);
            $groups[$k] ??= ['show_id' => $o->show_id, 'buyer' => $o->buyer_username, 'orders' => [], 'tracking' => null, 'ship_status' => null, 'items' => []];
            $groups[$k]['orders'][] = $o->whatnot_order_id;
            if ($o->item_name && count($groups[$k]['items']) < 2) $groups[$k]['items'][] = $o->item_name;
            $groups[$k]['tracking'] ??= $o->tracking_number;
            $groups[$k]['ship_status'] ??= $o->shipping_status;
        }
        foreach ($shipments as $sh) {
            $buyer = $sh->buyer_username ?? $orders->firstWhere('id', $sh->whatnot_order_id)?->buyer_username;
            $k = $sh->show_id.'|'.mb_strtolower((string) $buyer);
            $groups[$k] ??= ['show_id' => $sh->show_id, 'buyer' => $buyer, 'orders' => [], 'tracking' => null, 'ship_status' => null, 'items' => []];
            $groups[$k]['tracking'] = $sh->tracking_number ?: $groups[$k]['tracking'];
            $groups[$k]['ship_status'] = $sh->status ?: $groups[$k]['ship_status'];
        }
        uasort($groups, fn ($a, $b) => $b['show_id'] <=> $a['show_id']);
        $groups = array_slice($groups, 0, 8, true);
        if (! $groups) return [];

        $showIds = array_unique(array_column($groups, 'show_id'));
        $shows = \App\Models\Show::query()->select('id', 'title', 'show_date')->whereIn('id', $showIds)->get()->keyBy('id');
        $runs = \App\Models\FulfillmentRun::query()->select('id', 'show_id', 'status', 'station_id')->whereIn('show_id', $showIds)
            ->with('station:id,name')->get()->keyBy('show_id');
        $buyers = \App\Models\FulfillmentRunBuyer::query()->select('id', 'run_id', 'buyer_username', 'letter', 'status', 'packed_by', 'packed_at')
            ->whereIn('run_id', $runs->pluck('id'))->with('packer:id,name')->get()
            ->keyBy(fn ($b) => $b->run_id.'|'.mb_strtolower((string) $b->buyer_username));
        $tz = \App\Support\BusinessTime::zone();

        return array_values(array_map(function (array $g) use ($shows, $runs, $buyers, $tz) {
            $run = $runs->get($g['show_id']);
            $buyer = $run ? $buyers->get($run->id.'|'.mb_strtolower((string) $g['buyer'])) : null;
            [$state, $tone] = match (true) {
                ! $run => ['Not in the Fulfillment Center yet', 'idle'],
                $buyer?->status === 'packed' => ['Packed'.($buyer->packer ? ' by '.explode(' ', $buyer->packer->name)[0] : '').($buyer->packed_at ? ' · '.$buyer->packed_at->timezone($tz)->format('M j, g:i A') : ''), 'ready'],
                $buyer?->status === 'packing' => ['Being packed now'.($run->station ? ' · '.$run->station->name : ''), 'packing'],
                $buyer !== null => ['Waiting to be packed'.($run->status === 'packing' && $run->station ? ' · '.$run->station->name : ''), 'paused'],
                in_array($run->status, ['completed', 'approved'], true) => ['Show finished packing', 'ready'],
                default => ['Waiting to be packed · show not started', 'paused'],
            };
            $show = $shows->get($g['show_id']);

            return [
                'buyer' => $g['buyer'] ?: 'Unknown buyer',
                'letter' => $buyer?->letter,
                'show' => $show?->title ?? 'Show #'.$g['show_id'],
                'show_date' => $show?->show_date?->format('M j'),
                'show_id' => $g['show_id'],
                'orders' => array_values(array_unique(array_filter($g['orders']))),
                'items' => $g['items'],
                'tracking' => $g['tracking'],
                'ship_status' => $g['ship_status'] ? ucwords(str_replace('_', ' ', (string) $g['ship_status'])) : null,
                'state' => $state,
                'tone' => $tone,
            ];
        }, $groups));
    }

    public function updatedQueueSearch(): void
    {
        $this->queuePage = 1;
        unset($this->queue, $this->queueTotal, $this->queueApproved);
    }

    public function updatedJobs(): void
    {
        if (! in_array($this->jobs, ['all', 'slow', 'quick'], true)) $this->jobs = 'all';
        $this->queuePage = 1;
        unset($this->queue, $this->queueTotal);
    }

    /** The ready queue shows a page at a time, never one long list. */
    public const QUEUE_PER_PAGE = 5;

    public int $queuePage = 1;

    public function queuePageCount(): int
    {
        return max(1, (int) ceil($this->queueTotal / self::QUEUE_PER_PAGE));
    }

    /** How many shows are in the queue (for the current filter). */
    #[Computed]
    public function queueTotal(): int
    {
        return app(FulfillmentQueue::class)->queueQuery(auth()->user(), $this->jobs, $this->queueSearch)->count();
    }

    /** @deprecated the page is already sliced in the database */
    public function queueSlice(): \Illuminate\Support\Collection
    {
        return $this->queue;
    }

    /** Managers: shows streamed before this date drop out of Ready to pack (blank clears it). */
    public function savePackFrom(?string $date): void
    {
        abort_unless($this->isManager(), 403);
        $date = trim((string) $date);
        if ($date !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return;
        \App\Models\Setting::set('fulfillment_pack_from', $date !== '' ? $date : null);
        \App\Support\FulfillmentPulse::bump();
        $this->queuePage = 1;
        unset($this->queue, $this->queueTotal, $this->stats, $this->needsYou);
        \Filament\Notifications\Notification::make()->title($date !== '' ? 'Ready to pack now starts with shows from '.\Illuminate\Support\Carbon::parse($date)->format('M j, Y') : 'Ready to pack shows the last '.FulfillmentQueue::WINDOW_DAYS.' days')->success()->send();
    }

    public function setQueuePage(int $page): void
    {
        $this->queuePage = max(1, min($page, $this->queuePageCount()));
        unset($this->queue);
    }

    public static function canAccess(): bool
    {
        return FulfillmentAccess::moduleEnabled() && FulfillmentAccess::isMember(auth()->user());
    }

    #[\Livewire\Attributes\Url(as: 'packing')]
    public string $poolTab = 'ready';
    public array $poolAssignees = [];
    public array $poolIssues = [];
    public array $scheduledAssignees = [];

    /** Blank follows today's business date. Explicit selections are shareable via the URL. */
    #[\Livewire\Attributes\Url(as: 'scheduleDate', except: '')]
    public string $scheduleDate = '';
    #[\Livewire\Attributes\Url(as: 'scheduleView', except: 'day')]
    public string $scheduleView = 'day';
    public string $scheduleCoverage = 'all';
    public string $scheduleChannel = 'all';

    private function validScheduleDate(string $date): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    #[Computed]
    public function scheduleAnchor(): \Carbon\CarbonInterface
    {
        return $this->validScheduleDate($this->scheduleDate)
            ? \Carbon\Carbon::createFromFormat('!Y-m-d', $this->scheduleDate, BusinessTime::zone())
            : BusinessTime::local()->startOfDay();
    }

    #[Computed]
    public function scheduleStart(): \Carbon\CarbonInterface
    {
        $anchor = $this->scheduleAnchor->copy();

        return $this->scheduleView === 'day' ? $anchor : $anchor->startOfWeek(\Carbon\CarbonInterface::MONDAY);
    }

    #[Computed]
    public function scheduleEnd(): \Carbon\CarbonInterface
    {
        return $this->scheduleStart->copy()->addDays($this->scheduleView === 'day' ? 0 : 6);
    }

    /** Workers only see My Shows and Ready to Pack; the show calendar and the rest are the managers'. */
    public const WORKER_TABS = ['mine' => 'My Shows', 'ready' => 'Ready to Pack'];

    /** The calendar is a manager tool. Workers are refused here, not only shown fewer links. */
    private function authorizeSchedule(): void
    {
        abort_unless(static::canAccess() && $this->isManager(), 403);
    }

    public function goToScheduleDate(string $date): void
    {
        $this->authorizeSchedule();
        if ($date !== '' && ! $this->validScheduleDate($date)) {
            return;
        }
        $this->scheduleDate = $date;
        $this->scheduleChannel = 'all';
        unset($this->scheduleAnchor, $this->scheduleStart, $this->scheduleEnd, $this->scheduleShows, $this->scheduleChannels);
    }

    public function moveScheduleDay(int $direction): void
    {
        $this->authorizeSchedule();
        $this->goToScheduleDate($this->scheduleAnchor->copy()->addDays($direction <=> 0)->toDateString());
    }

    public function moveScheduleWeek(int $direction): void
    {
        $this->authorizeSchedule();
        $this->goToScheduleDate($this->scheduleAnchor->copy()->addWeeks($direction <=> 0)->toDateString());
    }

    public function resetScheduleWeek(): void
    {
        $this->goToScheduleDate('');
    }

    public function setScheduleView(string $view): void
    {
        $this->authorizeSchedule();
        abort_unless(in_array($view, ['day', 'week', 'agenda'], true), 422);
        $this->scheduleView = $view;
        $this->scheduleChannel = 'all';
        unset($this->scheduleStart, $this->scheduleEnd, $this->scheduleShows, $this->scheduleChannels);
    }

    public function setScheduleCoverage(string $coverage): void
    {
        abort_unless($this->isManager() && in_array($coverage, ['all', 'assigned', 'unassigned'], true), 403);
        $this->scheduleCoverage = $coverage;
        unset($this->scheduleShows);
    }

    #[Computed]
    public function scheduleChannels(): array
    {
        $this->authorizeSchedule();
        $start = $this->scheduleStart;
        return Show::query()->inChannelContext()->where('is_operational', true)
            ->where('status', '!=', 'cancelled')->whereNotNull('whatnot_channel_id')
            ->whereDate('show_date', '>=', $start->toDateString())
            ->whereDate('show_date', '<=', $this->scheduleEnd->toDateString())
            ->when(!$this->isManager(), fn ($q) => $q->whereHas('fulfillmentUsers', fn ($p) => $p->where('users.id', auth()->id())))
            ->select('whatnot_channel_id')->distinct()->with('channel:id,name')->get()
            ->filter(fn ($show) => $show->channel)->pluck('channel.name', 'whatnot_channel_id')->sort()->all();
    }

    #[Computed]
    public function scheduleShows(): \Illuminate\Support\Collection
    {
        $this->authorizeSchedule();
        $manager = $this->isManager();
        $start = $this->scheduleStart;
        return Show::query()->inChannelContext()->where('is_operational', true)
            ->where('status', '!=', 'cancelled')
            ->whereDate('show_date', '>=', $start->toDateString())
            ->whereDate('show_date', '<=', $this->scheduleEnd->toDateString())
            ->when(!$manager, fn ($q) => $q->whereHas('fulfillmentUsers', fn ($p) => $p->where('users.id', auth()->id())))
            ->when(ctype_digit($this->scheduleChannel), fn ($q) => $q->where('whatnot_channel_id', (int) $this->scheduleChannel))
            ->when($manager && $this->scheduleCoverage === 'assigned', fn ($q) => $q->whereHas('fulfillmentUsers'))
            ->when($manager && $this->scheduleCoverage === 'unassigned', fn ($q) => $q->whereDoesntHave('fulfillmentUsers'))
            ->when(in_array($this->jobs, ['slow', 'quick'], true), fn ($q) => $q->where('is_slow_pack', $this->jobs === 'slow'))
            ->when(trim($this->queueSearch) !== '', function ($q) {
                $term = '%'.mb_substr(trim($this->queueSearch), 0, 120).'%';
                $q->where(fn ($matches) => $matches->where('title', 'like', $term)
                    ->orWhereHas('streamers', fn ($streamer) => $streamer->where('name', 'like', $term))
                    ->orWhereHas('channel', fn ($channel) => $channel->where('name', 'like', $term)));
            })
            ->with(['channel:id,name', 'streamers:id,name', 'fulfillmentUsers:id,name', 'fulfillmentRuns:id,show_id,status'])
            ->orderBy('show_date')->orderBy('start_time')->orderBy('id')->get();
    }

    /** The calendar accepts a reservation for future shows or assigns an existing ready run. */
    public function assignCalendarShow(int $showId, ?int $workerId = null): void
    {
        abort_unless($this->isManager(), 403);
        $this->poolAction(function () use ($showId, $workerId) {
            $show = Show::query()->inChannelContext()->where('is_operational', true)
                ->where('status', '!=', 'cancelled')->findOrFail($showId);
            $run = $show->fulfillmentRuns()->where('status', '!=', FulfillmentRun::CANCELLED)
                ->latest('id')->first();
            $service = app(FulfillmentRunService::class);
            if ($run) {
                abort_unless($run->status === FulfillmentRun::READY, 422, 'This show is no longer ready for assignment.');
                $service->assign($show, $workerId === null ? [] : [$workerId], auth()->user(), null, true);
            } else {
                $service->reserveShow($show, $workerId, auth()->user());
            }
            unset($this->scheduledAssignees[$showId]);
        }, $workerId === null ? 'Assignment removed' : 'Show assigned');
        unset($this->scheduleShows, $this->upcomingAssignments, $this->scheduleChannels);
    }

    public function saveCalendarAssignment(int $showId): void
    {
        abort_unless($this->isManager(), 403);
        $this->validate(["scheduledAssignees.$showId" => 'required|integer|exists:users,id']);
        $this->assignCalendarShow($showId, (int) $this->scheduledAssignees[$showId]);
    }

    public function getView(): string
    {
        // One simple screen for packing. The manager's show calendar keeps its own view.
        if (! $this->isManager()) return 'filament.pages.fulfillment-worker';

        return $this->poolTab === 'upcoming'
            ? 'filament.pages.fulfillment-pool'
            : 'filament.pages.fulfillment-simple';
    }

    /** Runs for operational shows in the selected channel. */
    private function simpleRunQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return FulfillmentRun::query()
            ->with(['show:id,title,show_date,start_time,end_time,whatnot_channel_id,is_slow_pack', 'show.channel:id,name', 'show.streamers:id,name', 'show.fulfillmentUsers:id,name'])
            ->withCount(['flags as open_flags_count' => fn ($q) => $q->where('status', 'open')])
            ->whereHas('show', fn ($q) => $q->where('is_operational', true)->where('status', '!=', 'cancelled')
                ->when(\App\Support\ChannelContext::isScoped(), fn ($q) => $q->where('whatnot_channel_id', \App\Support\ChannelContext::currentId()))
                ->when(in_array($this->jobs, ['slow', 'quick'], true), fn ($q) => $q->where('is_slow_pack', $this->jobs === 'slow'))
            );
    }

    /** Shows someone has taken and not finished: a worker's own, or everyone's for a manager. */
    #[Computed]
    public function takenShows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);
        $me = auth()->id();

        return $this->simpleRunQuery()->whereIn('status', FulfillmentRun::OPEN)
            ->whereHas('show.fulfillmentUsers', fn ($q) => $q->when(! $this->isManager(), fn ($q) => $q->where('users.id', $me)))
            ->get()
            // Your own first, then what is being packed, then the rest.
            ->sortBy(fn (FulfillmentRun $run) => [
                $run->show?->fulfillmentUsers->contains('id', $me) ? 0 : 1,
                $run->status === FulfillmentRun::READY ? 1 : 0,
                -($run->started_at?->timestamp ?? 0),
            ])->values();
    }

    /** The pool: ended shows nobody has taken yet, oldest first. */
    #[Computed]
    public function poolShows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);

        $day = $this->selectedPoolDay();

        return $this->poolQuery()
            ->when($day !== 'all', fn ($q) => $q->whereHas('show', fn ($show) => $show->whereDate('show_date', $day)))
            ->oldest('ready_at')->orderBy('id')->limit(max(40, $this->poolLimit))->get();
    }

    /** Ready, nobody's, and inside the packing window (or already started once). */
    private function poolQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->simpleRunQuery()->whereHas('show', fn ($q) => $this->filterOpenShows($q))
            ->where('fulfillment_runs.status', FulfillmentRun::READY)->whereDoesntHave('show.fulfillmentUsers')
            ->where(fn ($ready) => $ready->whereNotNull('fulfillment_runs.started_at')
                ->orWhereHas('show', fn ($show) => $show->whereDate('show_date', '>=', FulfillmentQueue::earliestShowDate())));
    }

    public function loadMorePool(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->poolLimit += 40;
        unset($this->poolShows);
    }

    #[Computed]
    public function packingChannels(): array
    {
        abort_unless(static::canAccess(), 403);
        return \App\Models\WhatnotChannel::query()
            ->when(\App\Support\ChannelContext::isScoped(), fn ($q) => $q->whereKey(\App\Support\ChannelContext::currentId()))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    private function filterOpenShows($query)
    {
        $term = '%'.mb_substr(trim($this->queueSearch), 0, 120).'%';
        return $query->when(ctype_digit($this->poolChannel), fn ($q) => $q->where('whatnot_channel_id', (int) $this->poolChannel))
            ->when($term !== '%%', fn ($q) => $q->where(fn ($match) => $match->where('title', 'like', $term)
                ->orWhereHas('streamers', fn ($hosts) => $hosts->where('name', 'like', $term))));
    }

    #[Computed]
    public function scheduledPool(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);
        $now = BusinessTime::local();
        return $this->filterOpenShows(Show::query()->inChannelContext())
            ->where('is_operational', true)->where('status', '!=', 'cancelled')
            ->whereNull('fulfillment_ended_at')->whereDoesntHave('fulfillmentRuns')
            ->whereDoesntHave('fulfillmentUsers')->whereDate('show_date', '>=', $now->copy()->subDay()->toDateString())
            ->with(['channel:id,name', 'streamers:id,name'])->withCount('shipments')->orderBy('show_date')->orderBy('start_time')
            ->get()->filter(fn ($show) => in_array($show->scheduleStateAt($now), ['upcoming', 'live'], true));
    }

    #[Computed]
    public function poolDays(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);
        $counts = $this->poolQuery()->setEagerLoads([])->join('shows', 'shows.id', '=', 'fulfillment_runs.show_id')
            ->select([])->selectRaw('DATE(shows.show_date) as day, count(*) as total')->groupByRaw('DATE(shows.show_date)')
            ->toBase()->pluck('total', 'day');
        foreach ($this->scheduledPool as $show) {
            $date = $show->show_date->toDateString();
            $counts[$date] = ($counts[$date] ?? 0) + 1;
        }
        return $counts->sortKeys();
    }

    public function selectedPoolDay(): string
    {
        if ($this->poolDay === 'all') return 'all';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $this->poolDay, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return $this->poolDay;

        return BusinessTime::local()->toDateString();
    }

    public function claimScheduledShow(int $showId, bool $release = false): void
    {
        $this->poolAction(fn () => app(FulfillmentRunService::class)->claimScheduled($showId, auth()->user(), $release),
            $release ? 'Assignment released' : 'Show reserved. We’ll notify you when it’s ready.');
    }

    public function selectPoolDay(string $day): void
    {
        abort_unless(static::canAccess(), 403);
        $this->poolDay = $day === 'all' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : '';
        $this->poolLimit = 40;
        unset($this->poolShows);
    }

    /** Arrow buttons: the previous or next day that has shows. */
    public function stepPoolDay(int $direction): void
    {
        abort_unless(static::canAccess(), 403);
        $days = $this->poolDays->keys()->push(BusinessTime::local()->toDateString())->unique()->sort()->values();
        if ($days->isEmpty()) {
            return;
        }
        $current = $this->selectedPoolDay();
        $index = $current === 'all' ? ($direction > 0 ? -1 : $days->count()) : $days->search($current);
        $next = $days->get($index + ($direction > 0 ? 1 : -1));
        if ($next !== null) {
            $this->selectPoolDay($next);
        }
    }

    /** A worker's last few finished shows, so they can see it went through. */
    #[Computed]
    public function recentlyPacked(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);

        return FulfillmentRun::query()->with('show:id,title,show_date')
            ->whereIn('status', [FulfillmentRun::COMPLETED, FulfillmentRun::APPROVED])
            ->whereHas('packers', fn ($p) => $p->where('users.id', auth()->id()))
            ->where('finished_at', '>=', now()->subDays(7))
            ->latest('finished_at')->limit(4)->get();
    }

    #[Computed]
    public function poolRows(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);
        $me = auth()->id();
        $manager = $this->isManager();
        $query = FulfillmentRun::query()->with(['show.channel:id,name','show.streamers:id,name','show.fulfillmentUsers:id,name','packers:id,name'])
            ->withCount(['flags as open_flags_count'=>fn ($q)=>$q->where('status','open')])
            ->whereHas('show', fn ($q)=>$q->where('is_operational',true)->where('status','!=','cancelled')
                ->when(in_array($this->jobs,['slow','quick'],true),fn($q)=>$q->where('is_slow_pack',$this->jobs==='slow'))
                ->when(\App\Support\ChannelContext::isScoped(),fn ($q)=>$q->where('whatnot_channel_id',\App\Support\ChannelContext::currentId()))
                ->when(trim($this->queueSearch)!=='',fn ($q)=>$q->where('title','like','%'.mb_substr(trim($this->queueSearch),0,120).'%')));
        if ($this->poolTab === 'completed') {
            $query->whereIn('status',[FulfillmentRun::COMPLETED,FulfillmentRun::APPROVED])
                ->when(!$manager,fn ($q)=>$q->whereHas('packers',fn ($p)=>$p->where('users.id',$me)))->latest('finished_at');
        } elseif ($this->poolTab === 'mine') {
            $query->whereIn('status',FulfillmentRun::OPEN)->whereHas('show.fulfillmentUsers',fn ($q)=>$q->when(!$manager,fn ($q)=>$q->where('users.id',$me)))->latest('started_at');
        } elseif ($this->poolTab === 'issues' && $manager) {
            $query->whereHas('flags',fn ($q)=>$q->where('status','open'))->latest('updated_at');
        } else {
            $query->where('status',FulfillmentRun::READY)->whereDoesntHave('show.fulfillmentUsers')
                // Hide old, never-started jobs but retain returned packing history.
                ->where(fn ($ready) => $ready->whereNotNull('started_at')
                    ->orWhereHas('show', fn ($show) => $show->whereDate('show_date', '>=', FulfillmentQueue::earliestShowDate())))
                ->oldest('ready_at');
        }
        return $query->limit(150)->get();
    }

    #[Computed]
    public function upcomingAssignments(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(),403);
        return Show::query()->inChannelContext()->where('is_operational',true)
            ->where('status', '!=', 'cancelled')->whereDoesntHave('fulfillmentRuns')
            ->whereDate('show_date', '>=', FulfillmentQueue::earliestShowDate())
            ->whereHas('fulfillmentUsers', fn ($q) => $q->when(! $this->isManager(), fn ($p) => $p->where('users.id', auth()->id())))
            ->with(['channel:id,name','streamers:id,name','fulfillmentUsers:id,name'])->withCount('shipments')
            ->orderBy('show_date')->orderBy('start_time')->get();
    }

    public function selectPoolTab(string $tab): void
    {
        abort_unless(static::canAccess() && array_key_exists($tab, $this->poolTabs()), 403);
        $this->poolTab=$tab;
    }

    /** The tabs this person gets. Workers: My Shows and Ready to Pack, nothing else. */
    public function poolTabs(): array
    {
        if (! $this->isManager()) return self::WORKER_TABS;

        return ['ready' => 'Ready to Pack', 'mine' => 'Assigned Shows', 'upcoming' => 'Show Schedule', 'completed' => 'Completed', 'issues' => 'Open Issues'];
    }

    public function claimPoolRun(int $id): void
    {
        $this->poolAction(function () use ($id) {
            $run=$this->scopedPoolRun($id);
            abort_unless($run->status===FulfillmentRun::READY && $run->show->is_operational && $run->show->status!=='cancelled',422);
            abort_if(\App\Support\ChannelContext::isScoped() && (int)$run->show->whatnot_channel_id !== (int)\App\Support\ChannelContext::currentId(),403);
            app(FulfillmentRunService::class)->claimReadyRun($run->id,auth()->user());
            $this->poolTab='mine';
        }, 'Show assigned to you');
    }

    public function startPoolRun(int $id): void
    {
        $this->poolAction(function () use ($id) {
            $run = $this->scopedPoolRun($id);
            abort_unless($run->status === FulfillmentRun::READY, 422);
            abort_unless($run->show->fulfillmentUsers()->exists()
                && FulfillmentAccess::canWorkRun(auth()->user(), $run->id), 403);
            app(FulfillmentRunService::class)->start($run->show, null, auth()->user());
            $this->poolTab = 'mine';
        }, 'Packing started');
    }

    public function assignScheduledShow(int $showId, ?int $workerId = null): void
    {
        abort_unless($this->isManager(), 403);
        $this->poolAction(function () use ($showId, $workerId) {
            $show = Show::query()->inChannelContext()->findOrFail($showId);
            app(FulfillmentRunService::class)->reserveShow($show, $workerId, auth()->user());
            unset($this->upcomingAssignments, $this->scheduleShows);
        }, $workerId ? 'Show assigned' : 'Assignment removed');
    }

    public function saveScheduledAssignment(int $showId): void
    {
        abort_unless($this->isManager(), 403);
        $this->validate(["scheduledAssignees.$showId" => 'required|integer|exists:users,id']);
        $this->assignScheduledShow($showId, (int) $this->scheduledAssignees[$showId]);
    }

    private function scopedPoolRun(int $id): FulfillmentRun
    {
        abort_unless(static::canAccess(),403);
        return FulfillmentRun::query()->with('show')->whereHas('show',fn ($q)=>$q
            ->where('is_operational',true)->where('status','!=','cancelled')
            ->when(\App\Support\ChannelContext::isScoped(),fn ($q)=>$q->where('whatnot_channel_id',\App\Support\ChannelContext::currentId())))
            ->findOrFail($id);
    }

    public function finishPoolRun(int $id): void
    {
        $this->poolAction(fn ()=>app(FulfillmentRunService::class)->confirmDone($this->scopedPoolRun($id)->id,auth()->user()),'Packing completed');
    }

    public function releasePoolRun(int $id): void
    {
        $this->poolAction(fn ()=>app(FulfillmentRunService::class)->returnToPool($this->scopedPoolRun($id)->id,auth()->user()),'Show returned to pool');
    }

    public function assignPoolRun(int $id): void
    {
        abort_unless($this->isManager(),403);
        $this->validate(["poolAssignees.$id"=>'required|integer|exists:users,id']);
        $this->poolAction(function () use ($id) {
            $run=$this->scopedPoolRun($id);
            abort_unless($run->status===FulfillmentRun::READY,422);
            app(FulfillmentRunService::class)->assign($run->show,[(int)$this->poolAssignees[$id]],auth()->user(),null,true);
        },'Show assigned');
    }

    public function flagPoolRun(int $id): void
    {
        $this->validate(["poolIssues.$id"=>'required|string|max:2000']);
        $this->poolAction(function () use ($id) {
            $run=$this->scopedPoolRun($id);
            app(\App\Services\FulfillmentFlagService::class)->report(auth()->user(),$run->show_id,'other',$this->poolIssues[$id],$id);
            unset($this->poolIssues[$id]);
        },'Issue flagged');
    }

    private function poolAction(callable $action,string $message): void
    {
        abort_unless(static::canAccess(),403);
        try {
            $action();
            Notification::make()->title($message)->success()->send();
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Unable to update show')->danger()->send();
        }
        unset($this->scheduledPool, $this->upcomingAssignments, $this->poolRows, $this->myWork, $this->stats, $this->needsYou, $this->takenShows, $this->poolShows, $this->poolDays, $this->recentlyPacked, $this->signoffQueue);
    }

    public function getTitle(): string
    {
        return 'Fulfillment';
    }

    public function mount(): void
    {
        $view = (string) request()->query('view', 'queue');
        $this->section = in_array($view, ['queue', 'stations', 'today'], true) ? $view : 'queue';

        if (! in_array($this->scheduleView, ['day', 'week', 'agenda'], true)) {
            $this->scheduleView = 'day';
        }
        if ($this->scheduleDate !== '' && ! $this->validScheduleDate($this->scheduleDate)) {
            $this->scheduleDate = '';
        }

        // An old link (?packing=upcoming, the Team Schedule redirect) opens a
        // worker's own shows: the calendar and the other tabs are for managers.
        if (! array_key_exists($this->poolTab, $this->poolTabs())) {
            $this->poolTab = $this->isManager() ? 'ready' : 'mine';
        }

        // The scheduler syncs every ten minutes; between runs, the first visit
        // in a couple of minutes picks up newly ready shows. Never on every load.
        if (\Illuminate\Support\Facades\Cache::add('fulfillment:home-sync', 1, 120)) {
            app(FulfillmentQueue::class)->sync();
        }

    }

    public function isManager(): bool
    {
        return FulfillmentAccess::isManager(auth()->user());
    }

    #[Computed]
    public function stations(): \Illuminate\Support\Collection
    {
        $stations = FulfillmentStation::query()->where('active', true)->orderBy('sort')->orderBy('id')->get();
        $runs = FulfillmentRun::query()
            ->where(fn ($q) => $q->whereIn('station_occupied_id', $stations->pluck('id'))
                ->orWhere(fn ($ready) => $ready->where('status', FulfillmentRun::READY)->whereIn('station_id', $stations->pluck('id'))))
            ->with(['show:id,title,show_date,start_time,end_time,whatnot_channel_id,cover_image_url', 'show.channel:id,name', 'show.streamers:id,name', 'packers:id,name', 'show.fulfillmentUsers:id,name'])
            ->withCount(['flags as open_flags_count' => fn ($q) => $q->where('status', 'open')])
            ->get();

        $runs->load('currentBuyer:id,letter,buyer_username');
        $buyers = $runs->isEmpty() ? collect() : DB::table('fulfillment_run_buyers')->whereIn('run_id', $runs->pluck('id'))
            ->orderBy('run_id')->orderByRaw('LENGTH(letter)')->orderBy('letter')
            ->get(['id', 'run_id', 'letter', 'buyer_username', 'status'])->groupBy('run_id');

        // Index runs once instead of scanning every run for every station.
        // Preserve the existing preference for occupied stations over ready runs.
        $occupied = $runs->filter(fn ($r) => $r->station_occupied_id !== null)->groupBy('station_occupied_id');
        $ready = $runs->filter(fn ($r) => $r->status === FulfillmentRun::READY)->groupBy('station_id');

        return $stations->map(function (FulfillmentStation $station) use ($occupied, $ready, $buyers) {
            $run = $occupied->get($station->id)?->first()
                ?? $ready->get($station->id)?->first();
            // The next buyer still waiting after the current one: what the packer picks up next.
            $next = null;
            if ($run && $run->isOnStation()) {
                $list = $buyers->get($run->id, collect())->values();
                $at = $run->current_buyer_id ? $list->search(fn ($b) => (int) $b->id === (int) $run->current_buyer_id) : -1;
                $next = $list->slice($at === false ? 0 : $at + 1)->first(fn ($b) => $b->status === 'waiting');
            }

            return ['station' => $station, 'run' => $run, 'state' => $this->stationState($run), 'next' => $next,
                'current' => $run?->isOnStation() ? $run->currentBuyer : null];
        });
    }

    /** Today's packing moments for the activity feed. */
    #[Computed]
    public function activity(): \Illuminate\Support\Collection
    {
        return \App\Models\FulfillmentEvent::query()
            ->whereIn('type', ['buyer_packed', 'item_verified', 'issue_flagged', 'issue_resolved', 'started', 'finished', 'paused', 'approved'])
            ->where('created_at', '>=', now()->subDay())
            ->with(['station:id,name', 'user:id,name'])
            ->latest('id')->limit(5)->get();
    }

    /**
     * A packer's own work: the run they are on (packing first, then paused,
     * then ready), the rest waiting for them, and today's numbers.
     *
     * @return array{current: ?FulfillmentRun, next: \Illuminate\Support\Collection, mine_today: int, team_today: int, buyer: ?object, flags: int}
     */
    #[Computed]
    public function myWork(): array
    {
        $me = auth()->id();
        $ids = DB::table('fulfillment_runs')->join('show_fulfillment_user', 'show_fulfillment_user.show_id', '=', 'fulfillment_runs.show_id')
            ->where('show_fulfillment_user.user_id', $me)->pluck('fulfillment_runs.id')->unique()->all();
        $runs = $ids ? FulfillmentRun::query()->whereIn('id', $ids)->whereIn('status', FulfillmentRun::OPEN)
            ->with(['show:id,title,show_date,start_time,end_time,whatnot_channel_id,cover_image_url', 'show.channel:id,name', 'station:id,name', 'currentBuyer:id,letter,buyer_username'])
            ->get() : collect();
        $rank = [FulfillmentRun::PACKING => 0, FulfillmentRun::PAUSED => 1, FulfillmentRun::READY => 2];
        $runs = $runs->sortBy(fn ($r) => sprintf('%d-%s', $rank[$r->status] ?? 9, $r->show?->show_date?->format('Ymd') ?? '99999999'))->values();
        $current = $runs->first();
        if ($current) {
            $counts = DB::table('fulfillment_run_packages')->where('run_id', $current->id)
                ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'packed' THEN 1 ELSE 0 END) as packed")->first();
            $current->setAttribute('pkg_total', (int) ($counts->total ?? 0));
            $current->setAttribute('pkg_packed', (int) ($counts->packed ?? 0));
        }
        $buyer = $current ? ($current->currentBuyer ?? DB::table('fulfillment_run_buyers')->where('run_id', $current->id)->where('status', 'waiting')
            ->orderByRaw('LENGTH(letter)')->orderBy('letter')->first(['id', 'letter', 'buyer_username'])) : null;
        $today = BusinessTime::local()->startOfDay()->utc();

        return [
            'current' => $current,
            'next' => $runs->slice(1)->take(4)->values(),
            'buyer' => $buyer,
            'mine_today' => DB::table('fulfillment_run_packages')->where('packed_by', $me)->where('status', 'packed')->where('packed_at', '>=', $today)->count(),
            'team_today' => DB::table('fulfillment_run_packages')->where('status', 'packed')->where('packed_at', '>=', $today)->count(),
            'flags' => DB::table('fulfillment_flags')->where('reported_by', $me)->where('status', 'open')->count(),
        ];
    }

    /**
     * What needs the manager now, most urgent first: sign-offs waiting,
     * open issues, ready shows with no station or packer, and stations
     * paused a long time. Each item carries its one-click action.
     *
     * @return list<array{tone:string, icon:string, title:string, sub:string, action:string, kind:string, value:mixed}>
     */
    #[Computed]
    public function needsYou(): array
    {
        if (! $this->isManager()) return [];
        $tz = BusinessTime::zone();
        $out = [];
        foreach ($this->signoffQueue->take(3) as $r) {
            $out[] = ['tone' => 'ok', 'icon' => 'heroicon-o-check-badge', 'title' => 'Sign off: '.($r->show?->title ?? 'Show'),
                'sub' => trim('Finished'.' · '.((int) $r->completed_packages).' packages'.($r->open_flags_count ? ' · '.$r->open_flags_count.' open '.str('issue')->plural($r->open_flags_count) : '')),
                'action' => 'Review', 'kind' => 'signoff', 'value' => $r->id];
        }
        foreach (\App\Models\FulfillmentFlag::query()->with(['show:id,title', 'buyer:id,letter,buyer_username'])->where('status', 'open')->latest()->limit(3)->get() as $f) {
            $out[] = ['tone' => 'bad', 'icon' => 'heroicon-o-exclamation-triangle', 'title' => str((string) $f->type)->replace('_', ' ')->ucfirst().($f->buyer ? ' · '.$f->buyer->buyer_username : ''),
                'sub' => ($f->show?->title ?? 'Show').' · '.$f->created_at?->diffForHumans(short: true),
                'action' => 'Resolve', 'kind' => 'link', 'value' => FulfillmentActivity::getUrl(['tab' => 'issues'])];
        }
        $stalled = FulfillmentRun::query()->where('status', FulfillmentRun::PAUSED)->where('paused_at', '<', now()->subMinutes(20))
            ->with(['show:id,title', 'packers:id,name'])->orderBy('paused_at')->limit(2)->get();
        foreach ($stalled as $r) {
            $out[] = ['tone' => 'warn', 'icon' => 'heroicon-o-pause-circle', 'title' => ($r->show?->title ?? 'A show').' paused '.(int) $r->paused_at->diffInMinutes(now()).' min',
                'sub' => trim($r->packers->pluck('name')->join(', ').' · '.FulfillmentRun::pauseReasonLabel($r->pause_reason), ' ·'),
                'action' => 'Open', 'kind' => 'link', 'value' => FulfillmentStationBoard::getUrl(['run' => $r->id])];
        }

        return $out;
    }

    /** Packages per hour and the time left at that pace, for a station's run. */
    public function pace(?FulfillmentRun $run): ?array
    {
        if (! $run || ! $run->isOnStation() || ! $run->started_at) return null;
        $secs = $run->activeSeconds();
        $done = (int) $run->completed_packages;
        if ($secs < 300 || $done < 1) return null;
        $rate = $done / ($secs / 3600);
        $left = $run->expected_packages !== null ? max(0, $run->expected_packages - $done) : null;
        $mins = $left !== null && $rate > 0 ? (int) round($left / $rate * 60) : null;

        return ['rate' => (int) round($rate), 'eta' => $mins === null ? null : ($mins >= 60 ? intdiv($mins, 60).'h '.($mins % 60).'m' : $mins.'m')];
    }

    public function stationState(?FulfillmentRun $run): string
    {
        if (! $run) return 'idle';
        if ($run->isOnStation() && ($run->open_flags_count ?? 0) > 0) return 'hold';
        return $run->status;
    }

    /** The current page of the ready queue (paged in the database). */
    #[Computed]
    public function queue(): \Illuminate\Support\Collection
    {
        $this->queuePage = max(1, min($this->queuePage, $this->queuePageCount()));

        return app(FulfillmentQueue::class)->queuePage(auth()->user(), $this->jobs, $this->queuePage, self::QUEUE_PER_PAGE, $this->queueSearch);
    }

    /** Shows on this page whose streamer report is approved (one query, not one per row). */
    #[Computed]
    public function queueApproved(): array
    {
        return FulfillmentQueue::approvedReportShowIds($this->queue->pluck('show_id')->map(fn ($id) => (int) $id)->all());
    }

    #[Computed]
    public function stats(): array
    {
        // Aggregate in SQL rather than hydrating every open run on each dashboard poll.
        $open = FulfillmentRun::query()->whereIn('status', FulfillmentRun::OPEN)
            ->whereIn('show_id', \App\Models\Show::query()->select('id')->whereDate('show_date', '>=', FulfillmentQueue::earliestShowDate()))
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS ready_count', [FulfillmentRun::READY])
            ->selectRaw('COALESCE(SUM(expected_packages), 0) AS expected_count')
            ->selectRaw('SUM(CASE WHEN expected_packages IS NULL THEN 1 ELSE 0 END) AS unknown_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN expected_packages IS NOT NULL THEN completed_packages ELSE 0 END), 0) AS completed_count')
            ->first();
        $todayStart = BusinessTime::local()->startOfDay()->utc();
        $packedToday = DB::table('fulfillment_run_packages')->where('status', 'packed')->where('packed_at', '>=', $todayStart)->count();
        $buyersToday = DB::table('fulfillment_run_buyers')->where('status', 'packed')->where('packed_at', '>=', $todayStart)->count();
        $team = User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', ['fulfillment', 'fulfillment_admin']))->pluck('id');

        return [
            'packing_active' => FulfillmentRun::query()->where('status', FulfillmentRun::PACKING)->count(),
            'stations_active' => FulfillmentRun::query()->whereNotNull('station_occupied_id')->count(),
            'stations_total' => FulfillmentStation::query()->where('active', true)->count(),
            'ready' => (int) ($open->ready_count ?? 0),
            'expected' => (int) ($open->expected_count ?? 0),
            'expected_unknown' => (int) ($open->unknown_count ?? 0),
            'completed_today' => $packedToday,
            'buyers_today' => $buyersToday,
            'remaining' => max(0, (int) ($open->expected_count ?? 0) - (int) ($open->completed_count ?? 0)),
            'issues' => DB::table('fulfillment_flags')->where('status', 'open')->count(),
            'working' => TimeEntry::query()->whereIn('user_id', $team)->whereNull('clocked_out_at')->count(),
        ] + $this->shipping();
    }

    /**
     * In transit / delivered over the last 30 days, grouped the same way as
     * Shipment Tracking. Thirty days of shipments move slowly, so the figure
     * is cached for two minutes instead of recounted on every refresh.
     */
    private function shipping(): array
    {
        return \Illuminate\Support\Facades\Cache::remember('fulfillment:home-shipping30', 120, function () {
            $out = ['in_transit' => 0, 'delivered' => 0];
            DB::table('shipments')->join('shows', 'shows.id', '=', 'shipments.show_id')
                ->where('shows.show_date', '>=', now()->subDays(30)->toDateString())
                ->select('shipments.status', DB::raw('COUNT(*) as total'))->groupBy('shipments.status')->get()
                ->each(function ($row) use (&$out) {
                    $bucket = \App\Filament\Pages\ShipmentOverview::bucket($row->status);
                    if (in_array($bucket, ['in_transit', 'shipped'], true)) $out['in_transit'] += (int) $row->total;
                    if ($bucket === 'delivered') $out['delivered'] += (int) $row->total;
                });

            return $out;
        });
    }

    #[Computed]
    public function todayShifts(): \Illuminate\Support\Collection
    {
        $start = BusinessTime::local()->startOfDay();
        $end = $start->copy()->addDay();

        return FulfillmentShift::query()->with(['user:id,name', 'station:id,name', 'shows:id,title'])
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->when(! $this->isManager(), fn ($q) => $q->where('user_id', auth()->id()))
            ->orderBy('starts_at')->limit(3)->get();
    }

    #[Computed]
    public function nextShift(): ?FulfillmentShift
    {
        return FulfillmentShift::query()->with('station:id,name')->where('user_id', auth()->id())
            ->where('ends_at', '>', now())->orderBy('starts_at')->first();
    }

    #[Computed]
    public function openIssues(): \Illuminate\Support\Collection
    {
        return \App\Models\FulfillmentFlag::query()->with(['show:id,title', 'buyer:id,letter,buyer_username', 'reporter:id,name'])
            ->where('status', 'open')
            ->when(! $this->isManager(), fn ($q) => $q->where('reported_by', auth()->id()))
            ->latest()->limit(3)->get();
    }

    /** The fulfillment team for the assign picker: id, name, initials. */
    #[Computed]
    public function team(): array
    {
        return User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', ['fulfillment', 'fulfillment_admin']))
            ->orderBy('name')->get()
            ->filter(fn (User $u) => FulfillmentAccess::isMember($u))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name,
                'initials' => collect(preg_split('/\s+/', trim($u->name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('')])
            ->all();
    }

    /** @deprecated use team() */
    #[Computed]
    public function teamOptions(): array
    {
        return collect($this->team)->pluck('name', 'id')->all();
    }

    /** Active stations for the assign picker, with what is on each now. */
    #[Computed]
    public function stationChoices(): array
    {
        $busy = FulfillmentRun::query()->whereNotNull('station_occupied_id')->with('show:id,title')->get(['id', 'show_id', 'station_occupied_id'])
            ->keyBy('station_occupied_id');

        return FulfillmentStation::query()->where('active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name'])
            ->map(fn ($st) => ['id' => $st->id, 'name' => $st->name, 'busy' => $busy->get($st->id)?->show?->title])->all();
    }

    /**
     * Ready shows for the assign picker's search: no page re-render, just data.
     *
     * @return list<array{id:int,title:string,date:?string,users:list<int>,station:?int,packages:?int}>
     */
    #[\Livewire\Attributes\Renderless]
    public function assignShows(string $search = ''): array
    {
        abort_unless($this->isManager(), 403);
        $search = trim($search);

        return FulfillmentRun::query()->where('fulfillment_runs.status', FulfillmentRun::READY)
            ->join('shows', 'shows.id', '=', 'fulfillment_runs.show_id')
            ->where('shows.show_date', '>=', FulfillmentQueue::earliestShowDate())
            ->when($search !== '', fn ($q) => $q->where('shows.title', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->with('show.fulfillmentUsers:id')
            ->orderByDesc('shows.show_date')->orderByDesc('fulfillment_runs.id')
            ->limit(40)->get(['fulfillment_runs.id', 'fulfillment_runs.show_id', 'fulfillment_runs.station_id', 'fulfillment_runs.expected_packages', 'shows.title', 'shows.show_date'])
            ->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'date' => $r->show_date ? \Illuminate\Support\Carbon::parse($r->show_date)->format('M j') : null,
                'users' => $r->show?->fulfillmentUsers->pluck('id')->map(fn ($id) => (int) $id)->values()->all() ?? [],
                'station' => $r->station_id ? (int) $r->station_id : null, 'packages' => $r->expected_packages])
            ->all();
    }

    /**
     * Save an assignment from the assign modal: who packs the show and,
     * optionally, the station. Re-renders only the parts it changes.
     *
     * @return array{ok:bool,message:string}
     */
    public function saveAssignment(int $runId, array $users = [], ?int $stationId = null): array
    {
        abort_unless($this->isManager(), 403);
        $run = $this->scopedPoolRun($runId);
        if (! $run || ! $run->show) return ['ok' => false, 'message' => 'That show is no longer ready to pack.'];
        $users = array_values(array_unique(array_map('intval', array_filter($users, 'is_numeric'))));
        $stationId = null;
        try {
            app(FulfillmentRunService::class)->assign($run->show, $users, auth()->user(), $stationId, true);
        } catch (ValidationException $e) {
            return ['ok' => false, 'message' => (string) collect($e->errors())->flatten()->first()];
        }
        // The pool list and the alerts are part of the page; the stations, the
        // numbers and the side panel are islands, so redraw those too.
        unset($this->stations, $this->queue, $this->queueTotal, $this->stats, $this->stationChoices, $this->poolRows, $this->needsYou);
        foreach (['stats', 'side'] as $island) $this->renderIsland($island);
        Notification::make()->title('Assignment saved')->success()->send();

        return ['ok' => true, 'message' => 'Assignment saved'];
    }

    /** Sign-off review: show it, and refresh what signing off changes. */
    protected function signoffOpened(): void
    {
        $this->renderIsland('signoff');
    }

    protected function signoffSaved(): void
    {
        unset($this->stats, $this->activity, $this->poolRows, $this->needsYou);
        foreach (['signoff', 'side', 'feed'] as $island) $this->renderIsland($island);
        // The review lives in an island; refresh the outer queue/count too.
        $this->dispatch('fulfillment-signoff-saved');
    }

    public function statusPill(string $state): string
    {
        return match ($state) {
            'packing' => 'packing', 'ready' => 'ready', 'paused', 'hold' => 'paused',
            'completed' => 'completed', 'approved' => 'approved', default => '',
        };
    }

    public function stateLabel(string $state): string
    {
        return $state === 'hold' ? 'On hold' : FulfillmentRun::statusLabel($state);
    }
}

