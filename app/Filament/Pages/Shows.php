<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\WhatnotChannel;
use App\Support\AdminModules;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Shows Overview: a scheduling calendar, not a report.
 *
 * The daily Cards/List/Day views load only the selected date; calendar views
 * load their surrounding month grid. The drawer and each visible view read the
 * same presented show summary. Scoped monthly totals and date counts are
 * independent of the selected day.
 */
class Shows extends Page
{
    /** Secondary workspace tool: opened from its hub; direct access/permissions stay unchanged. */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    use \App\Filament\Concerns\HasAdminNavVisibility;

    protected static string $moduleSlug = 'streams';
    protected static ?string $title = 'Shows Overview';

    public const VIEWS = ['cards', 'month', 'week', 'channels', 'list', 'day'];

    /** Shows starting before this hour are treated as the tail of the previous evening. */

    /** Channel colours, assigned by channel id so each channel keeps its colour. */
    private const PALETTE = ['#ef4444', '#3b82f6', '#8b5cf6', '#10b981', '#f59e0b', '#ec4899', '#06b6d4', '#84cc16'];

    #[Url(as: 'view')] public string $viewMode = 'cards';
    #[Url(as: 'date')] public string $anchor = '';
    #[Url(as: 'status')] public string $filterStatus = 'all';
    #[Url(as: 'streamer')] public string $filterStreamer = '';
    #[Url(as: 'channel')] public string $filterChannel = '';
    #[Url(as: 'q')] public string $searchQuery = '';
    #[Url(as: 'tips')] public bool $filterHasTips = false;
    /** Channels switched off with the pills above the calendar: ids, and "none" for shows with no channel. */
    #[Url(as: 'hide')] public string $hiddenChannels = '';

    public bool $filtersOpen = false;

    /** Preferences survive navigation within the signed-in session, never across accounts. */
    private function preferenceKey(): string
    {
        return 'shows-overview.preferences.'.auth()->id();
    }

    private const PREFERENCES = [
        'viewMode' => 'view', 'filterStatus' => 'status', 'filterStreamer' => 'streamer',
        'filterChannel' => 'channel', 'searchQuery' => 'q', 'filterHasTips' => 'tips',
        'hiddenChannels' => 'hide',
    ];

    private function rememberPreferences(): void
    {
        if (auth()->id() === null) return;
        session()->put($this->preferenceKey(), collect(self::PREFERENCES)->keys()
            ->mapWithKeys(fn ($key) => [$key => $this->{$key}])->all());
    }

    public function mount(): void
    {
        if (auth()->id() !== null) {
            $saved = session()->get($this->preferenceKey(), []);
            foreach (self::PREFERENCES as $property => $parameter) {
                // Explicit shared/bookmarked URL parameters always win.
                if (! request()->query->has($parameter) && array_key_exists($property, $saved)) {
                    $this->{$property} = $saved[$property];
                }
            }
        }
        // Older links (Streams overview, bookmarks) pass a from/to period.
        if ($this->anchor === '' && ($from = request()->query('from'))) $this->anchor = (string) $from;
        $this->anchor = $this->anchorDate()->toDateString();
        if (! in_array($this->viewMode, self::VIEWS, true)) $this->viewMode = 'cards';
    }

    public function getView(): string { return 'filament.pages.shows'; }
    public function getSubheading(): ?string { return null; }
    public static function getNavigationIcon(): string { return 'heroicon-o-presentation-chart-line'; }
    public static function getNavigationGroup(): ?string { return AdminModules::navigationGroupFor('streams'); }
    public static function getNavigationSort(): ?int { return 20; }
    public static function getNavigationLabel(): string { return 'Shows'; }
    public static function getSlug(?Panel $panel = null): string { return 'shows-overview'; }

    public static function canAccess(): bool
    {
        if (auth()->user()?->isStreamerAssistant()) return false;
        if (\App\Support\RoleAccess::grants(static::class)) return true;
        $u = auth()->user();
        return AdminModules::isEnabled('streams') && ($u?->isAdmin() || $u?->isStreamer() || $u?->isStreamerAssistant() || $u?->isFulfillmentAdmin());
    }

