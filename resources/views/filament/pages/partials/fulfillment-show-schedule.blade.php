@php
    $start = $this->scheduleStart;
    $now = \App\Support\BusinessTime::local();
    $shows = $this->scheduleShows;
    $daily = $scheduleView === 'day';
    $days = collect(range(0, $daily ? 0 : 6))->map(fn ($offset) => $start->copy()->addDays($offset));
    $byDay = $shows->groupBy(fn ($show) => $show->show_date->toDateString());
    $runs = $shows->mapWithKeys(fn ($show) => [$show->id => $show->fulfillmentRuns->where('status', '!=', 'cancelled')->sortByDesc('id')->first()]);
    $assignable = $shows->filter(fn ($show) => $runs->get($show->id)?->status === 'ready'
        || (!$show->fulfillment_ended_at && $show->fulfillmentRuns->isEmpty() && in_array($show->scheduleStateAt($now), ['upcoming', 'live'], true)));
    $assigned = $shows->filter(fn ($show) => $show->fulfillmentUsers->isNotEmpty());
    $needsWorker = $assignable->filter(fn ($show) => $show->fulfillmentUsers->isEmpty())->count();
    $workerCounts = $assigned->flatMap(fn ($show) => $show->fulfillmentUsers->pluck('id'))->countBy();
    $initials = fn ($name) => collect(preg_split('/\s+/', trim($name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
    $channelColors = ['#7c3aed', '#2563eb', '#0e7490', '#b45309', '#be185d'];
@endphp
<style>
.vx-schedule{display:grid;gap:12px;min-width:0;container-type:inline-size}
.vx-schedule__bar,.vx-schedule__controls,.vx-schedule__counts{display:flex;align-items:center;flex-wrap:wrap;gap:8px}
.vx-schedule__bar{padding:12px;justify-content:space-between}
.vx-schedule__range{font-size:15px;font-weight:750}
.vx-schedule__counts{gap:10px}
.vx-schedule__count{display:flex;align-items:center;gap:7px;background:var(--vxf-card);border:1px solid var(--vxf-line);border-radius:9px;padding:8px 12px;font-size:13px}
.vx-schedule__count strong{font-size:15px}
.vx-schedule__count--ok{color:var(--vxf-good,#166534)}
.vx-schedule__count--warn{color:var(--vxf-warn,#92400e)}
.vx-schedule__layout{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;align-items:start;min-width:0}
.vx-schedule--manager .vx-schedule__layout{grid-template-columns:minmax(0,1fr) 232px}
.vx-schedule__calendar{overflow:auto;min-width:0;border:1px solid var(--vxf-line);border-radius:12px;background:var(--vxf-card)}
.vx-schedule__grid{display:grid;grid-template-columns:repeat(7,minmax(120px,1fr));min-width:840px}
.vx-schedule__day{min-width:0;border-right:1px solid var(--vxf-line);min-height:430px;background:var(--vxf-soft)}
.vx-schedule__day:last-child{border-right:0}
.vx-schedule__day-head{display:flex;align-items:center;justify-content:space-between;gap:5px;padding:12px 10px;border-bottom:1px solid var(--vxf-line);background:var(--vxf-card)}
.vx-schedule__day-head time{display:grid;font-size:12px;line-height:1.4;color:var(--vxf-muted)}
.vx-schedule__day-head time strong{font-size:15px;color:inherit}
.vx-schedule__day-head.is-today{box-shadow:inset 0 -3px 0 var(--vxf-brand)}
.vx-schedule__day-head.is-today time strong{color:var(--vxf-brand)}
.vx-schedule__day-count{font-size:11px;color:var(--vxf-muted);white-space:nowrap}
.vx-schedule__day-body{display:grid;align-content:start;gap:9px;padding:8px}
.vx-schedule__event{display:grid;gap:7px;min-width:0;border:1px solid var(--vxf-line);border-left:3px solid var(--channel);border-radius:10px;background:var(--vxf-card);padding:10px;transition:box-shadow .15s,outline-color .15s}
.vx-schedule__event.is-over{outline:2px solid var(--vxf-brand);outline-offset:1px;box-shadow:0 0 0 5px color-mix(in srgb,var(--vxf-brand) 15%,transparent)}
.vx-schedule__time{font-size:11px;font-weight:700;color:var(--vxf-muted);line-height:1.35}
.vx-schedule__title{margin:0;font-size:14px;font-weight:750;line-height:1.25;overflow-wrap:anywhere}
.vx-schedule__meta{display:grid;gap:3px;font-size:11px;color:var(--vxf-muted);line-height:1.3;overflow-wrap:anywhere}
.vx-schedule__channel{display:flex;gap:5px;align-items:center}
.vx-schedule__channel i{width:8px;height:8px;border-radius:50%;background:var(--channel);flex:none}
.vx-schedule__status{font-size:11px;font-weight:750;line-height:1.3}
.vx-schedule__status--assigned{color:var(--vxf-good,#166534)}
.vx-schedule__status--open{color:var(--vxf-warn,#92400e)}
.vx-schedule__drop{display:flex;align-items:center;justify-content:center;gap:5px;text-align:center;border:1px dashed var(--vxf-brand);border-radius:7px;background:color-mix(in srgb,var(--vxf-brand) 6%,var(--vxf-card));padding:10px 4px;color:var(--vxf-brand);font-size:11px;font-weight:700;min-height:38px;overflow-wrap:anywhere}
.vx-schedule__drop.is-filled{justify-content:flex-start;border:1px solid var(--vxf-line);color:inherit;background:var(--vxf-soft)}
.vx-schedule__avatar{display:grid;place-items:center;flex:none;width:27px;height:27px;border-radius:50%;background:color-mix(in srgb,var(--vxf-brand) 14%,var(--vxf-card));color:var(--vxf-brand);font-size:10px;font-weight:750}
.vx-schedule__assignment{display:grid;gap:6px}
.vx-schedule__assignment summary{cursor:pointer;font-size:11px;font-weight:750;color:var(--vxf-brand);padding:5px 0;min-height:30px}
.vx-schedule__assignment .vxf-select{width:100%;min-width:0;font-size:12px}
.vx-schedule__assignment .vxf-btn{min-height:34px;justify-content:center;width:100%;font-size:12px}
.vx-schedule__empty{font-size:12px;color:var(--vxf-muted);text-align:center;margin:12px 0}
.vx-schedule__roster{padding:14px;display:grid;gap:10px;min-width:0}
.vx-schedule__roster h2{font-size:16px;font-weight:750;margin:0}
.vx-schedule__roster p{font-size:12px;color:var(--vxf-muted);margin:0}
.vx-schedule__worker{display:flex;align-items:center;gap:7px;min-width:0;cursor:grab;border:1px solid var(--vxf-line);border-radius:8px;padding:8px;background:var(--vxf-card);user-select:none}
.vx-schedule__worker:active{cursor:grabbing}
.vx-schedule__worker.is-dragging{border-color:var(--vxf-brand);background:color-mix(in srgb,var(--vxf-brand) 9%,var(--vxf-card))}
.vx-schedule__worker strong{font-size:12px;line-height:1.3;overflow-wrap:anywhere;flex:1;min-width:0}
.vx-schedule__worker small{font-size:11px;color:var(--vxf-muted);white-space:nowrap}
.vx-schedule__grip{font-size:18px;color:var(--vxf-muted);line-height:1}
.vx-schedule__grid.is-agenda{display:block;min-width:0}
.vx-schedule__grid.is-agenda .vx-schedule__day{min-height:0;border-right:0;border-bottom:1px solid var(--vxf-line)}
.vx-schedule__grid.is-agenda .vx-schedule__day:last-child{border-bottom:0}
.vx-schedule__grid.is-agenda .vx-schedule__day-body{grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}
.vx-schedule__grid.is-agenda .vx-schedule__event{padding:12px}
.vx-schedule__grid.is-agenda .vx-schedule__title{font-size:15px}
.vx-schedule__grid.is-agenda .vx-schedule__meta{font-size:12px}
.dark .vx-schedule__status--assigned,.dark .vx-schedule__count--ok{color:#86efac}
.dark .vx-schedule__status--open,.dark .vx-schedule__count--warn{color:#fcd34d}
@media(max-width:1100px){.vx-schedule--manager .vx-schedule__layout{grid-template-columns:minmax(0,1fr)}.vx-schedule__roster{order:-1}.vx-schedule__workers{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:6px}}
@media(min-width:1101px){.vx-schedule__workers{display:grid;gap:6px}}
@container (max-width:1060px){.vx-schedule--manager .vx-schedule__layout{grid-template-columns:minmax(0,1fr)}.vx-schedule__roster{order:-1}.vx-schedule__workers{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:6px}}
@media(max-width:767px){.vx-schedule__grid{display:block;min-width:0}.vx-schedule__day{min-height:0;border-right:0;border-bottom:1px solid var(--vxf-line)}.vx-schedule__day:last-child{border-bottom:0}.vx-schedule__day-body{grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}.vx-schedule__assignment summary,.vx-schedule__assignment .vxf-btn{min-height:44px}.vx-schedule__roster{display:none}.vx-schedule__bar .vxf-btn{min-height:44px}}
@media(min-width:960px){
.vx-schedule__grid.is-agenda .vx-schedule__day-body{grid-template-columns:minmax(0,1fr);gap:0;padding:0}
.vx-schedule__grid.is-agenda .vx-schedule__event{grid-template-columns:1fr 2fr 1.4fr 1fr 1.5fr 1.1fr;align-items:center;border:0;border-bottom:1px solid var(--vxf-line);border-radius:0;padding:7px 12px}
.vx-schedule__grid.is-agenda .vx-schedule__day-head{display:flex;align-items:center;justify-content:flex-start;gap:10px;background:color-mix(in srgb,var(--vxf-brand) 8%,var(--vxf-card));padding:6px 12px}
.vx-schedule__grid.is-agenda .vx-schedule__day-head time{display:flex;align-items:center;gap:6px}
.vx-schedule__grid.is-agenda .vx-schedule__event .vx-schedule__assignment{grid-column:6}
.vx-schedule__grid.is-agenda .vx-schedule__event .vx-schedule__title{font-size:13px}
.vx-schedule__grid.is-agenda .vx-schedule__event .vx-schedule__drop{grid-column:5}
.vx-schedule__roster{position:sticky;top:115px;max-height:calc(100dvh - 130px);overflow:auto}
}
</style>
<section class="vx-schedule {{ $manager ? 'vx-schedule--manager' : '' }}" aria-label="{{ $daily ? 'Daily show schedule' : 'Weekly show schedule' }}"
    x-data="{ dragging: null, workerSearch: '' }" x-on:dragend.window="dragging = null">
    <div class="vxf-card vx-schedule__bar">
        <div class="vx-schedule__controls">
            <button type="button" class="vxf-btn vxf-btn--sm" wire:click="{{ $daily ? 'moveScheduleDay(-1)' : 'moveScheduleWeek(-1)' }}" wire:loading.attr="disabled" aria-label="{{ $daily ? 'Previous day' : 'Previous week' }}"><x-heroicon-o-chevron-left /></button>
            <button type="button" class="vxf-btn vxf-btn--sm" wire:click="resetScheduleWeek" wire:loading.attr="disabled">Today</button>
            <button type="button" class="vxf-btn vxf-btn--sm" wire:click="{{ $daily ? 'moveScheduleDay(1)' : 'moveScheduleWeek(1)' }}" wire:loading.attr="disabled" aria-label="{{ $daily ? 'Next day' : 'Next week' }}"><x-heroicon-o-chevron-right /></button>
            <label class="sr-only" for="vx-schedule-date">Choose schedule date</label>
            <input id="vx-schedule-date" type="date" class="vxf-select" style="width:auto" wire:key="schedule-date-{{ $this->scheduleAnchor->toDateString() }}" value="{{ $this->scheduleAnchor->toDateString() }}" wire:change="goToScheduleDate($event.target.value)">
            <span class="vx-schedule__range" aria-live="polite">{{ $daily ? $start->format('l, M j, Y') : $start->format('M j').' – '.$days->last()->format('M j, Y') }}</span>
        </div>
        <div class="vx-schedule__controls">
            <div class="vxf-tabs" role="group" aria-label="Calendar layout">
                @foreach(['day' => 'Day', 'week' => 'Week', 'agenda' => 'Agenda'] as $view => $label)
                    <button type="button" class="vxf-tab" aria-pressed="{{ $scheduleView === $view ? 'true' : 'false' }}" aria-selected="{{ $scheduleView === $view ? 'true' : 'false' }}" wire:click="setScheduleView('{{ $view }}')">{{ $label }}</button>
                @endforeach
            </div>
            <label class="sr-only" for="vx-schedule-channel">Filter channels</label>
            <select id="vx-schedule-channel" class="vxf-select" style="width:auto" wire:model.live="scheduleChannel">
                <option value="all">All channels</option>
                @foreach($this->scheduleChannels as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
            </select>
            @if($manager)
                <label class="sr-only" for="vx-schedule-coverage">Filter assignments</label>
                <select id="vx-schedule-coverage" class="vxf-select" style="width:auto" wire:change="setScheduleCoverage($event.target.value)">
                    @foreach(['all' => 'All assignments', 'assigned' => 'Assigned', 'unassigned' => 'Unassigned'] as $key => $label)
                        <option value="{{ $key }}" @selected($scheduleCoverage === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
        </div>
    </div>
    <div class="vx-schedule__counts" aria-live="polite">
        <span class="vx-schedule__count"><strong>{{ $shows->count() }}</strong> shows</span>
        @if($manager)
            <span class="vx-schedule__count vx-schedule__count--ok"><strong>{{ $assigned->count() }}</strong> assigned</span>
            <span class="vx-schedule__count vx-schedule__count--warn"><strong>{{ $needsWorker }}</strong> need a worker</span>
        @endif
    </div>
    <div class="vx-schedule__layout">
        <div class="vx-schedule__calendar" tabindex="0" role="region" aria-label="Calendar days">
            <div @class(['vx-schedule__grid', 'is-agenda' => $scheduleView !== 'week'])>
                @foreach($days as $day)
                    @php $dayShows = $byDay->get($day->toDateString(), collect()); @endphp
                    <section class="vx-schedule__day" wire:key="schedule-day-{{ $day->toDateString() }}" aria-label="{{ $day->format('l, F j') }}">
                        <header @class(['vx-schedule__day-head','is-today' => $day->isSameDay($now)])>
                            <time datetime="{{ $day->toDateString() }}"><strong>{{ $day->format('D') }}</strong>{{ $day->format('M j') }}@if($day->isSameDay($now)) · Today @endif</time>
                            <span class="vx-schedule__day-count">{{ $dayShows->count() }}</span>
                        </header>
                        <div class="vx-schedule__day-body">
                            @forelse($dayShows as $show)
                                @php
                                    $run = $runs->get($show->id);
                                    $canAssign = $manager && $assignable->contains('id', $show->id);
                                    $hasWorker = $show->fulfillmentUsers->isNotEmpty();
                                    $state = $run?->status ?? ($show->fulfillment_ended_at ? 'done' : $show->scheduleStateAt($now));
                                    $status = match($state) {
                                        'upcoming' => !$manager ? 'Waiting for show to end' : ($hasWorker ? 'Assigned' : 'Needs worker'),
                                        'ready' => $hasWorker ? 'Ready · Assigned' : 'Ready · Needs worker',
                                        'live' => 'Live now',
                                        'done' => 'Show ended',
                                        default => \App\Models\FulfillmentRun::statusLabel($state),
                                    };
                                    $channelColor = $channelColors[((int) $show->whatnot_channel_id) % count($channelColors)];
                                @endphp
                                <article class="vx-schedule__event" style="--channel:{{ $channelColor }}" wire:key="schedule-show-{{ $show->id }}"
                                    @if($canAssign)
                                    x-data="{ over: false }" x-bind:class="{ 'is-over': over && dragging !== null }"
                                    x-on:dragover.prevent="if (dragging !== null) { over = true; $event.dataTransfer.dropEffect = 'move' }"
                                    x-on:dragleave="if (!$el.contains($event.relatedTarget)) over = false"
                                    x-on:drop.prevent="over = false; if (dragging !== null) { const worker = dragging; dragging = null; $wire.assignCalendarShow({{ $show->id }}, worker) }"
                                    @endif>
                                    <span class="vx-schedule__time">{{ $show->start_time?->format('g:i A') ?? 'Time TBD' }}@if($show->end_time) – {{ $show->end_time->format('g:i A') }}@endif</span>
                                    <h3 class="vx-schedule__title">{{ $show->title }}</h3>
                                    <div class="vx-schedule__meta">
                                        <span class="vx-schedule__channel"><i aria-hidden="true"></i>{{ $show->channel?->name ?? 'No channel' }}</span>
                                        <span>{{ $show->streamers->pluck('name')->join(', ') ?: 'No streamer' }}</span>
                                    </div>
                                    <span @class(['vx-schedule__status', 'vx-schedule__status--assigned' => $hasWorker && $canAssign, 'vx-schedule__status--open' => !$hasWorker && $canAssign])>{{ $status }}</span>
                                    @if($hasWorker)
                                        @foreach($show->fulfillmentUsers as $worker)
                                            <div class="vx-schedule__drop is-filled"><span class="vx-schedule__avatar" aria-hidden="true">{{ $initials($worker->name) }}</span><span>{{ $worker->name }}</span></div>
                                        @endforeach
                                    @elseif($canAssign)
                                        <div class="vx-schedule__drop"><span>Drop worker here</span></div>
                                    @endif
                                    @if($canAssign)
                                        <details class="vx-schedule__assignment">
                                            <summary>{{ $hasWorker ? 'Change worker' : 'Assign worker' }}</summary>
                                            <select class="vxf-select" aria-label="Assign worker to {{ $show->title }}" wire:model="scheduledAssignees.{{ $show->id }}">
                                                <option value="">Choose worker</option>
                                                @foreach($this->teamOptions as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                            </select>
                                            @error('scheduledAssignees.'.$show->id)<span class="vxf-sub" role="alert">{{ $message }}</span>@enderror
                                            <button type="button" class="vxf-btn vxf-btn--primary" wire:click="saveCalendarAssignment({{ $show->id }})" wire:loading.attr="disabled">Assign</button>
                                            @if($hasWorker)<button type="button" class="vxf-btn" wire:click="assignCalendarShow({{ $show->id }})" wire:loading.attr="disabled">Unassign</button>@endif
                                        </details>
                                    @endif
                                </article>
                            @empty
                                <p class="vx-schedule__empty">No shows</p>
                            @endforelse
                        </div>
                    </section>
                @endforeach
            </div>
        </div>
        @if($manager)
            <aside class="vxf-card vx-schedule__roster" aria-label="Fulfillment team">
                <h2>Fulfillment team</h2>
                <p>Drag a worker onto a show to assign or replace the current worker.</p>
                <input type="search" class="vxf-input" x-model="workerSearch" aria-label="Search team members" placeholder="Search team members…">
                <div class="vx-schedule__workers">
                    @forelse($this->team as $worker)
                        <div class="vx-schedule__worker" draggable="true" wire:key="schedule-worker-{{ $worker['id'] }}"
                            x-show="!workerSearch || @js(mb_strtolower($worker['name'])).includes(workerSearch.toLowerCase())"
                            x-bind:class="{ 'is-dragging': dragging === {{ $worker['id'] }} }"
                            x-on:dragstart="dragging = {{ $worker['id'] }}; $event.dataTransfer.effectAllowed = 'move'; $event.dataTransfer.setData('text/plain', String(dragging))">
                            <span class="vx-schedule__grip" aria-hidden="true">⠿</span>
                            <span class="vx-schedule__avatar" aria-hidden="true">{{ $worker['initials'] }}</span>
                            <strong>{{ $worker['name'] }}</strong>
                            <small>{{ $workerCounts->get($worker['id'], 0) }} shows</small>
                        </div>
                    @empty
                        <p>No active fulfillment workers.</p>
                    @endforelse
                </div>
            </aside>
        @endif
    </div>
</section>
