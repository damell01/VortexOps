<?php

namespace App\Filament\Resources\ShowResource\Pages;

use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\WhatnotChannel;
use App\Services\FeatureFlagService;
use App\Services\WhatnotScraper;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\MultiSelect;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class ListShows extends ListRecords
{
    use \App\Filament\Concerns\DownloadsTableCsv;

    protected static string $resource = ShowResource::class;

    protected ?array $statsMemo = null;
    protected ?array $operationsMemo = null;

    public function mount(): void
    {
        // Assistants follow the schedule: their All Shows link opens the
        // calendar (which has its own list view) rather than the table.
        if (auth()->user()?->isStreamerAssistant() && \App\Filament\Pages\Shows::canAccess() && ! request()->boolean('table')) {
            $this->redirect(\App\Filament\Pages\Shows::getUrl());
        }

        // Compatibility for bookmarks created before the correct Filament tab alias.
        if (request()->query('activeTab') === 'flagged' && auth()->user()?->canManageShows()) {
            $this->activeTab = 'flagged';
        }
        parent::mount();
    }

    public function getView(): string
    {
        return auth()->user()?->isStreamerAssistant()
            ? 'filament.resources.show-resource.pages.list-shows-assistant'
            : 'filament.resources.show-resource.pages.list-shows-command-center';
    }

    public function getSubheading(): ?string
    {
        if (auth()->user()?->isStreamerAssistant()) return 'All shows across every streamer and channel.';
        if ($this->activeTab === 'flagged' && auth()->user()?->canManageShows()) {
            return 'All shows needing channel attribution review, including historical imports. Use Confirm Channel in the row actions to choose the correct channel and clear the flag.';
        }

        return auth()->user()?->isStreamer()
            ? 'Your Whatnot schedule, recent shows, and show reports in one place.'
            : 'Shows Command Center — live operational work first; historical scraper data stays available in the table without creating tasks.';
    }

    public function getOperations(): array
    {
        if ($this->operationsMemo !== null) return $this->operationsMemo;

        // Command-center cards are work, not an archive. Historical imports stay
        // accessible in the table/History tab but never appear as fake actions.
        $base = fn () => ShowResource::getEloquentQuery()
            ->where('is_operational', true)
            ->with(['streamerLogEntry:id,show_id,status,approval_status,submitted_at', 'payouts:id,show_id,weekly_payout_batch_id,status'])
            ->whereNotIn('status', ['cancelled']);

        $nowTime = now()->format('H:i:s');

        $upcoming = $base()
            ->where(function ($q) use ($nowTime) {
                $q->whereDate('show_date', '>', today())
                    ->orWhere(function ($today) use ($nowTime) {
                        $today->whereDate('show_date', today())
                            ->where(function ($time) use ($nowTime) {
                                $time->whereNull('start_time')->orWhereTime('start_time', '>', $nowTime);
                            });
                    });
            })
            ->orderBy('show_date')
            ->orderBy('start_time')
            ->limit(10)
            ->get();

        $recent = $base()
            ->where(function ($q) use ($nowTime) {
                $q->whereDate('show_date', '<', today())
                    ->orWhere(function ($today) use ($nowTime) {
                        $today->whereDate('show_date', today())
                            ->where(function ($time) use ($nowTime) {
                                $time->whereNull('start_time')->orWhereTime('start_time', '<=', $nowTime);
                            });
                    });
            })
            ->orderByDesc('show_date')
            ->orderByDesc('start_time')
            ->limit(16)
            ->get();

        $needsAttention = collect();
        if (! auth()->user()?->isStreamer()) {
            $workflow = app(\App\Services\ShowWorkflowService::class);
            $needsAttention = $recent->filter(function (Show $show) use ($workflow) {
                $state = $workflow->stateFor($show);
                return ! in_array($state['key'], ['paid', 'payroll', 'payroll_ready'], true)
                    || $show->channel_attribution_suspect
                    || $show->financials_revised_after_lock;
            })->take(10)->values();
        }

        return $this->operationsMemo = [
            'upcoming' => $upcoming,
            'recent' => $recent,
            'needsAttention' => $needsAttention,
            'isStreamer' => auth()->user()?->isStreamer() && ! auth()->user()?->canManageShows(),
        ];
    }

    public function getStats(): array
    {
        if ($this->statsMemo !== null) return $this->statsMemo;

        // One aggregate query instead of five separate COUNT/SUM round trips.
        // Strip eager loads because KPI aggregation does not hydrate show relations.
        $stats = ShowResource::getEloquentQuery()
            ->setEagerLoads([])
            ->where('is_operational', true)
            ->whereNotIn('status', ['cancelled'])
            ->selectRaw("COUNT(*) as counted")
            ->selectRaw("COALESCE(SUM(gross_revenue), 0) as revenue")
            ->selectRaw("SUM(CASE WHEN status IN ('draft','mapping') THEN 1 ELSE 0 END) as active_count")
            ->selectRaw("SUM(CASE WHEN status IN ('reconciled','closed') THEN 1 ELSE 0 END) as completed_count")
            ->selectRaw("SUM(CASE WHEN status IN ('pending_review','pending_approval') THEN 1 ELSE 0 END) as pending_count")
            ->first();

        $active = (int) ($stats?->active_count ?? 0);
        $completed = (int) ($stats?->completed_count ?? 0);
        $pending = (int) ($stats?->pending_count ?? 0);
        $revenue = (float) ($stats?->revenue ?? 0);
        $counted = (int) ($stats?->counted ?? 0);
        $money = fn (float $v) => '$' . number_format($v, 2);

        return $this->statsMemo = [
            ['label' => 'Active Shows', 'value' => number_format($active), 'sub' => 'Live workflow', 'icon' => 'heroicon-o-signal', 'tone' => 'purple'],
            ['label' => 'Completed Shows', 'value' => number_format($completed), 'sub' => 'Operational history', 'icon' => 'heroicon-o-check-circle', 'tone' => 'green'],
            ['label' => 'Pending Submission', 'value' => number_format($pending), 'sub' => 'Awaiting review', 'icon' => 'heroicon-o-clock', 'tone' => 'amber'],
            ['label' => 'Operational Revenue', 'value' => $money($revenue), 'sub' => 'Live-workflow shows', 'icon' => 'heroicon-o-banknotes', 'tone' => 'blue'],
            ['label' => 'Avg Revenue', 'value' => $money($counted > 0 ? $revenue / $counted : 0), 'sub' => 'Operational show', 'icon' => 'heroicon-o-chart-bar', 'tone' => 'orange'],
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }

    public function getTabs(): array
    {
        if (auth()->user()?->isStreamerAssistant()) return ['all' => Tab::make('All shows')];
        $weekStart = now()->startOfWeek()->toDateString();
        $weekEnd   = now()->endOfWeek()->toDateString();

        $tabs = [
            'all' => Tab::make('All Shows')->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)),
            'needs_matching' => Tab::make('Needs Matching')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->where(function ($q) {
                    $q->whereNull('whatnot_channel_id')->orWhereDoesntHave('streamers');
                }))
                ->badge(Cache::remember('tab_badge:shows_needs_matching', 30, fn () => Show::where('is_operational', true)->where(function ($q) { $q->whereNull('whatnot_channel_id')->orWhereDoesntHave('streamers'); })->count()))
                ->badgeColor('warning'),
            'needs_report' => Tab::make('Needs Report')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->whereDate('show_date','<=',today())->whereDoesntHave('streamerLogEntry')->whereHas('streamers', fn ($s) => $s->where('streamer_type', '!=', 'remote'))->whereNotIn('status',['cancelled']))
                ->badge(Cache::remember('tab_badge:shows_needs_report', 30, fn () => Show::where('is_operational', true)->whereDate('show_date','<=',today())->whereDoesntHave('streamerLogEntry')->whereHas('streamers', fn ($s) => $s->where('streamer_type', '!=', 'remote'))->whereNotIn('status',['cancelled'])->count()))
                ->badgeColor('warning'),
            'admin_review' => Tab::make('Admin Review')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->whereHas('streamerLogEntry', fn ($q) => $q->whereNotNull('submitted_at')->where(function ($x) { $x->whereNull('approval_status')->orWhere('approval_status','!=','approved'); })))
                ->badgeColor('info'),
            'upcoming' => Tab::make('Upcoming')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->whereDate('show_date','>=',today())->whereNotIn('status',['cancelled'])),
            'completed' => Tab::make('Completed')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->whereDate('show_date','<',today())->where(function ($q) { $q->where('analytics_sync_status','complete')->orWhere('show_duration','>',0)->orWhere('gross_revenue','>',0); })->whereNotIn('status',['cancelled'])),
            'analytics_refresh' => Tab::make('Needs Analytics')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->whereDate('show_date','<=',today()->subDay())->whereNotIn('status',['cancelled'])->missingAnalytics())
                ->badgeColor('danger'),
        ];
        if (auth()->user()?->canManageShows()) {
            $historical = Cache::remember('tab_badge:shows_historical', 30, fn () => Show::where('is_operational', false)->count());
            if ($historical > 0) {
                $tabs['historical'] = Tab::make('Historical')
                    ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', false))
                    ->badge($historical)
                    ->badgeColor('gray');
            }

            // Keep the review queue available even when it is empty.
            $tabs['flagged'] = Tab::make('Channel Review')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('channel_attribution_suspect', true))
                ->badge(fn () => ShowResource::getEloquentQuery()->where('channel_attribution_suspect', true)->count())
                ->badgeColor('danger');

            $revised = Cache::remember('tab_badge:shows_financials_revised', 30, fn () => Show::where('is_operational', true)->where('financials_revised_after_lock', true)->count());
            if ($revised > 0) {
                $tabs['revised'] = Tab::make('Financials Revised')
                    ->modifyQueryUsing(fn (Builder $query) => $query->where('is_operational', true)->where('financials_revised_after_lock', true))
                    ->badge($revised)->badgeColor('danger');
            }
        }

        return $tabs;
    }

    #[\Livewire\Attributes\On('open-show')]
    public function openShowLog(Show $show): void
    {
        $this->dispatch('open-show', $show);
    }

    protected function getHeaderActions(): array
    {
        if (auth()->user()?->isStreamerAssistant()) return [];

        return [
            CreateAction::make()->label('Add Show Manually')->visible(fn () => auth()->user()?->canManageShows() ?? false),

            Action::make('schedule_show')
                ->label('📅 Schedule Future Show')
                ->icon('heroicon-o-calendar-days')
                ->color('success')
                ->visible(fn () => auth()->user()?->canManageShows() ?? false)
                ->form([
                    Grid::make(2)->schema([
                        DatePicker::make('show_date')->label('Show Date')->required()->minDate(now()->startOfDay())->columnSpan(1),
                        TimePicker::make('start_time')->label('Start Time (Optional)')->columnSpan(1),
                        TextInput::make('title')->label('Show Title')->placeholder('e.g., Upcoming Break #50')->maxLength(255)->columnSpan(2),
                        Select::make('whatnot_channel_id')->label('Channel (Optional)')->options(WhatnotChannel::where('status', 'active')->pluck('name', 'id'))->searchable()->nullable()->columnSpan(1),
                        TimePicker::make('end_time')->label('End Time (Optional)')->columnSpan(1),
                        MultiSelect::make('streamers')->label('Streamers')->options(Streamer::query()->streamers()->selectableForWork()->orderBy('name')->pluck('name', 'id'))->preload()->searchable()->columnSpan(2)->helperText('Who will be streaming this show?'),
                    ]),
                ])
                ->action(function (array $data): void {
                    $ids = array_values(array_unique(array_map('intval', $data['streamers'] ?? [])));
                    abort_if(Streamer::query()->streamers()->selectableForWork()->whereKey($ids)->count() !== count($ids), 422, 'Select active streamers with user accounts.');
                    $show = Show::create([
                        'show_date' => $data['show_date'],
                        'start_time' => $data['start_time'] ?? null,
                        'end_time' => $data['end_time'] ?? null,
                        'title' => filled($data['title'] ?? null)
                            ? $data['title']
                            : 'Show on ' . \Illuminate\Support\Carbon::parse($data['show_date'])->format('M d, Y'),
                        'whatnot_channel_id' => $data['whatnot_channel_id'] ?? null,
                        'status' => 'draft',
                        'import_source' => 'manual',
                        'created_by' => auth()->id(),
                    ]);
                    if (!empty($data['streamers'])) $show->streamers()->attach($data['streamers']);
                    Notification::make()->title('Show scheduled successfully!')->body("'{$show->title}' is set for {$show->show_date->format('M d, Y')}.")->success()->send();
                    $this->redirect(route('filament.admin.resources.shows.view', $show));
                }),

            Action::make('import_whatnot')
                ->label('Import from Whatnot')->icon('heroicon-o-arrow-down-tray')->color('info')
                ->visible(fn () => auth()->user()?->isAdmin() && FeatureFlagService::enabled('whatnot_import') && ! empty(config('vortex.whatnot.email')) && ! empty(config('vortex.whatnot.password')))
                ->requiresConfirmation()
                ->modalHeading('Import Shows from Whatnot')
                ->modalDescription('This runs the Whatnot scraper. Existing shows are matched by Whatnot show ID and updated, not duplicated. Older newly discovered shows are retained as Historical instead of being added to the live work queue.')
                ->modalSubmitActionLabel('Run Import')
                ->action(function () {
                    try {
                        $result = app(WhatnotScraper::class)->importAllEnabledChannels(limit: (int) config('vortex.whatnot.limit', 50));
                        $channelNote = $result['channels'] > 1 ? " across {$result['channels']} channels" : '';
                        $summary = "{$result['created']} created, {$result['updated']} updated, {$result['skipped']} skipped{$channelNote}.";
                        $notice = Notification::make()->body($summary . (empty($result['errors']) ? '' : ' Errors: ' . implode(' | ', $result['errors'])));
                        if (! empty($result['errors'])) $notice->title('Whatnot import finished with errors')->warning();
                        else $notice->title('Whatnot import complete')->success();
                        $notice->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Whatnot import failed')->body($e->getMessage())->danger()->send();
                    }
                }),

            Action::make('detect_streamers_all')
                ->label('Detect Streamers')->icon('heroicon-o-user-circle')->color('gray')->visible(fn () => auth()->user()?->canManageShows())
                ->requiresConfirmation()->modalHeading('Detect Streamers')
                ->modalDescription('Matches active operational shows with no streamer against the active streamer roster. Historical scraper rows are ignored.')
                ->modalSubmitActionLabel('Run Detection')
                ->action(function () {
                    $shows = Show::where('is_operational', true)->whereDoesntHave('streamers')->get();
                    $matched = 0;
                    foreach ($shows as $show) {
                        $suggestions = $show->detectStreamers();
                        if (collect($suggestions)->contains('confidence', 'high')) $matched++;
                    }
                    Notification::make()->title('Streamer detection complete')->body("{$matched} of {$shows->count()} unmapped operational show(s) matched.")->success()->send();
                }),

            Action::make('export_excel')->label('Export Excel')->icon('heroicon-o-arrow-down-tray')->color('gray')->visible(fn () => auth()->user()?->isAdmin())->url(fn () => route('export.shows'))->openUrlInNewTab(),
        ];
    }
}