    /** Assistants follow the schedule; sales and the admin show page are not theirs. */
    public function showsMoney(): bool
    {
        return ! (auth()->user()?->isStreamerAssistant() ?? false);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('show_performance')
                ->label('Show Performance')
                ->icon('heroicon-o-chart-bar')
                ->color('gray')
                ->visible(fn () => Reports::canAccess())
                ->url(fn () => Reports::getUrl()),
            Action::make('unassigned')
                ->label('Unassigned')
                ->icon('heroicon-o-user-plus')
                // Orange while shows are waiting on a streamer: it's work, not a report.
                ->color(fn () => $this->unassignedShows->isNotEmpty() ? 'warning' : 'gray')
                ->badge(fn () => $this->unassignedShows->count() ?: null)
                ->badgeColor('warning')
                ->visible(fn () => auth()->user()?->canManageShows() ?? false)
                ->modalWidth('5xl')
                ->modalHeading('Unassigned shows')
                ->modalDescription(fn () => 'Shows in '.$this->anchorDate()->format('F Y').' that still need a streamer.')
                ->modalContent(fn () => view('filament.pages.partials.shows-unassigned', ['page' => $this]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Done'),
            $this->addShowAction(),
        ];
    }

    /** A streamer may schedule only themselves on their assigned active channel. */
    private function selfSchedulingStreamer(): ?Streamer
    {
        $user = auth()->user();
        if (! $user?->isStreamer() || $user->isStreamerAssistant() || $user->canManageShows()) return null;

        // Resolve the same canonical profile used by the existing report
        // authorization. An extra legacy profile must never be picked merely
        // because it happens to have a selectable channel.
        $profile = $user->streamer()->first();
        if (! $profile) return null;

        return Streamer::query()->streamers()->selectableForWork()->whereKey($profile->id)
            ->where('user_id', $user->id)
            ->whereHas('channel', fn ($q) => $q->where('status', 'active'))
            ->inChannelContext()->first();
    }

    public function canAddShow(): bool
    {
        return static::canAccess() && ! (auth()->user()?->isStreamerAssistant() ?? false)
            && ! \App\Support\NavVisibility::isReadOnlyForUser(static::class, auth()->user())
            && ((auth()->user()?->canManageShows() ?? false) || $this->selfSchedulingStreamer() !== null);
    }

    /** Opened from the header, or from an empty calendar cell with that day already chosen. */
    public function addShowAction(): Action
    {
        return Action::make('addShow')
            ->label('Add Show')
            ->icon('heroicon-o-plus')
            ->color('primary')
            ->visible(fn () => $this->canAddShow())
            ->modalWidth('lg')
            ->extraModalWindowAttributes(['class' => 'vx-add-show-modal'])
            ->modalHeading('Add show')
            ->modalSubmitActionLabel('Add show')
            ->fillForm(fn (array $arguments) => [
                'show_date' => $this->parseDate($arguments['date'] ?? null)?->toDateString()
                    ?? ($this->selfSchedulingStreamer() ? \App\Support\BusinessTime::local()->toDateString() : $this->anchorDate()->toDateString()),
                // A click on the week grid passes the half-hour it landed on.
                'start_time' => is_string($t = $arguments['time'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)
                    ? $t : ($this->selfSchedulingStreamer() && empty($arguments['date']) ? \App\Support\BusinessTime::local()->format('H:i') : null),
            ])
            ->schema([
                Grid::make(2)->schema([
                    DatePicker::make('show_date')->label('Show date')->required()->columnSpanFull(),
                    TimePicker::make('start_time')->label('Start time')->seconds(false),
                    TimePicker::make('end_time')->label('End time')->seconds(false),
                    TextInput::make('title')->label('Show title')->placeholder('e.g. Vortex Cards — Friday Night Breaks')->maxLength(255)->columnSpanFull(),
                    Select::make('whatnot_channel_id')->label('Channel')->options(fn () => WhatnotChannel::where('status', 'active')->orderBy('name')->pluck('name', 'id'))->searchable()->nullable()->columnSpanFull()
                        ->visible(fn () => auth()->user()?->canManageShows() ?? false),
                    CheckboxList::make('streamers')->label('Streamers')
                        ->options(fn () => Streamer::query()->inChannelContext()->streamers()->selectableForWork()->orderBy('name')->pluck('name', 'id'))
                        ->searchable()->columns(['default' => 1, 'sm' => 2])->columnSpanFull()
                        ->extraAttributes(['class' => 'vx-add-show-streamers', 'style' => 'max-height: min(15rem, 35dvh); overflow-y: auto; overscroll-behavior: contain;'])
                        ->helperText('Select one or more streamers, or leave blank for an unassigned show.')
                        ->visible(fn () => auth()->user()?->canManageShows() ?? false),
                    \Filament\Schemas\Components\View::make('filament.pages.partials.self-scheduled-show-note')
                        ->visible(fn () => $this->selfSchedulingStreamer() !== null)->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data): void {
                abort_unless($this->canAddShow(), 403);
                if (! auth()->user()?->canManageShows()) {
                    $show = DB::transaction(function () use ($data) {
                        // Re-resolve at submit, not from modifiable client state.
                        $profile = $this->selfSchedulingStreamer();
                        abort_unless($profile !== null, 403);
                        $show = Show::create([
                            'show_date' => $data['show_date'],
                            'start_time' => $data['start_time'] ?? null,
                            'end_time' => $data['end_time'] ?? null,
                            'title' => filled($data['title'] ?? null) ? $data['title'] : 'Show on '.Carbon::parse($data['show_date'])->format('M d, Y'),
                            'whatnot_channel_id' => $profile->whatnot_channel_id,
                            'status' => 'draft',
                            'import_source' => 'manual',
                            'created_by' => auth()->id(),
                        ]);
                        $show->streamers()->attach($profile->id, ['is_primary' => true]);
                        return $show;
                    });
                    $this->anchor = $show->show_date->toDateString();
                    $this->resetData();
                    Notification::make()->title('Show added')->body('You can log your inventory and hours now.')->success()->send();
                    $this->redirect(EndOfStreamForm::getUrl(['showId' => $show->id], panel: 'admin'));
                    return;
                }
                $ids = array_values(array_unique(array_map('intval', $data['streamers'] ?? [])));
                abort_if(Streamer::query()->inChannelContext()->streamers()->selectableForWork()->whereKey($ids)->count() !== count($ids), 422, 'Select active streamers with user accounts.');
                $show = Show::create([
                    'show_date' => $data['show_date'],
                    'start_time' => $data['start_time'] ?? null,
                    'end_time' => $data['end_time'] ?? null,
                    'title' => filled($data['title'] ?? null) ? $data['title'] : 'Show on '.Carbon::parse($data['show_date'])->format('M d, Y'),
                    'whatnot_channel_id' => $data['whatnot_channel_id'] ?? null,
                    'status' => 'draft',
                    'import_source' => 'manual',
                    'created_by' => auth()->id(),
                ]);
                if (! empty($data['streamers'])) $show->streamers()->attach($data['streamers']);
                $this->anchor = $show->show_date->toDateString();
                $this->resetData();
                Notification::make()->title('Show added')->body("'{$show->title}' is on the calendar for {$show->show_date->format('M j, Y')}.")->success()->send();
            });
    }

    // ── Navigation ──────────────────────────────────────────────────────────

    public function setView(string $view): void
    {
        if (in_array($view, self::VIEWS, true)) {
            $this->viewMode = $view;
            $this->rememberPreferences();
        }
    }

    public function openDay(string $date): void
    {
        $this->goToDate($date);
        $this->viewMode = 'day';
    }

    /** Moves the calendar; the loaded range follows the anchor's month grid. */
    public function goToDate(string $date): void
    {
        if ($d = $this->parseDate($date)) $this->anchor = $d->toDateString();
        $this->resetData();
    }

    public function goToToday(): void { $this->goToDate(today()->toDateString()); }
    public function goPrevious(): void { $this->shift(-1); }
    public function goNext(): void { $this->shift(1); }

    private function shift(int $dir): void
    {
        $a = $this->anchorDate();
        $a = match ($this->viewMode) {
            'week', 'channels' => $a->addWeeks($dir),
            'day' => $a->addDays($dir),
            default => $a->addMonthsNoOverflow($dir),
        };
        $this->goToDate($a->toDateString());
    }

    public function anchorDate(): Carbon
    {
        return $this->parseDate($this->anchor) ?? today();
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null;
        try { return ($date = Carbon::createFromFormat('!Y-m-d', $value)) && $date->toDateString() === $value ? $date : null; } catch (\Throwable) { return null; }
    }

    /** First/last day of the 6-row-or-fewer Sunday-first grid around the anchor's month. */
    public function gridRange(): array
    {
        $a = $this->anchorDate();
        return [
            $a->copy()->startOfMonth()->startOfWeek(Carbon::SUNDAY),
            $a->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY)->startOfDay(),
        ];
    }

    public function weekRange(): array
    {
        $start = $this->anchorDate()->startOfWeek(Carbon::SUNDAY);
        return [$start, $start->copy()->addDays(6)];
    }

    public function calendarTitle(): string
    {
        $a = $this->anchorDate();
        return match ($this->viewMode) {
            'week', 'channels' => (function () {
                [$s, $e] = $this->weekRange();
                return $s->isSameMonth($e) ? $s->format('M j').' – '.$e->format('j, Y') : $s->format('M j').' – '.$e->format('M j, Y');
            })(),
            'day' => $a->format('l, F j, Y'),
            default => $a->format('F Y'),
        };
    }

    // ── Filters ─────────────────────────────────────────────────────────────

    public function updatedFilterStatus(): void { $this->resetData(); $this->rememberPreferences(); }
    public function updatedFilterStreamer(): void { $this->resetData(); $this->rememberPreferences(); }
    public function updatedFilterChannel(): void { $this->resetData(); $this->rememberPreferences(); }
    public function updatedSearchQuery(): void { $this->resetData(); $this->rememberPreferences(); }
    public function updatedFilterHasTips(): void { $this->resetData(); $this->rememberPreferences(); }

    public function activeFilterCount(): int
    {
        return (int) ($this->filterStatus !== 'all') + (int) ($this->filterStreamer !== '') + (int) ($this->filterChannel !== '') + (int) (trim($this->searchQuery) !== '') + (int) $this->filterHasTips + (int) ($this->hiddenChannels !== '');
    }

    public function clearFilters(): void
    {
        $this->filterStatus = 'all';
        $this->filterStreamer = '';
        $this->filterChannel = '';
        $this->searchQuery = '';
        $this->filterHasTips = false;
        $this->hiddenChannels = '';
        $this->resetData();
        $this->rememberPreferences();
    }

    /** @return list<string> */
    public function hiddenChannelKeys(): array
    {
        return array_values(array_filter(explode(',', $this->hiddenChannels), fn ($k) => $k === 'none' || ctype_digit($k)));
    }

    /** Show or hide one channel's shows; the pills above the calendar call this. */
    public function toggleChannel(string $key): void
    {
        if ($key !== 'none' && ! ctype_digit($key)) return;
        $hidden = collect($this->hiddenChannelKeys());
        $hidden = $hidden->contains($key) ? $hidden->reject(fn ($k) => $k === $key) : $hidden->push($key);
        $this->hiddenChannels = $hidden->unique()->implode(',');
        $this->resetData();
        $this->rememberPreferences();
    }

    /** Show only this channel, or everything again if it already is the only one. */
    public function onlyChannel(string $key): void
    {
        $all = $this->channelLegend()->pluck('key');
        $others = $all->reject(fn ($k) => $k === $key)->values();
        $this->hiddenChannels = collect($this->hiddenChannelKeys())->sort()->values()->all() === $others->sort()->values()->all()
            ? ''
            : $others->implode(',');
        $this->resetData();
        $this->rememberPreferences();
    }

    public function showAllChannels(): void
    {
        $this->hiddenChannels = '';
        $this->resetData();
        $this->rememberPreferences();
    }

    public static function channelColor(?int $channelId): string
    {
        return $channelId ? self::PALETTE[$channelId % count(self::PALETTE)] : '#94a3b8';
    }

    private function resetData(): void
    {
        unset($this->shows, $this->presented, $this->selectedDayPresented, $this->unassignedShows, $this->monthStats, $this->channelsInRange);
    }

    // ── Data ────────────────────────────────────────────────────────────────

    #[Computed] public function streamers(): Collection
    {
        $u = auth()->user();
        if ($u?->canManageShows()) return Streamer::query()->inChannelContext()->streamers()->selectableForWork()->orderBy('name')->get();
        return $u?->streamer ? collect([$u->streamer]) : collect();
    }

    #[Computed] public function channels(): Collection
    {
        return WhatnotChannel::query()->orderBy('name')->get(['id', 'name', 'display_title', 'status', 'mascot']);
    }

    protected function scopedQuery()
    {
        $u = auth()->user();
        $q = Show::query()->inChannelContext();
        if ($u?->isStreamer() && ! $u?->canManageShows()) {
            $id = $u->streamer?->id;
            $q->whereHas('streamers', fn ($x) => $x->where('streamers.id', $id));
        }
        // Assistants see every show, as on their All Shows list.
        return $q;
    }

    /** The same scoped filters apply to the visible shows and monthly totals. */
    private function filteredQuery(Carbon $from, Carbon $to)
    {
        $q = $this->scopedQuery()->whereBetween('show_date', [$from->toDateString(), $to->copy()->endOfDay()->toDateTimeString()]);
        if ($this->filterStatus !== 'all') $q->where('status', $this->filterStatus);
        if ($this->filterStreamer !== '' && auth()->user()?->canManageShows()) $q->whereHas('streamers', fn ($x) => $x->where('streamers.id', (int) $this->filterStreamer));
        if ($this->filterChannel !== '') $q->where('whatnot_channel_id', (int) $this->filterChannel);
        if ($this->filterHasTips) $q->where('tips', '>', 0);
        if ($hidden = $this->hiddenChannelKeys()) {
            $ids = array_map('intval', array_filter($hidden, fn ($k) => $k !== 'none'));
            $hideNone = in_array('none', $hidden, true);
            $q->where(function ($x) use ($ids, $hideNone) {
                $x->whereNotNull('whatnot_channel_id')->when($ids, fn ($y) => $y->whereNotIn('whatnot_channel_id', $ids));
                if (! $hideNone) $x->orWhereNull('whatnot_channel_id');
            });
        }
        if (($n = trim($this->searchQuery)) !== '') {
            $q->where(fn ($x) => $x->where('title', 'like', "%{$n}%")->orWhere('notes', 'like', "%{$n}%")->orWhere('whatnot_show_id', 'like', "%{$n}%")
                ->orWhereHas('streamers', fn ($streamers) => $streamers->where('name', 'like', "%{$n}%")));
        }

        return $q;
    }

    /** Every show in the visible month grid, filters applied. */
    #[Computed] public function shows(): Collection
    {
        [$from, $to] = $this->gridRange();
        return $this->withCalendarRelations($this->filteredQuery($from, $to))->limit(500)->get();
    }

    private function withCalendarRelations($q)
    {
        return $q->with(['streamers:id,name', 'streamerLogEntry.streamer:id,payout_type', 'channel:id,name,display_title', 'fulfillmentUsers:id,name'])
            ->withCount(['orders', 'deductionRequests', 'fulfillmentRuns'])
            ->orderBy('show_date')->orderBy('start_time');
    }

    /** @return Collection<int, array> presented shows, in calendar order */
    #[Computed] public function presented(): Collection
    {
        $now = now(auth()->user()?->timezone ?: config('app.timezone'));
        return $this->shows->map(fn (Show $s) => $this->present($s, $now))
            ->sortBy(fn ($p) => $p['date'].sprintf('%05d', $p['sort']))->values();
    }

    /** @return Collection<string, Collection> presented shows keyed by Y-m-d */
    public function byDate(): Collection
    {
        return $this->presented->groupBy('date');
    }

    /** Per-request answers that are the same for every show (permissions, owner, money), so present() does not ask 300 times. */
    private ?array $presentMemo = null;

    private function presentMemo(): array
    {
        $u = auth()->user();

        return $this->presentMemo ??= [
            'owner' => (bool) $u?->isOwner(),
            'money' => $this->showsMoney(),
            'view' => ShowResource::canAccess(),
            // Admins and the owner may edit every show (Gate::before); others are asked per show.
            'editAll' => (bool) ($u?->canManageShows() || $u?->isOwner()),
            'viewBase' => ShowResource::getUrl('view', ['record' => '__ID__']),
            'editBase' => ShowResource::getUrl('edit', ['record' => '__ID__']),
        ];
    }

    private function canEndForFulfillment(Show $show): bool
    {
        return static::canAccess() && app(\App\Services\ShowFulfillmentCompletion::class)->canComplete($show,auth()->user());
    }

    public function endShowAction(): Action
    {
        return Action::make('endShow')
            ->label('End Show')
            ->requiresConfirmation()
            ->modalHeading('Confirm show finished')
            ->modalDescription('The show will enter the fulfillment pool. Your financial show report remains separate.')
            ->modalSubmitActionLabel('End Show')
            ->action(function(array $arguments): void {
                $this->endShowForFulfillment((int)($arguments['id'] ?? 0));
                $this->resetData();
            });
    }

    public function endShowForFulfillment(int $id): bool
    {
        abort_unless(static::canAccess() && auth()->user(),403);
        app(\App\Services\ShowFulfillmentCompletion::class)->complete($id,auth()->user());
        \Filament\Notifications\Notification::make()->title('Show finished — available for fulfillment')->success()->send();
        return true;
    }

    public function present(Show $s, Carbon $now): array
    {
        $m = $this->presentMemo();
        $date = $s->show_date?->toDateString() ?? '';
        [$startMin, $endMin] = $this->minutes($s);
        $channel = $s->channel;
        $color = self::channelColor($channel?->id);
        $state = $this->scheduleState($s, $startMin, $endMin, $now);
        $log = $s->streamerLogEntry;
        $coverage = $s->analyticsCoverageStatus();

        return [
            'id' => $s->id,
            'date' => $date,
            'dateLabel' => $s->show_date?->format('D, M j') ?? '',
            'sort' => $startMin ?? 9999,
            'start' => $startMin,
            'end' => $endMin,
            'time' => $s->start_time?->format('g:i A') ?? 'Time TBD',
            'timeRange' => $this->timeRange($s),
            'duration' => $startMin !== null && $endMin !== null ? $this->durationLabel($endMin - $startMin) : null,
            'title' => (string) ($s->title ?: 'Untitled show'),
            'channel' => $channel?->display_title ?: $channel?->name,
            'channelKey' => $channel ? (string) $channel->id : 'none',
            'color' => $color,
            'streamers' => $s->streamers->pluck('name')->join(', ') ?: null,
            'initial' => mb_strtoupper(mb_substr($s->streamers->first()?->name ?? '?', 0, 1)),
            'state' => $state,
            'fulfillmentEnded' => (bool)$s->fulfillment_ended_at,
            'canReservePacking' => $this->canReservePacking($s),
            'canAssignScheduledStreamers' => $this->canAssignScheduledStreamers($s),
            'packingWorker' => \App\Support\FulfillmentAccess::isManager(auth()->user()) ? $s->fulfillmentUsers->pluck('name')->join(', ') : null,
            'canEndForFulfillment' => !$s->fulfillment_ended_at && $this->canEndForFulfillment($s),
            'stateLabel' => ['live' => 'Live', 'upcoming' => 'Upcoming', 'done' => 'Ended', 'cancelled' => 'Cancelled'][$state],
            'workflow' => $this->workflowLabel($s),
            'gross' => $m['money'] ? '$'.number_format((float) $s->gross_revenue, 0) : null,
            'net' => $m['money'] ? '$'.number_format((float) $s->whatnot_net, 0) : null,
            'units' => number_format((int) $s->units_sold),
            'views' => number_format((int) $s->total_views),
            'cover' => $s->cover_image_url,
            'whatnotId' => $s->whatnot_show_id,
            'analyticsQueued' => $m['owner'] && data_get($s->raw_import_payload, '_analytics_queued_at') && (! data_get($s->raw_import_payload, '_analytics_last_attempt_at') || data_get($s->raw_import_payload, '_analytics_queued_at') > data_get($s->raw_import_payload, '_analytics_last_attempt_at')) ? data_get($s->raw_import_payload, '_analytics_queued_at') : null,
            'analyticsChecked' => $m['owner'] ? (data_get($s->raw_import_payload, '_analytics_last_attempt_at') ?? $s->last_analytics_synced_at?->toIso8601String() ?? $s->analytics_unavailable_at?->toIso8601String()) : null,
            'analyticsNote' => $m['owner'] ? $s->analytics_sync_note : null,
            'analytics' => $m['owner'] ? (['complete' => 'Synced', 'partial' => 'Partial · retry pending', 'unavailable' => 'Waiting for analytics', 'unclassified' => $state === 'upcoming' ? 'After show' : 'Waiting for analytics'][$coverage] ?? 'Waiting for analytics') : null,
            'analyticsOk' => $m['owner'] && $coverage === 'complete',
            'orders' => $s->orders_count > 0 ? 'Synced · '.number_format($s->orders_count) : ($state === 'upcoming' ? 'After show' : 'None yet'),
            'ordersOk' => $s->orders_count > 0,
            'inventory' => ($log?->submitted_at || $s->deduction_requests_count > 0) ? 'Linked' : 'Not linked',
            'inventoryOk' => (bool) ($log?->submitted_at || $s->deduction_requests_count > 0),
            'viewUrl' => $m['view'] ? str_replace('__ID__', (string) $s->id, $m['viewBase']) : null,
            'editUrl' => ($m['editAll'] || ShowResource::canEdit($s)) ? str_replace('__ID__', (string) $s->id, $m['editBase']) : null,
            'whatnotUrl' => filter_var($s->detail_url, FILTER_VALIDATE_URL) ? $s->detail_url : null,
        ];
    }

    /**
     * Start/end as minutes from the show date's midnight. A start before 5 AM is
     * the late slot of that evening (a 12:00 AM show follows the 10:30 PM one), and
     * an end earlier than the start rolls past midnight.
     */
    private function minutes(Show $s): array
    {
        return $s->scheduleMinutes();
    }

    private function scheduleState(Show $s, ?int $startMin, ?int $endMin, Carbon $now): string
    {
        return $s->scheduleStateAt($now);
    }

    private function timeRange(Show $s): string
    {
        if (! $s->start_time) return 'Time TBD';
        return $s->end_time ? $s->start_time->format('g:i A').' – '.$s->end_time->format('g:i A') : $s->start_time->format('g:i A');
    }

    private function durationLabel(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return trim(($h ? $h.'h ' : '').($m ? $m.'m' : ''));
    }

    /** Month cells, Sunday first: [['date' => Carbon, 'inMonth' => bool, 'shows' => Collection]] per week. */
    public function monthWeeks(): Collection
    {
        [$from, $to] = $this->gridRange();
        $byDate = $this->byDate();
        $month = $this->anchorDate()->month;
        $weeks = collect();
        for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addWeek()) {
            $weeks->push(collect(range(0, 6))->map(function ($i) use ($cursor, $byDate, $month) {
                $d = $cursor->copy()->addDays($i);
                return ['date' => $d, 'inMonth' => $d->month === $month, 'shows' => $byDate->get($d->toDateString(), collect())];
            }));
        }
        return $weeks;
    }

    /**
     * Week time grid. Hours span the week's earliest start to latest end (at
     * least noon–11 PM); overlapping shows in a day split into side-by-side lanes.
     */
    public function weekGrid(): array
    {
        [$start] = $this->weekRange();
        $byDate = $this->byDate();
        $days = collect(range(0, 6))->map(fn ($i) => $start->copy()->addDays($i));
        $timed = $days->flatMap(fn ($d) => $byDate->get($d->toDateString(), collect())->whereNotNull('start'));
        $first = min(12, intdiv((int) ($timed->min('start') ?? 720), 60));
        $last = max(23, (int) ceil(($timed->map(fn ($p) => $p['end'] ?? $p['start'] + 90)->max() ?? 1380) / 60));
        $last = min($last, $first + 30);

        $columns = $days->map(function (Carbon $d) use ($byDate, $first) {
            $shows = $byDate->get($d->toDateString(), collect());
            // Lanes are counted per cluster of overlapping shows, so a show
            // that overlaps nothing keeps the full column width.
            $placed = [];
            $cluster = [];
            $lanesEnd = [];
            $clusterEnd = -1;
            $flush = function () use (&$placed, &$cluster, &$lanesEnd) {
                foreach ($cluster as $p) $placed[] = $p + ['lanes' => max(1, count($lanesEnd))];
                $cluster = [];
                $lanesEnd = [];
            };
            foreach ($shows->whereNotNull('start')->values() as $p) {
                $end = max($p['end'] ?? $p['start'] + 90, $p['start'] + 30);
                if ($p['start'] >= $clusterEnd) $flush();
                $lane = 0;
                while (isset($lanesEnd[$lane]) && $lanesEnd[$lane] > $p['start']) $lane++;
                $lanesEnd[$lane] = $end;
                $clusterEnd = max($clusterEnd, $end);
                $cluster[] = $p + ['top' => $p['start'] - $first * 60, 'height' => $end - $p['start'], 'lane' => $lane];
            }
            $flush();
            return ['date' => $d, 'timed' => collect($placed), 'untimed' => $shows->whereNull('start')->values()];
        });

        return ['first' => $first, 'last' => $last, 'columns' => $columns, 'hasUntimed' => $columns->contains(fn ($c) => $c['untimed']->isNotEmpty())];
    }

    /** Month dates for the date carousel, including days with no shows. */
    public function dateCarousel(): Collection
    {
        $a = $this->anchorDate();
        $counts = $this->filteredQuery($a->copy()->startOfMonth(), $a->copy()->endOfMonth())
            ->selectRaw('DATE(show_date) as calendar_date, count(*) as aggregate')->groupByRaw('DATE(show_date)')
            ->pluck('aggregate', 'calendar_date');
        return collect(range(1, $a->daysInMonth))->map(function (int $day) use ($a, $counts) {
            $date = $a->copy()->day($day);
            return ['date' => $date, 'count' => (int) $counts->get($date->toDateString(), 0)];
        });
    }

    /** The anchor's month, as an agenda grouped by day. */
    public function agendaDays(): Collection
    {
        $a = $this->anchorDate();
        return $this->byDate()->filter(fn ($shows, $date) => str_starts_with($date, $a->format('Y-m')));
    }

    /** Daily views fetch their selected day directly, not the whole month payload. */
    #[Computed] public function selectedDayPresented(): Collection
    {
        $date = $this->anchorDate();
        $now = now(auth()->user()?->timezone ?: config('app.timezone'));
        return $this->withCalendarRelations($this->filteredQuery($date, $date))->get()
            ->map(fn (Show $s) => $this->present($s, $now))
            ->sortBy('sort')->values();
    }

    public function dayShows(): Collection
    {
        return $this->selectedDayPresented;
    }

    /** Desktop KPI cards for the anchor's month. */
    #[Computed] public function monthStats(): array
    {
        $a = $this->anchorDate();
        // Do not derive totals from a day view or the calendar's 500-row display cap.
        $month = $this->filteredQuery($a->copy()->startOfMonth(), $a->copy()->endOfMonth())
            ->with('streamerLogEntry.streamer:id,payout_type')->get();
        $total = $month->count();
        $completed = $month->filter(fn (Show $s) => $this->workflowLabel($s) === 'Completed')->count();
        return [
            'label' => $a->copy()->startOfMonth()->format('M j').' – '.$a->copy()->endOfMonth()->format('M j, Y'),
            'total' => $total,
            'completed' => $completed,
            'completedPct' => $total ? (int) round($completed / $total * 100) : 0,
            'gross' => (float) $month->sum('gross_revenue'),
            'net' => (float) $month->sum('whatnot_net'),
        ];
    }

    /** Client payload for the drawer and the mobile agenda. */
    public function calendarPayload(): array
    {
        [$from, $to] = $this->gridRange();
        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => today()->toDateString(),
            'anchor' => $this->anchorDate()->toDateString(),
            'canAdd' => $this->canAddShow(),
            'shows' => (in_array($this->viewMode, ['cards', 'list', 'day'], true) ? $this->selectedDayPresented : $this->presented)->keyBy('id'),
        ];
    }

    /**
     * Every channel with a show in the loaded range, whether or not it is
     * switched off, so a hidden channel's pill stays there to turn back on.
     * Counts are every show in the loaded range for that channel.
     */
    #[Computed] public function channelsInRange(): Collection
    {
        [$from, $to] = $this->gridRange();
        return $this->scopedQuery()
            ->whereBetween('show_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('whatnot_channel_id, count(*) as aggregate')
            ->groupBy('whatnot_channel_id')
            ->pluck('aggregate', 'whatnot_channel_id');
    }

    /** @return Collection<int, array{key: string, id: ?int, name: string, color: string, hidden: bool, count: int}> */
    public function channelLegend(): Collection
    {
        $hidden = $this->hiddenChannelKeys();
        $names = $this->channels->keyBy('id');

        return $this->channelsInRange->map(function ($count, $id) use ($hidden, $names) {
            $id = $id === '' || $id === null ? null : (int) $id;
            $channel = $id ? $names->get($id) : null;
            $key = $id ? (string) $id : 'none';

            return [
                'key' => $key,
                'id' => $id,
                'name' => $channel ? ($channel->display_title ?: $channel->name) : 'No channel',
                'color' => self::channelColor($id),
                'mascot' => $channel?->mascot && \App\Support\Pokedex::exists($channel->mascot) ? $channel->mascot : null,
                'hidden' => in_array($key, $hidden, true),
                'count' => (int) $count,
            ];
        })->sortBy(fn ($c) => ($c['id'] ? '0' : '1').mb_strtolower($c['name']))->values();
    }

    /**
     * The "By channel" board: one row per visible channel, one column per day
     * of the week, each cell listing that channel's shows that day.
     *
     * @return array{days: Collection<int, Carbon>, rows: Collection<int, array>}
     */
    public function channelBoard(): array
    {
        [$start] = $this->weekRange();
        $days = collect(range(0, 6))->map(fn ($i) => $start->copy()->addDays($i));
        $inWeek = $this->presented->filter(fn ($p) => $p['date'] >= $days->first()->toDateString() && $p['date'] <= $days->last()->toDateString());
        $byChannel = $inWeek->groupBy('channelKey');

        $rows = $this->channelLegend()
            ->reject(fn ($c) => $c['hidden'])
            ->filter(fn ($c) => $byChannel->has($c['key']) || $c['id'] !== null)
            ->map(function ($c) use ($days, $byChannel) {
                $shows = $byChannel->get($c['key'], collect())->groupBy('date');

                return $c + [
                    'weekCount' => $byChannel->get($c['key'], collect())->count(),
                    'cells' => $days->map(fn (Carbon $d) => $shows->get($d->toDateString(), collect())->values()),
                ];
            })->values();

        return ['days' => $days, 'rows' => $rows];
    }

    // ── Assignment & workflow (unchanged behaviour) ─────────────────────────

    public function workflowLabel(Show $s): string
    {
        $l = $s->streamerLogEntry;
        if (! $this->isShowDue($s)) return 'Scheduled';
        if (! $l) return 'Report needed';
        if ($l->status === 'changes_requested' || $l->approval_status === 'rejected') return 'Changes requested';
        if (! $l->isSubmitted()) return 'Draft report';
        if (! $l->reviewed_at) return 'Admin review';
        if ($l->needsFulfillmentReview() && ! $l->fulfillment_reviewed_at) return 'Fulfillment review';
        return 'Completed';
    }

    #[Computed] public function unassignedShows(): Collection
    {
        if (! auth()->user()?->canManageShows()) return collect();
        $a = $this->anchorDate();
        return Show::query()->inChannelContext()
            ->whereBetween('show_date', [$a->copy()->startOfMonth()->toDateString(), $a->copy()->endOfMonth()->toDateString()])
            ->whereDoesntHave('streamers')
            ->whereNotIn('status', ['cancelled', 'closed'])
            ->with('channel:id,name,display_title')
            ->orderBy('show_date')->orderBy('start_time')->limit(100)->get();
    }


    #[Computed] public function detectedHostGroups(): Collection
    {
        $detector = app(\App\Services\ShowHostDetection::class);
        return $this->unassignedShows->map(fn ($show) => ['show' => $show, 'name' => $detector->name($show->title)])
            ->filter(fn ($row) => $row['name'] !== null)
            ->groupBy(fn ($row) => $detector->key($row['name']))
            ->map(fn ($rows, $key) => ['key' => $key, 'name' => $rows->first()['name'], 'shows' => $rows->pluck('show')]);
    }

    public function reviewDetectedHostAction(): Action
    {
        return Action::make('reviewDetectedHost')
            ->visible(fn () => auth()->user()?->canManageShows() ?? false)
            ->modalHeading('Review detected streamer')
            ->modalDescription('Review the titles, profile and aliases. You can create a linked streamer login here; payroll terms can be configured later in Users.')
            ->modalSubmitActionLabel('Save account and assignments')
            ->fillForm(function (array $arguments) {
                $group = $this->detectedHostGroups->get($arguments['group'] ?? '');
                $key = $group ? \App\Models\StreamerAlias::normalize($group['name']) : '';
                $matches = Streamer::query()->inChannelContext()->streamers()->where('status', 'active')->with('aliases')->get()
                    ->filter(fn ($streamer) => \App\Models\StreamerAlias::normalize($streamer->name) === $key || $streamer->aliases->contains(fn ($alias) => $alias->normalized_alias === $key));
                return ['streamer_id' => $matches->count() === 1 ? $matches->first()->id : null, 'name' => $group['name'] ?? '', 'aliases' => $group['name'] ?? '', 'show_ids' => $group ? $group['shows']->pluck('id')->all() : []];
            })
            ->schema([
                Select::make('streamer_id')->label('Existing streamer')->placeholder('Create a new profile')->options(fn () => Streamer::query()->inChannelContext()->streamers()->where('status', 'active')->orderBy('name')->pluck('name', 'id'))->searchable(),
                TextInput::make('name')->label('Streamer name')->required()->maxLength(255)->helperText('Creates a login automatically using name@vortexops.tech. Initial password: password123! A password change is required at first login. Existing linked accounts are reused.'),
                \Filament\Forms\Components\Textarea::make('aliases')->label('Aliases — one per line')->maxLength(1000)->helperText('Confirmed aliases help future show imports recognize this streamer.'),
                \Filament\Forms\Components\CheckboxList::make('show_ids')->label('Shows to assign')->required()->minItems(1)
                    ->options(function (array $arguments) {
                        $group = $this->detectedHostGroups->get($arguments['group'] ?? '');
                        return $group ? $group['shows']->mapWithKeys(fn ($show) => [$show->id => $show->show_date?->format('M j').' · '.$show->title])->all() : [];
                    }),
            ])
            ->action(fn (array $data, array $arguments) => $this->saveDetectedHost($arguments['group'] ?? '', $data));
    }

    public function saveDetectedHost(string $key, array $data): void
    {
        abort_unless(auth()->user()?->canManageShows(), 403);
        $group = $this->detectedHostGroups->get($key);
        abort_unless($group, 422, 'Refresh the unassigned shows and review this group again.');
        $data = validator($data, ['name' => 'required|string|max:255', 'streamer_id' => 'nullable|integer', 'aliases' => 'nullable|string|max:1000', 'show_ids' => 'required|array|min:1|max:100', 'show_ids.*' => 'integer'])->validate();
        $ids = array_values(array_unique(array_map('intval', $data['show_ids'])));
        abort_if(array_diff($ids, $group['shows']->pluck('id')->all()), 422, 'Only shows in this detected group can be assigned.');
        $aliases = collect(preg_split('/\R/', $data['aliases'] ?? ''))->map(fn ($alias) => trim($alias))->filter()->unique(fn ($alias) => \App\Models\StreamerAlias::normalize($alias));
        foreach ($aliases as $alias) {
            if (mb_strlen($alias) > 100 || \App\Models\StreamerAlias::normalize($alias) === '') {
                throw \Illuminate\Validation\ValidationException::withMessages(['aliases' => 'Use meaningful aliases of 100 characters or fewer.']);
            }
        }
        $streamer = DB::transaction(function () use ($data, $ids, $aliases) {
            $shows = Show::query()->inChannelContext()->whereKey($ids)->lockForUpdate()->get();
            abort_if($shows->count() !== count($ids) || $shows->contains(fn ($show) => $show->streamers()->exists() || in_array($show->status, ['cancelled', 'closed'])), 422, 'A show changed. Refresh before assigning.');
            $streamer = ! empty($data['streamer_id'])
                ? Streamer::query()->inChannelContext()->streamers()->where('status', 'active')->lockForUpdate()->findOrFail($data['streamer_id'])
                : null;
            if (! $streamer && Streamer::query()->with('aliases')->get()->contains(fn ($profile) => \App\Models\StreamerAlias::normalize($profile->name) === \App\Models\StreamerAlias::normalize($data['name']) || $profile->aliases->contains(fn ($alias) => $alias->normalized_alias === \App\Models\StreamerAlias::normalize($data['name'])))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['name' => 'A profile with this name exists. Select that streamer instead.']);
            }
            foreach ($aliases as $alias) {
                $conflict = \App\Models\StreamerAlias::where('normalized_alias', \App\Models\StreamerAlias::normalize($alias))
                    ->when($streamer, fn ($query) => $query->where('streamer_id', '!=', $streamer->id))->exists();
                if ($conflict) throw \Illuminate\Validation\ValidationException::withMessages(['aliases' => 'An alias belongs to another streamer. Review it before saving.']);
            }
            $streamer ??= Streamer::create(['name' => trim($data['name']), 'status' => 'active', 'member_type' => 'streamer', 'streamer_type' => 'in_house', 'whatnot_channel_id' => \App\Support\ChannelContext::currentId()]);
            if (! $streamer->user_id) {
                $base = substr(\Illuminate\Support\Str::slug($streamer->name, ''), 0, 50) ?: 'streamer'.$streamer->id;
                $email = $base.'@vortexops.tech';
                for ($suffix = 2; \App\Models\User::where('email', $email)->exists(); $suffix++) {
                    $email = $base.$suffix.'@vortexops.tech';
                }
                $user = \App\Models\User::create(['name' => $streamer->name, 'email' => $email, 'password' => 'password123!']);
                $user->forceFill(['must_change_password' => true])->save();
                $streamer->update(['user_id' => $user->id, 'email' => $user->email]);
                $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('streamer', 'web'));
            }
            foreach ($aliases as $alias) $streamer->aliases()->firstOrCreate(['normalized_alias' => \App\Models\StreamerAlias::normalize($alias)], ['alias' => $alias, 'source' => 'manual']);
            foreach ($shows as $show) $show->streamers()->sync([$streamer->id => ['is_primary' => true]]);
            return $streamer;
        });
        unset($this->detectedHostGroups, $this->streamers);
        $this->resetData();
        Notification::make()->title(count($ids).' shows assigned to '.$streamer->name)->body('Login: '.\App\Models\User::find($streamer->user_id)?->email)->success()->send();
    }

