<x-filament-panels::page>
@php
    $manager = $this->isManager();
    $tz = \App\Support\BusinessTime::zone();
@endphp
@if ($manager)
    @include('fulfillment.motion')
@endif
<div class="vxf vx-pool" wire:poll.30s>
    <header class="vxf-head">
        <div><h1>Fulfillment</h1><p>{{ $manager ? 'Assign a ready show directly to a worker, or leave it available for anyone to claim.' : 'Select a ready show to start packing. No shift or manager assignment is required.' }}</p></div>
        @if ($manager)
            <div class="vxf-actions vxf-head-actions">
                @if ($this->signoffQueue->isNotEmpty())
                    <div class="vx-pool-signpick" x-data>
                        <button type="button" class="vxf-btn vxf-btn--sm" x-on:click="$refs.signoffPicker.showModal()" aria-haspopup="dialog" title="Choose a finished show to review"><x-heroicon-o-check-badge /> Sign-offs <span class="vxf-signq__count">{{ $this->signoffQueue->count() }}</span></button>
                        <dialog x-ref="signoffPicker" wire:key="fulfillment-signoff-picker" wire:ignore.self class="vx-pool-signpick__dialog" aria-labelledby="vx-pool-signpick-heading" x-on:click.self="$refs.signoffPicker.close()">
                            <header class="vx-pool-signpick__header">
                                <div><h2 id="vx-pool-signpick-heading">Ready for sign-off</h2><p>Choose the show you want to review.</p></div>
                                <button type="button" class="vxf-iconbtn" x-on:click="$refs.signoffPicker.close()" aria-label="Close sign-off list" autofocus><x-heroicon-o-x-mark /></button>
                            </header>
                            <ul class="vx-pool-signpick__list">
                                @foreach ($this->signoffQueue as $pending)
                                    <li wire:key="pending-signoff-{{ $pending->id }}">
                                        <div class="vx-pool-signpick__info">
                                            <strong>{{ $pending->show?->title ?? 'Show #' . $pending->show_id }}</strong>
                                            <span>{{ $pending->station?->name ?? 'No station' }} · {{ $pending->completed_packages }} packages · {{ $pending->packers->pluck('name')->join(', ') ?: 'Unassigned' }}</span>
                                            @if ($pending->finished_at)<span>Finished {{ $pending->finished_at->diffForHumans() }}</span>@endif
                                            @if ($pending->open_flags_count)<span class="vx-pool-signpick__issue">{{ $pending->open_flags_count }} open {{ \Illuminate\Support\Str::plural('issue', $pending->open_flags_count) }}</span>@endif
                                        </div>
                                        <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--primary" x-on:click="$refs.signoffPicker.close(); $wire.openSignoff({{ $pending->id }})">Review</button>
                                    </li>
                                @endforeach
                            </ul>
                        </dialog>
                    </div>
                @endif
                <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--primary" x-on:click="$dispatch('vxf-assign', {})"><x-heroicon-o-plus /> Assign Show</button>
                <a class="vxf-btn vxf-btn--sm" href="{{ route('fulfillment.whiteboard') }}" target="_blank" rel="noopener"><x-heroicon-o-tv /> TV Whiteboard</a>
            </div>
        @endif
    </header>

    @unless ($manager)
        {{-- A packer's show in progress: one button back to it. --}}
        @php $mine = $this->myWork; $current = $mine['current']; @endphp
        @if ($current)
            @php
                $label = ['ready' => 'Start packing', 'paused' => 'Resume packing'][$current->status] ?? 'Continue packing';
                $boardUrl = \App\Filament\Pages\FulfillmentStationBoard::getUrl(array_filter(['run' => $current->id, 'station' => $current->station_id]));
            @endphp
            <section class="vxf-card vx-pool-mine" aria-labelledby="vx-pool-mine-title">
                <div class="vx-pool-mine__text">
                    <p class="vxf-eyebrow">{{ ['ready' => 'Ready for you', 'paused' => 'Paused'][$current->status] ?? 'Packing now' }}{{ $current->station ? ' · ' . $current->station->name : '' }}</p>
                    <h2 id="vx-pool-mine-title">{{ $current->show?->title ?? 'Show' }}</h2>
                    <p class="vxf-sub">{{ collect([$current->show?->channel?->name, $current->show?->show_date ? 'streamed ' . $current->show->show_date->format('M j') : null, $current->pkg_total ? $current->pkg_packed . ' of ' . $current->pkg_total . ' packages packed' : null])->filter()->join(' · ') }}</p>
                </div>
                <a class="vxf-btn vxf-btn--primary vxf-btn--lg" href="{{ $boardUrl }}">{{ $label }}@if ($mine['buyer']) · buyer {{ $mine['buyer']->letter }}@endif <x-heroicon-o-arrow-right /></a>
            </section>
        @endif
    @endunless

    @if ($manager)
        @if (count($this->needsYou))
            <section class="vxf-needs" aria-labelledby="vxf-needs-title">
                <h2 id="vxf-needs-title"><x-heroicon-o-bell-alert /> Needs you now <span>{{ count($this->needsYou) }}</span></h2>
                <div class="vxf-needs__list">
                    @foreach ($this->needsYou as $n)
                        <div class="vxf-need is-{{ $n['tone'] }}">
                            <i><x-filament::icon :icon="$n['icon']" /></i>
                            <div><b>{{ $n['title'] }}</b><span>{{ $n['sub'] }}</span></div>
                            @if ($n['kind'] === 'signoff')
                                <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--primary" wire:click="openSignoff({{ $n['value'] }})">{{ $n['action'] }}</button>
                            @elseif ($n['kind'] === 'assign')
                                <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--primary" x-on:click="$dispatch('vxf-assign', {{ \Illuminate\Support\Js::from($n['value']) }})">{{ $n['action'] }}</button>
                            @else
                                <a class="vxf-btn vxf-btn--sm" href="{{ $n['value'] }}">{{ $n['action'] }}</a>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @else
            <section class="vxf-needs is-clear"><h2><x-heroicon-o-check-circle /> Nothing needs you right now</h2><span class="vxf-sub">Sign-offs, issues, unassigned shows and long pauses show up here.</span></section>
        @endif

        @island(name: 'stats')
        @php
            $stats = $this->stats;
            $shipments = \App\Filament\Pages\ShipmentOverview::canAccess() ? \App\Filament\Pages\ShipmentOverview::getUrl() : null;
        @endphp
        <div class="vxf-island" wire:poll.visible.90s data-vxf-pulse x-data x-on:vxf-pulse.window="vxfPulseRefresh($el, $wire, 'stats')">
        <section class="vxf-stats" aria-label="Today at a glance">
            @foreach (array_filter([
                ['Active stations', $stats['stations_active'] . ' / ' . $stats['stations_total'], 'packing now', 'heroicon-o-squares-2x2', null],
                ['Ready to pack', $stats['ready'], \Illuminate\Support\Str::plural('show', $stats['ready']), 'heroicon-o-inbox-stack', null],
                ['Packed today', $stats['completed_today'], null, 'heroicon-o-cube', null],
                $shipments ? ['In transit', $stats['in_transit'], 'last 30 days', 'heroicon-o-truck', $shipments] : null,
                $shipments ? ['Delivered', $stats['delivered'], 'last 30 days', 'heroicon-o-check-badge', $shipments] : null,
                ['Open issues', $stats['issues'], null, 'heroicon-o-exclamation-triangle', \App\Filament\Pages\FulfillmentActivity::getUrl(['tab' => 'issues'])],
            ]) as [$label, $value, $sub, $icon, $href])
                @if ($href)<a class="vxf-card vxf-stat vxf-stat--link" href="{{ $href }}">@else<div class="vxf-card vxf-stat">@endif
                    <span class="vxf-stat__icon" aria-hidden="true"><x-dynamic-component :component="$icon" /></span>
                    <div>
                        <p class="vxf-stat__label">{{ $label }}</p>
                        <p class="vxf-stat__value vxf-num" x-data x-init="window.vxfCountUp && vxfCountUp($el)">{{ $value }}</p>
                        @if ($sub)<span class="vxf-stat__sub">{{ $sub }}</span>@endif
                    </div>
                @if ($href)</a>@else</div>@endif
            @endforeach
        </section>
        </div>
        @endisland

        {{-- The floor at a glance: every active station and what is on it. --}}
        @island(name: 'floor')
        @php
            $manager = $this->isManager();
            $tz = \App\Support\BusinessTime::zone();
        @endphp
        <div class="vxf-island" wire:poll.visible.90s data-vxf-pulse x-data x-on:vxf-pulse.window="vxfPulseRefresh($el, $wire, 'floor')">
        <section class="vxf-card vxf-floor" id="vxf-stations-panel" aria-labelledby="vxf-stations" x-data="{ status: 'all' }">
            <div class="vxf-card__head">
                <h2 id="vxf-stations">Packing Stations <span class="vxf-pill vxf-pill--packing">Live</span></h2>
                <div class="vxf-status-filters" role="group" aria-label="Filter stations by status">
                    @foreach (['all' => 'All', 'packing' => 'Packing', 'hold' => 'On Hold', 'ready' => 'Ready', 'paused' => 'Paused', 'idle' => 'Idle'] as $key => $label)
                        <button type="button" class="vxf-tab" x-on:click="status = @js($key)" x-bind:aria-pressed="status === @js($key) ? 'true' : 'false'" x-bind:class="{ 'is-active': status === @js($key) }">{{ $label }} <span class="vxf-filter-count">{{ $key === 'all' ? $this->stations->count() : $this->stations->filter(fn ($item) => ($item['state'] === $key))->count() }}</span></button>
                    @endforeach
                </div>
            </div>
            <div class="vxf-card__body">
                <div class="vxf-carousel" x-data="{ more: false, check() { const t = $refs.track; if (t) this.more = t.scrollWidth > t.clientWidth + 4 }, go(d) { const t = $refs.track; t?.scrollBy({ left: d * t.clientWidth * .9, behavior: 'smooth' }) } }" x-init="$nextTick(() => { check(); if ($refs.track) new ResizeObserver(() => check()).observe($refs.track) })">
                <button type="button" class="vxf-carousel__arrow vxf-carousel__arrow--prev" x-show="more" x-cloak x-on:click="go(-1)" aria-label="Previous stations"><x-heroicon-o-chevron-left /></button>
                <div class="vxf-stations vxf-stations--track" x-ref="track">
                    @forelse ($this->stations as $row)
                        @php $run = $row['run']; $state = $row['state']; $show = $run?->show;
                            $done = (int) ($run->completed_packages ?? 0); $total = $run?->expected_packages;
                            $pct = $total ? min(100, round($done / max(1, $total) * 100)) : 0;
                            $tone = ['packing' => 'packing', 'hold' => 'hold', 'paused' => 'paused', 'ready' => 'ready'][$state] ?? 'idle'; @endphp
                        <article class="vxf-card vxf-station vxf-station--{{ $tone }}" wire:key="station-{{ $row['station']->id }}" x-show="status === 'all' || status === @js($state)">
                            <div class="vxf-station__top">
                                <span class="vxf-station__name">{{ $row['station']->name }}</span>
                                <span class="vx-pool-station-tags">
                                    <span class="vxf-pill vxf-pill--{{ $this->statusPill($state) }}">{{ $this->stateLabel($state) }}@if ($state === 'paused' && $run?->pause_reason) · {{ \App\Models\FulfillmentRun::pauseReasonLabel($run->pause_reason) }}@endif</span>
                                    <a class="vxf-station__tv" href="{{ route('fulfillment.whiteboard', ['station' => $row['station']->id]) }}" target="_blank" rel="noopener" title="Open {{ $row['station']->name }} on the TV whiteboard" aria-label="Open {{ $row['station']->name }} on the TV whiteboard"><x-heroicon-o-tv /></a>
                                </span>
                            </div>
                            @if ($run && $show)
                                <p class="vxf-station__show vx-pool-station-show"><x-show-cover :show="$show" :size="28" /><span>{{ $show->title }}</span></p>
                                <p class="vxf-station__meta">
                                    <span><x-heroicon-o-calendar /> {{ $show->show_date?->format('M j') }}{{ $show->start_time ? ', ' . $show->start_time->timezone($tz)->format('g:i A') : '' }}</span>
                                    <span><x-heroicon-o-user /> {{ ($run->packers->pluck('name')->join(', ')) ?: ($show->fulfillmentUsers->pluck('name')->join(', ') ?: 'No packer') }}</span>
                                </p>
                                <div class="vxf-station__mid">
                                    <span class="vxf-station__letter {{ $row['current'] ? '' : 'is-empty' }}" aria-label="{{ $row['current'] ? 'Current buyer ' . $row['current']->letter : 'No buyer selected' }}">{{ $row['current']?->letter ?? ($state === 'paused' ? '❚❚' : '–') }}</span>
                                    @include('fulfillment.ring', ['pct' => $pct, 'label' => $done . ' / ' . ($total ?? '?'), 'tone' => $tone, 'size' => 74])
                                </div>
                                @php $sp = $this->pace($run); @endphp
                                @if ($sp)<p class="vxf-station__pace"><x-heroicon-o-bolt /> {{ $sp['rate'] }}/hr @if ($sp['eta'])· ~{{ $sp['eta'] }} left @endif</p>@endif
                                <div class="vxf-station__foot">
                                    @if ($state === 'ready')
                                        <span class="vxf-station__next"><x-heroicon-o-clock /> Waiting to start</span>
                                    @elseif ($state === 'paused')
                                        <span class="vxf-station__next"><x-heroicon-o-pause /> Paused</span>
                                    @elseif ($row['next'])
                                        <span class="vxf-station__next">Next: <strong>{{ $row['next']->buyer_username }}</strong></span>
                                    @else
                                        <span class="vxf-station__next">Last buyer</span>
                                    @endif
                                    <span class="vxf-actions">
                                        @if ($manager && $state === 'ready')<button type="button" class="vxf-btn vxf-btn--sm" x-on:click="$dispatch('vxf-assign', {{ \Illuminate\Support\Js::from(['runId' => $run->id, 'title' => $show->title, 'users' => $show->fulfillmentUsers->pluck('id')->all(), 'station' => $row['station']->id]) }})">Assign</button>@endif
                                        <a class="vxf-btn vxf-btn--sm vxf-btn--icon" href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run' => $run->id]) }}" aria-label="Open {{ $row['station']->name }}" title="Open station"><x-heroicon-o-chevron-right /></a>
                                    </span>
                                </div>
                            @else
                                <div class="vxf-station__idle"><x-heroicon-o-inbox /><span>No show assigned</span></div>
                                <div class="vxf-station__foot vxf-actions">
                                    @if ($manager)
                                        <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--primary" x-on:click="$dispatch('vxf-assign', {{ \Illuminate\Support\Js::from(['station' => $row['station']->id]) }})"><x-heroicon-o-plus /> Assign show</button>
                                    @endif
                                    <a class="vxf-btn vxf-btn--sm" href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['station' => $row['station']->id]) }}">Open</a>
                                </div>
                            @endif
                        </article>
                    @empty
                        <p class="vxf-empty">No active stations. A fulfillment admin can add stations in Schedule &amp; Activity.</p>
                    @endforelse
                </div>
                <button type="button" class="vxf-carousel__arrow vxf-carousel__arrow--next" x-show="more" x-cloak x-on:click="go(1)" aria-label="More stations"><x-heroicon-o-chevron-right /></button>
                </div>
            </div>
        </section>
        </div>
        @endisland
    @endif

    <div class="vx-pool-toolbar">
        <div class="vxf-tabs vx-pool-tabs" role="tablist" aria-label="Packing status">
            @foreach(['ready'=>'Ready to Pack','mine'=>$manager?'Assigned Shows':'My Shows','upcoming'=>'Upcoming Assignments','completed'=>'Completed'] + ($manager?['issues'=>'Open Issues']:[]) as $key=>$label)
                <button type="button" role="tab" class="vxf-tab" wire:click="selectPoolTab('{{ $key }}')" aria-selected="{{ $poolTab===$key?'true':'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        <div class="vx-pool-actions">
            <label class="sr-only" for="vx-pool-length">Job length</label>
            <select id="vx-pool-length" class="vxf-select vx-pool-length" wire:model.live="jobs"><option value="all">All jobs</option><option value="slow">Long jobs</option><option value="quick">Quick jobs</option></select>
            <input class="vxf-input vx-pool-search" type="search" wire:model.live.debounce.300ms="queueSearch" aria-label="Search shows" placeholder="Search shows…">
        </div>
    </div>
    @if($manager)
        @include('filament.pages.partials.fulfillment-package-search')
    @endif
    @if($poolTab==='upcoming')
    <div class="vxf-card vx-pool-panel vxf-table-wrap">
        <table class="vxf-table vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Scheduled time</th><th>Assigned worker</th><th>Status</th></tr></thead>
            <tbody>
            @forelse($this->upcomingAssignments as $show)
                <tr wire:key="upcoming-{{ $show->id }}">
                    <td><strong>{{ $show->title }}</strong><small>#{{ $show->id }}</small></td>
                    <td data-label="Streamer / Channel">{{ $show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $show->channel?->name }}</small></td>
                    <td data-label="Scheduled time">{{ $show->show_date?->format('M j, Y') }}<small>{{ $show->start_time?->format('g:i A') ?? 'Time TBD' }}</small></td>
                    <td data-label="Assigned worker">{{ $show->fulfillmentUsers->pluck('name')->join(', ') }}</td>
                    <td data-label="Status"><span class="vxf-pill">Waiting for show to end</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="vx-pool-empty"><strong>No upcoming assignments.</strong><span class="vxf-sub">Shows assigned before they air show up here.</span></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @else
    <div class="vxf-card vx-pool-panel vxf-table-wrap">
        <table class="vxf-table vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Show ended</th><th>Orders / Shipments</th><th>Assigned to</th><th>Status / Time</th><th>Actions</th></tr></thead>
            <tbody>
            @forelse($this->poolRows as $run)
                @php $assigned=$run->show->fulfillmentUsers; @endphp
                @php $canPack=$manager || $assigned->contains('id',auth()->id()); @endphp
                <tr wire:key="pool-{{ $run->id }}" @class(['vxf-row--attention' => $run->open_flags_count])>
                    <td><strong>{{ $run->show->title }}</strong>@if($run->show->is_slow_pack)<small>Long job</small>@endif<small>#{{ $run->show_id }} · {{ $run->show->show_date?->format('M j, Y') }}</small></td>
                    <td data-label="Streamer / Channel">{{ $run->show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $run->show->channel?->name }}</small></td>
                    <td data-label="Show ended">{{ $run->show->fulfillment_ended_at?->timezone($tz)->format('M j, g:i A') ?? $run->show->end_time?->format('g:i A') ?? 'Not recorded' }}</td>
                    <td data-label="Orders / Shipments">{{ $run->order_count ?? 'Pending' }} / {{ $run->expected_packages ?? 'Pending' }}</td>
                    <td data-label="Assigned to">{{ ($poolTab==='completed'?$run->packers:$assigned)->pluck('name')->join(', ') ?: 'Available' }}</td>
                    <td data-label="Status / Time"><span class="vxf-pill vxf-pill--{{ $run->status }}">{{ \App\Models\FulfillmentRun::statusLabel($run->status) }}</span>
                    @if($run->started_at)<small>{{ intdiv($run->activeSeconds(),3600) }}h {{ intdiv($run->activeSeconds()%3600,60) }}m packing{{ $run->status==='ready'?' · previously started':'' }}</small>@endif
                    @if($run->open_flags_count)<small class="vx-pool-flags">{{ $run->open_flags_count }} open issues</small>@endif</td>
                    <td><div class="vx-pool-actions">
                    @if($run->status==='ready' && ($assigned->isEmpty() || $canPack))
                        <x-filament::button size="sm" wire:click="claimPoolRun({{ $run->id }})" wire:loading.attr="disabled">Start Packing</x-filament::button>
                    @endif
                    @if(in_array($run->status,['packing','paused']) && $canPack)
                        <x-filament::button size="sm" color="success" wire:click="finishPoolRun({{ $run->id }})" wire:confirm="Confirm all packing is finished?" wire:loading.attr="disabled">Finish Packing</x-filament::button>
                    @endif
                    @if(in_array($run->status,['ready','packing','paused']) && $canPack && $assigned->isNotEmpty())
                        <x-filament::button size="sm" color="gray" wire:click="releasePoolRun({{ $run->id }})" wire:confirm="Return this show to the shared pool?" wire:loading.attr="disabled">Return to Pool</x-filament::button>
                    @endif
                    @if($manager && $run->status==='ready')
                        <details><summary>{{ $assigned->isEmpty() ? 'Assign worker' : 'Change worker' }}</summary><select class="vxf-select" aria-label="Assign worker" wire:model="poolAssignees.{{ $run->id }}"><option value="">Choose worker</option>@foreach($this->teamOptions as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select><x-filament::button size="sm" wire:click="assignPoolRun({{ $run->id }})">Assign</x-filament::button></details>
                    @endif
                    @if($canPack && in_array($run->status,['packing','paused']))
                        <details><summary>Flag Issue</summary><textarea class="vxf-textarea" aria-label="Issue details" wire:model="poolIssues.{{ $run->id }}" placeholder="Describe the issue"></textarea><x-filament::button size="sm" color="danger" wire:click="flagPoolRun({{ $run->id }})">Report Issue</x-filament::button>@error('poolIssues.'.$run->id)<small>{{ $message }}</small>@enderror</details>
                    @endif
                    @if($manager && $run->status==='completed')
                        <button type="button" class="vxf-btn vxf-btn--sm" wire:click="openSignoff({{ $run->id }})">Review sign-off</button>
                    @endif
                    @if($canPack || $poolTab==='completed')
                        <a class="vxf-linkbtn" href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run'=>$run->id]) }}" wire:navigate>Details</a>
                    @endif
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="7" class="vx-pool-empty"><strong>No shows in this view.</strong><span class="vxf-sub">{{ $poolTab==='ready' ? 'Shows appear here once they end and are ready to pack.' : 'Try another tab or clear the search.' }}</span></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif

    @if ($manager)
        {{-- Today: what was packed, what waits for sign-off, issues and who is on shift. --}}
        <div class="vxf-today-grid vx-pool-today" id="vxf-today-panel">
            <div class="vxf-activity-col">
            @island(name: 'feed', lazy: $section !== 'today')
            @php $tz = \App\Support\BusinessTime::zone(); @endphp
            <div class="vxf-island" wire:poll.visible.90s data-vxf-pulse x-data x-on:vxf-pulse.window="vxfPulseRefresh($el, $wire, 'feed')">
            <section class="vxf-card" aria-labelledby="vxf-activity">
                <div class="vxf-card__head"><h2 id="vxf-activity">Live Activity</h2>
                    <a class="vxf-btn vxf-btn--sm" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab' => 'shows']) }}">Show logs</a></div>
                @if ($this->activity->isEmpty())
                    <p class="vxf-empty">Nothing packed yet today.</p>
                @else
                    <ul class="vxf-feed">
                        @foreach ($this->activity->take(5) as $e)
                            @php $kind = ['buyer_packed' => 'ok', 'item_verified' => 'ok', 'approved' => 'ok', 'finished' => 'brand', 'started' => 'brand', 'issue_flagged' => 'bad', 'issue_resolved' => 'ok', 'paused' => 'warn'][$e->type] ?? 'brand'; @endphp
                            <li class="vxf-feed__item vxf-feed__item--{{ $kind }}">
                                <span class="vxf-feed__icon" aria-hidden="true">@if ($e->buyer_letter)<b>{{ $e->buyer_letter }}</b>@elseif ($kind === 'bad')<x-heroicon-o-exclamation-triangle />@elseif ($kind === 'warn')<x-heroicon-o-pause />@else<x-heroicon-o-check />@endif</span>
                                <span class="vxf-feed__text"><strong title="{{ $e->buyer_username ?? $e->station?->name ?? 'Fulfillment' }}">{{ $e->buyer_username ?? $e->station?->name ?? 'Fulfillment' }}</strong> {{ ['buyer_packed' => 'packed', 'item_verified' => 'verified', 'issue_flagged' => 'issue flagged', 'issue_resolved' => 'issue resolved', 'started' => 'started packing', 'finished' => 'finished the show', 'paused' => 'paused', 'approved' => 'signed off', 'acknowledged' => 'confirmed done'][$e->type] ?? \App\Models\FulfillmentEvent::label($e->type) }}
                                    <span class="vxf-sub">{{ $e->station?->name }}{{ $e->user ? ' · ' . explode(' ', $e->user->name)[0] : '' }}</span></span>
                                <time class="vxf-sub vxf-num">{{ $e->created_at?->timezone($tz)->format('g:i A') }}</time>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            </div>
            @endisland
            </div>

            <aside class="vxf-summary-col vx-pool-summary">
                @island(name: 'side', lazy: $section !== 'today')
                @php
                    $stats = $this->stats;
                    $tz = \App\Support\BusinessTime::zone();
                    $initials = fn ($name) => collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');
                @endphp
                <div class="vxf-island vx-pool-summary" wire:poll.visible.90s data-vxf-pulse x-data x-on:vxf-pulse.window="vxfPulseRefresh($el, $wire, 'side')">
                @if ($this->signoffQueue->isNotEmpty())
                    <section class="vxf-card vxf-signq" aria-labelledby="vxf-signoff">
                        <div class="vxf-card__head">
                            <h2 id="vxf-signoff">Ready for sign-off</h2>
                            <span class="vxf-signq__count">{{ $this->signoffQueue->count() }}</span>
                        </div>
                        <ul class="vxf-list">
                            @foreach ($this->signoffQueue as $done)
                                <li>
                                    <span class="vxf-dot vxf-dot--ok" aria-hidden="true"><x-heroicon-o-check-badge /></span>
                                    <div class="vx-pool-grow">
                                        <strong title="{{ $done->show?->title }}">{{ $done->show?->title }}</strong>
                                        <span class="vxf-sub">{{ $done->completed_packages }} packages · {{ $done->acknowledged_at ? 'confirmed by ' . $done->acknowledger?->name : 'packed by ' . ($done->packers->pluck('name')->join(', ') ?: '—') }} · {{ $done->finished_at?->diffForHumans(short: true) }}@if ($done->open_flags_count) · <b class="vx-pool-issue">{{ $done->open_flags_count }} open {{ \Illuminate\Support\Str::plural('issue', $done->open_flags_count) }}</b>@endif</span>
                                    </div>
                                    <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--primary" wire:click="openSignoff({{ $done->id }})">Review</button>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @php $doneToday = $stats['completed_today']; $goal = $doneToday + $stats['remaining']; $todayPct = $goal ? min(100, round($doneToday / $goal * 100)) : 0; @endphp
                <section class="vxf-card vxf-today" aria-labelledby="vxf-today">
                    <div class="vxf-card__head"><h2 id="vxf-today">Packing progress today</h2><span class="vxf-num vxf-today__pct">{{ $todayPct }}%</span></div>
                    <div class="vxf-card__body">
                        <p class="vxf-today__count"><b class="vxf-num">{{ $doneToday }}</b> / {{ $goal }} packages</p>
                        <div class="vxf-bar vxf-bar--thick" role="progressbar" aria-valuenow="{{ $todayPct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Packed today"><span style="width: {{ $todayPct }}%"></span></div>
                        <p class="vxf-sub">{{ $stats['buyers_today'] }} buyers packed · {{ $stats['remaining'] }} packages left on open shows</p>
                    </div>
                </section>

                <section class="vxf-card" aria-labelledby="vxf-issues">
                    <div class="vxf-card__head">
                        <h2 id="vxf-issues">Open issues</h2>
                        <a class="vxf-btn vxf-btn--sm" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab' => 'issues']) }}">View all</a>
                    </div>
                    @if ($this->openIssues->isEmpty())
                        <p class="vxf-empty">No open issues.</p>
                    @else
                        <ul class="vxf-list">
                            @foreach ($this->openIssues->take(3) as $flag)
                                <li>
                                    <span class="vxf-dot vxf-dot--warn" aria-hidden="true"><x-heroicon-o-exclamation-triangle /></span>
                                    <div class="vx-pool-grow">
                                        <strong title="{{ \App\Services\FulfillmentFlagService::label($flag->type) }}">{{ \App\Services\FulfillmentFlagService::label($flag->type) }}</strong>
                                        @if ($flag->order_number) · Order {{ $flag->order_number }}@endif
                                        <span class="vxf-sub" title="{{ $flag->show?->title }}">{{ $flag->show?->title }}@if ($flag->buyer) · {{ $flag->buyer->letter }} · {{ $flag->buyer->buyer_username }}@endif</span>
                                    </div>
                                    <span class="vxf-sub vx-pool-nowrap">{{ $flag->created_at?->diffForHumans(short: true) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                <section class="vxf-card" aria-labelledby="vxf-schedule">
                    <div class="vxf-card__head">
                        <h2 id="vxf-schedule">Today's schedule</h2>
                        <a class="vxf-btn vxf-btn--sm" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab' => 'schedule']) }}">Schedule</a>
                    </div>
                    @if ($this->todayShifts->isEmpty())
                        <p class="vxf-empty">No shifts today.</p>
                    @else
                        <ul class="vxf-list">
                            @foreach ($this->todayShifts->take(3) as $shift)
                                <li>
                                    <span class="vxf-avatar" aria-hidden="true">{{ $initials($shift->user?->name) }}</span>
                                    <div class="vx-pool-grow"><strong title="{{ $shift->user?->name }}">{{ $shift->user?->name }}</strong>
                                        <span class="vxf-sub" title="{{ ($shift->station?->name ?? 'No station') . ($shift->shows->isNotEmpty() ? ' · ' . $shift->shows->pluck('title')->join(', ') : '') }}">{{ $shift->station?->name ?? 'No station' }}@if ($shift->shows->isNotEmpty()) · {{ $shift->shows->pluck('title')->join(', ') }}@endif</span></div>
                                    <span class="vxf-sub vxf-num vx-pool-nowrap">{{ $shift->starts_at->timezone($tz)->format('g:i A') }}–{{ $shift->ends_at->timezone($tz)->format('g:i A') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
                </div>
                @endisland
            </aside>
        </div>

        <p class="vx-pool-foot"><a class="vxf-linkbtn" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'issues']) }}" wire:navigate>Review issues and final sign-off</a></p>

        @include('fulfillment.assign-modal')

        @island(name: 'signoff')
            @include('fulfillment.signoff-review')
        @endisland
    @endif
</div>
</x-filament-panels::page>
