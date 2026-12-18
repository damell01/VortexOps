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
        <div><h1>Fulfillment</h1><p>{{ $manager ? 'Assign a ready show directly to a worker, or leave it available for anyone to claim.' : 'Claim any available show, then start packing when you are ready.' }}</p></div>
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
                                            <span>{{ $pending->completed_packages }} packages · {{ $pending->packers->pluck('name')->join(', ') ?: 'Unassigned' }}</span>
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
            </div>
        @endif
    </header>

    @unless ($manager)
        {{-- A packer's show in progress: one button back to it. --}}
        @php $mine = $this->myWork; $current = $mine['current']; @endphp
        @if ($current)
            @php
                $label = ['ready' => 'Start packing', 'paused' => 'Resume packing'][$current->status] ?? 'Continue packing';
                $boardUrl = \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run' => $current->id]);
            @endphp
            <section class="vxf-card vx-pool-mine" aria-labelledby="vx-pool-mine-title">
                <div class="vx-pool-mine__text">
                    <p class="vxf-eyebrow">{{ ['ready' => 'Ready for you', 'paused' => 'Paused'][$current->status] ?? 'Packing now' }}</p>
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
                            @else
                                <a class="vxf-btn vxf-btn--sm" href="{{ $n['value'] }}">{{ $n['action'] }}</a>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @else
            <section class="vxf-needs is-clear"><h2><x-heroicon-o-check-circle /> Nothing needs you right now</h2><span class="vxf-sub">Sign-offs, issues and long pauses show up here.</span></section>
        @endif

        @island(name: 'stats')
        @php
            $stats = $this->stats;
            $shipments = \App\Filament\Pages\ShipmentOverview::canAccess() ? \App\Filament\Pages\ShipmentOverview::getUrl() : null;
        @endphp
        <div class="vxf-island" wire:poll.visible.90s data-vxf-pulse x-data x-on:vxf-pulse.window="vxfPulseRefresh($el, $wire, 'stats')">
        <section class="vxf-stats" aria-label="Today at a glance">
            @foreach (array_filter([
                ['Packing now', $stats['packing_active'], 'shows in progress', 'heroicon-o-archive-box', null],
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

    @endif

    <div class="vx-pool-toolbar">
        <div class="vxf-tabs vx-pool-tabs" role="tablist" aria-label="Packing status">
            @foreach(['ready'=>'Ready to Pack','mine'=>$manager?'Assigned Shows':'My Shows','upcoming'=>$manager?'Show Schedule':'Upcoming Assignments','completed'=>'Completed'] + ($manager?['issues'=>'Open Issues']:[]) as $key=>$label)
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
    @if($manager)
        <section class="vxf-card" style="padding:12px" aria-label="Fulfillment team">
            <h2>Assign scheduled shows</h2>
            <p class="vxf-sub">Drag a worker onto a show, or use its assignment menu. The show already has its scheduled date and time.</p>
            <div class="vx-pool-actions" style="flex-wrap:wrap" x-data>
                @foreach($this->team as $worker)
                    <span class="vxf-btn vxf-btn--sm" draggable="true" style="cursor:grab" x-on:dragstart="$event.dataTransfer.setData('text/plain', '{{ $worker['id'] }}'); $event.dataTransfer.effectAllowed = 'move'">{{ $worker['name'] }}</span>
                @endforeach
            </div>
        </section>
    @endif
    <div class="vxf-card vx-pool-panel vxf-table-wrap">
        <table class="vxf-table vx-pool-table">
            <thead><tr><th>Show</th><th>Streamer / Channel</th><th>Scheduled time</th><th>Assigned worker</th><th>Status</th>@if($manager)<th>Assign worker</th>@endif</tr></thead>
            <tbody>
            @forelse($this->upcomingAssignments as $show)
                <tr wire:key="upcoming-{{ $show->id }}" @if($manager) x-data="{ over: false }" x-on:dragover.prevent="over = true" x-on:dragleave="over = false" x-on:drop.prevent="over = false; const id = Number($event.dataTransfer.getData('text/plain')); if (Number.isInteger(id) && id > 0) $wire.assignScheduledShow({{ $show->id }}, id)" x-bind:style="over ? 'outline:2px solid #7c3aed;outline-offset:-2px' : ''" @endif>
                    <td><strong>{{ $show->title }}</strong><small>#{{ $show->id }}</small></td>
                    <td data-label="Streamer / Channel">{{ $show->streamers->pluck('name')->join(', ') ?: 'Unassigned' }}<small>{{ $show->channel?->name }}</small></td>
                    <td data-label="Scheduled time">{{ $show->show_date?->format('M j, Y') }}<small>{{ $show->start_time?->format('g:i A') ?? 'Time TBD' }}</small></td>
                    <td data-label="Assigned worker">{{ $show->fulfillmentUsers->pluck('name')->join(', ') ?: 'Unassigned' }}</td>
                    <td data-label="Status"><span class="vxf-pill">Waiting for show to end</span></td>
                    @if($manager)
                        <td><div class="vx-pool-actions">
                            <select class="vxf-select" aria-label="Assign worker to {{ $show->title }}" wire:model="scheduledAssignees.{{ $show->id }}"><option value="">Choose worker</option>@foreach($this->teamOptions as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                            <x-filament::button size="sm" wire:click="saveScheduledAssignment({{ $show->id }})" wire:loading.attr="disabled">Assign</x-filament::button>
                            @if($show->fulfillmentUsers->isNotEmpty())<x-filament::button size="sm" color="gray" wire:click="assignScheduledShow({{ $show->id }})" wire:loading.attr="disabled">Unassign</x-filament::button>@endif
                            @error('scheduledAssignees.'.$show->id)<small>{{ $message }}</small>@enderror
                        </div></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $manager ? 6 : 5 }}" class="vx-pool-empty"><strong>No upcoming shows.</strong><span class="vxf-sub">Scheduled shows will appear here.</span></td></tr>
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
                    <td data-label="Status / Time"><span class="vxf-pill vxf-pill--{{ $run->status }}">{{ $run->status === 'ready' && $assigned->isNotEmpty() ? 'Assigned' : \App\Models\FulfillmentRun::statusLabel($run->status) }}</span>
                    @if($run->started_at)<small>{{ intdiv($run->activeSeconds(),3600) }}h {{ intdiv($run->activeSeconds()%3600,60) }}m packing{{ $run->status==='ready'?' · previously started':'' }}</small>@endif
                    @if($run->open_flags_count)<small class="vx-pool-flags">{{ $run->open_flags_count }} open issues</small>@endif</td>
                    <td><div class="vx-pool-actions">
                    @if($run->status==='ready' && $assigned->isEmpty())
                        <x-filament::button size="sm" wire:click="claimPoolRun({{ $run->id }})" wire:loading.attr="disabled">Assign to Me</x-filament::button>
                    @elseif($run->status==='ready' && $canPack)
                        <x-filament::button size="sm" wire:click="startPoolRun({{ $run->id }})" wire:loading.attr="disabled">Start Packing</x-filament::button>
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
                                <span class="vxf-feed__text"><strong title="{{ $e->buyer_username ?? $e->user?->name ?? 'Fulfillment' }}">{{ $e->buyer_username ?? $e->user?->name ?? 'Fulfillment' }}</strong> {{ ['buyer_packed' => 'packed', 'item_verified' => 'verified', 'issue_flagged' => 'issue flagged', 'issue_resolved' => 'issue resolved', 'started' => 'started packing', 'finished' => 'finished the show', 'paused' => 'paused', 'approved' => 'signed off', 'acknowledged' => 'confirmed done'][$e->type] ?? \App\Models\FulfillmentEvent::label($e->type) }}
                                    <span class="vxf-sub">{{ $e->user?->name }}</span></span>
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


                </div>
                @endisland
            </aside>
        </div>

        <p class="vx-pool-foot"><a class="vxf-linkbtn" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'issues']) }}" wire:navigate>Review issues and final sign-off</a></p>


        @island(name: 'signoff')
            @include('fulfillment.signoff-review')
        @endisland
    @endif
</div>
</x-filament-panels::page>