    public array $selectedUnassignedShows = [];
    public string $bulkStreamerId = '';

    public function assignSelectedShows(): void
    {
        abort_unless(auth()->user()?->canManageShows(), 403);
        $this->validate(['selectedUnassignedShows' => ['required', 'array', 'min:1', 'max:100'], 'selectedUnassignedShows.*' => ['integer'], 'bulkStreamerId' => ['required', 'integer']]);
        $streamer = Streamer::query()->inChannelContext()->streamers()->selectableForWork()->findOrFail((int) $this->bulkStreamerId);
        $eligible = $this->unassignedShows->pluck('id')->all();
        $ids = array_values(array_unique(array_map('intval', $this->selectedUnassignedShows)));
        abort_if(count(array_diff($ids, $eligible)) > 0, 422, 'The selection changed. Refresh and select the unassigned shows again.');
        $count = DB::transaction(function () use ($ids, $streamer) {
            $shows = Show::query()->inChannelContext()->whereKey($ids)->lockForUpdate()->get();
            foreach ($shows as $show) {
                abort_if($show->streamers()->exists(), 422, 'A selected show has already been assigned. Refresh the selection.');
                $show->streamers()->sync([$streamer->id => ['is_primary' => true]]);
            }
            return $shows->count();
        });
        $this->selectedUnassignedShows = [];
        $this->bulkStreamerId = '';
        $this->resetData();
        Notification::make()->title($count.' shows assigned')->body('Assigned to '.$streamer->name)->success()->send();
    }

    public function syncTodaysWhatnotShows(): void
    {
        abort_unless(auth()->user()?->isOwner(), 403);

        if (! app()->environment('production')
            || ! config('services.whatnot_seller.live_requests_enabled', false)
            || ! config('services.whatnot_seller.contract_verified', false)
            || ! \App\Services\WhatnotApiOrderApplier::writesAllowed()) {
            Notification::make()->title('Whatnot API sync is not ready')
                ->body('Live API access, contract verification and write permission are required.')
                ->warning()->send();
            return;
        }

        $connections = \App\Models\WhatnotApiConnection::query()
            ->where('enabled', true)->where('sync_enabled', true)->get();
        if ($connections->isEmpty()) {
            Notification::make()->title('No enabled Whatnot channels')->warning()->send();
            return;
        }

        $sync = app(\App\Services\WhatnotApiSync::class);
        $completed = 0;
        $failures = [];
        $this->stream(to: 'today-whatnot-sync-progress', content: "Starting live Whatnot API sync for {$connections->count()} channels…\n", replace: true);
        foreach ($connections as $connection) {
            $channelId = (int) $connection->whatnot_channel_id;
            $lock = \Illuminate\Support\Facades\Cache::lock('whatnot-api-sync:'.$channelId, 1800);
            if (! $lock->get()) {
                $failures[] = "Channel {$channelId} is already syncing";
                $this->stream(to: 'today-whatnot-sync-progress', content: "Channel {$channelId}: another sync is running.\n");
                continue;
            }
            try {
                $this->stream(to: 'today-whatnot-sync-progress', content: "Channel {$channelId}: quick sync: recent shows, orders, items, shipments and analytics…\n");
                $result = $sync->run($connection, 1, dryRun: false,
                    log: function (string $line) use ($channelId): void {
                        $this->stream(to: 'today-whatnot-sync-progress', content: "Channel {$channelId}: {$line}\n");
                    }, only: ['shows', 'orders', 'items', 'shipments', 'analytics'], analyticsLimit: 12);
                if (! empty($result['errors'])) {
                    $failures[] = "Channel {$channelId}: ".implode('; ', $result['errors']);
                } else {
                    $completed++;
                }
            } catch (\Throwable $e) {
                report($e);
                $failures[] = "Channel {$channelId}: sync failed";
            } finally {
                $lock->release();
            }
        }
        $this->stream(to: 'today-whatnot-sync-progress', content: "Finished: {$completed}/{$connections->count()} channels successful.\n");
        $this->resetData();
        Notification::make()->title($failures ? 'Whatnot sync completed with issues' : 'Whatnot sync complete')
            ->body($failures ? implode(' | ', $failures) : 'Fresh API data has been imported. Analytics not yet published by Whatnot will remain pending.')
            ->color($failures ? 'warning' : 'success')->send();
    }

    public function retryShowAnalytics(int $showId): void
    {
        abort_unless(auth()->user()?->isOwner(), 403);
        $show = Show::query()->inChannelContext()->find($showId);
        if (! $show) {
            Notification::make()->title('That show is not in the channel you are viewing')->warning()->send();
            return;
        }
        if (! $show->canRetryAnalyticsManually()) {
            Notification::make()->title('This show has not ended yet')
                ->body('Analytics cannot be requested for a live, upcoming or cancelled show. Check the show schedule and Whatnot status.')->warning()->send();
            return;
        }
        if (! $show->whatnot_show_id || ! $show->whatnot_channel_id) {
            Notification::make()->title('This show needs its Whatnot ID and channel before retrying')->warning()->send();
            return;
        }
        // Expose queue state immediately; the worker will replace it with the actual API attempt time.
        $meta = is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
        $meta['_analytics_queued_at'] = now()->toIso8601String();
        $show->raw_import_payload = $meta;
        $show->save();
        \App\Jobs\RetryShowAnalytics::dispatch($show->id, true);
        Notification::make()->title('Analytics retry queued')->body('The Whatnot API check has been queued. Analytics will appear once Whatnot generates them and the queue worker processes the job.')->success()->send();
    }

    private function canReservePacking(Show $show): bool
    {
        return \App\Support\FulfillmentAccess::moduleEnabled()
            && \App\Support\FulfillmentAccess::isManager(auth()->user())
            && $show->is_operational && !$show->fulfillment_ended_at
            && $show->scheduleStateAt(\App\Support\BusinessTime::local()) === 'upcoming'
            && !$show->fulfillment_runs_count;
    }

    #[Computed]
    public function packingAssignmentOptions(): array
    {
        if (!\App\Support\FulfillmentAccess::moduleEnabled() || !\App\Support\FulfillmentAccess::isManager(auth()->user())) return [];
        return \App\Models\User::query()->whereHas('roles',fn($q)=>$q->whereIn('name',['fulfillment','fulfillment_admin']))
            ->orderBy('name')->get()->filter(fn($user)=>\App\Support\FulfillmentAccess::isMember($user))->pluck('name','id')->all();
    }

    public function dropPackingAssignment(int $showId, ?int $workerId): void
    {
        abort_unless(static::canAccess() && \App\Support\FulfillmentAccess::isManager(auth()->user()),403);
        $show = Show::query()->inChannelContext()->findOrFail($showId);
        app(\App\Services\FulfillmentRunService::class)->reserveShow($show,$workerId,auth()->user());
        $this->resetData();
        Notification::make()->title('Packing assignment saved')->success()->send();
    }

    public function reservePackingAction(): Action
    {
        return Action::make('reservePacking')
            ->label('Assign Fulfillment')
            ->modalHeading('Assign fulfillment worker')
            ->modalDescription('Choose one worker for this show. Packing becomes available after the show ends. Leave empty to use the shared pool.')
            ->modalSubmitActionLabel('Save assignment')
            ->fillForm(function (array $arguments): array {
                abort_unless(\App\Support\FulfillmentAccess::isManager(auth()->user()),403);
                $show = Show::query()->inChannelContext()->withCount('fulfillmentRuns')->findOrFail((int)($arguments['id'] ?? 0));
                abort_unless($this->canReservePacking($show),403);
                return ['worker_id'=>$show->fulfillmentUsers()->first()?->id];
            })
            ->schema([
                Select::make('worker_id')->label('Fulfillment worker')->placeholder('Shared packing pool')
                    ->options(fn()=>$this->packingAssignmentOptions)
                    ->searchable()->nullable(),
            ])
            ->action(function(array $arguments,array $data): void {
                $show = Show::query()->inChannelContext()->findOrFail((int)($arguments['id'] ?? 0));
                app(\App\Services\FulfillmentRunService::class)->reserveShow($show,filled($data['worker_id'] ?? null)?(int)$data['worker_id']:null,auth()->user());
                $this->resetData();
                Notification::make()->title('Packing assignment saved')->success()->send();
            });
    }

    private function canAssignScheduledStreamers(Show $show): bool
    {
        $actor = auth()->user();
        return (bool) ($actor && static::canAccess()
            && ($actor->isOwner() || $actor->hasAnyRole(['admin','super_admin']) || $actor->isShowSupervisor())
            && $show->is_operational && !$show->fulfillment_ended_at
            && $show->scheduleStateAt(\App\Support\BusinessTime::local()) === 'upcoming');
    }

    public function assignScheduledStreamersAction(): Action
    {
        return Action::make('assignScheduledStreamers')
            ->label('Assign Streamers')
            ->modalHeading('Assign streamers to show')
            ->modalDescription('Change the internal streamer assignment. The Whatnot date and time stay unchanged.')
            ->modalSubmitActionLabel('Save assignment')
            ->fillForm(function(array $arguments): array {
                $show = Show::query()->inChannelContext()->findOrFail((int)($arguments['id'] ?? 0));
                abort_unless($this->canAssignScheduledStreamers($show),403);
                return ['streamers'=>$show->streamers()->pluck('streamers.id')->all(),
                    'primary_id'=>$show->streamers()->wherePivot('is_primary',true)->first()?->id];
            })
            ->schema([
                Select::make('streamers')->label('Assigned streamers')->multiple()->searchable()
                    ->options(fn()=>Streamer::query()->inChannelContext()->streamers()->selectableForWork()->orderBy('name')->pluck('name','id')),
                Select::make('primary_id')->label('Primary streamer (optional)')->searchable()->nullable()
                    ->options(fn()=>Streamer::query()->inChannelContext()->streamers()->selectableForWork()->orderBy('name')->pluck('name','id')),
            ])
            ->action(function(array $arguments,array $data): void {
                $data = validator($data,['streamers'=>'nullable|array|max:20','streamers.*'=>'integer|distinct|exists:streamers,id','primary_id'=>'nullable|integer|exists:streamers,id'])->validate();
                DB::transaction(function () use ($arguments,$data) {
                    $show = Show::query()->inChannelContext()->lockForUpdate()->findOrFail((int)($arguments['id'] ?? 0));
                    abort_unless($this->canAssignScheduledStreamers($show),403);
                    if ($show->orders()->exists() || $show->shipments()->exists() || $show->payouts()->exists()
                        || $show->streamerLogEntry()->exists() || $show->fulfillmentRuns()->exists()) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['streamers'=>'This show has operational records. Use the existing correction workflow.']);
                    }
                    $ids = array_map('intval',$data['streamers'] ?? []);
                    abort_unless(Streamer::query()->inChannelContext()->streamers()->selectableForWork()->whereKey($ids)->count() === count($ids),422);
                    $primary = filled($data['primary_id'] ?? null) ? (int)$data['primary_id'] : ($ids[0] ?? null);
                    if ($primary !== null && !in_array($primary,$ids,true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['primary_id'=>'Choose a primary streamer from the assigned streamers.']);
                    }
                    $before = $show->streamers()->get()->mapWithKeys(fn($s)=>[$s->id=>['is_primary'=>(bool)$s->pivot->is_primary]])->all();
                    $after = collect($ids)->mapWithKeys(fn($id)=>[$id=>['is_primary'=>$id===$primary]])->all();
                    $show->streamers()->sync($after);
                    if ($before != $after) \App\Models\ShowChangeLog::logChange($show,'streamer_assignment',$before,$after,'manual');
                });
                $this->resetData();
                Notification::make()->title('Streamer assignment saved')->success()->send();
            });
    }

    public function assignStreamer(int $showId, int $streamerId): void
    {
        abort_unless(auth()->user()?->canManageShows(), 403);
        $show = Show::query()->inChannelContext()->findOrFail($showId);
        $streamer = Streamer::query()->inChannelContext()->streamers()->selectableForWork()->findOrFail($streamerId);
        $show->streamers()->sync([$streamer->id => ['is_primary' => true]]);
        Notification::make()->title('Streamer assigned')->body($streamer->name.' → '.$show->title)->success()->send();
        $this->resetData();
    }

    public function showUrl(int $id): string { return ShowResource::getUrl('view', ['record' => $id]); }
    public function editUrl(int $id): string { return ShowResource::getUrl('edit', ['record' => $id]); }

    public function isShowDue(Show $s): bool
    {
        if ($s->show_date?->isFuture()) return false;
        if ($s->show_date?->isToday() && $s->start_time && $s->start_time->isFuture()) return false;
        return true;
    }

    public function requestFormSubmission($id): void
    {
        $s = Show::with('streamers.user')->findOrFail((int) $id);
        if (! $this->isShowDue($s)) { Notification::make()->title('Show has not happened yet')->warning()->send(); return; }
        \App\Services\Notifier::send('report_submission_requested', new \App\Notifications\VortexAlert(
            event: 'report_submission_requested',
            title: 'Show report requested',
            body: "Please submit the end-of-stream report for \"{$s->title}\".",
            tone: 'warning',
            links: ['Open my dashboard' => DashboardImproved::getUrl()],
        ), $s->streamers->pluck('user'));
        Notification::make()->title('Submission request sent')->success()->send();
        $this->resetData();
    }

    public function requestFormResubmission($id): void
    {
        $s = Show::findOrFail((int) $id);
        $l = $s->streamerLogEntry;
        if (! $l) { Notification::make()->title('Error')->body('No log entry found for this show')->danger()->send(); return; }
        $l->sendBackToStreamer('Admin requested changes to your submission.');
        Notification::make()->title('Change request sent')->success()->send();
        $this->resetData();
    }

    public function deleteShow(int $id): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $s = Show::findOrFail($id);
        DB::transaction(function () use ($s) {
            foreach (['shipments', 'whatnot_show_orders', 'show_ingestion_logs', 'show_change_logs', 'deduction_requests', 'payouts', 'shipping_surcharges', 'show_reopening_requests', 'streamer_log_entries'] as $t) if (Schema::hasTable($t) && Schema::hasColumn($t, 'show_id')) DB::table($t)->where('show_id', $s->id)->delete();
            foreach (['show_streamer', 'show_fulfillment_user'] as $t) if (Schema::hasTable($t) && Schema::hasColumn($t, 'show_id')) DB::table($t)->where('show_id', $s->id)->delete();
            $s->delete();
        });
        Notification::make()->title('Show deleted')->success()->send();
        $this->resetData();
    }
}
