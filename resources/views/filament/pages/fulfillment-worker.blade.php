<x-filament-panels::page>
@php
    $today = \App\Support\BusinessTime::local()->toDateString();
    $now = \App\Support\BusinessTime::local();
    $day = $this->selectedPoolDay();
    $days = $this->poolDays;
    $taken = $this->takenShows;
    $active = $taken->whereIn('status', ['packing', 'paused']);
    $assigned = $taken->where('status', 'ready')->sortBy(fn ($run) => [$run->show->show_date?->toDateString(), $run->show->start_time?->format('H:i'), $run->id]);
    $waiting = $this->upcomingAssignments;
    $scheduled = $this->scheduledPool->filter(fn ($show) => $day === 'all' || $show->show_date->toDateString() === $day);
    $pool = $this->poolShows->toBase()->concat($scheduled)->sortBy(function ($item) {
        $show = $item instanceof \App\Models\FulfillmentRun ? $item->show : $item;
        return [$show->show_date?->toDateString(), $show->start_time?->format('H:i'), $show->id];
    });
    $count = $day === 'all' ? $days->sum() : $days->get($day, 0);
    $dates = $days->keys()->push($today)->push($day)->unique()->reject(fn ($date) => $date === 'all')->sort()->values();
@endphp
<div class="pk-work pk-worker" data-vx-page="fulfillment-worker" wire:poll.30s data-native-select data-vx-no-pagination
     x-data="{ find: @js(trim($packageSearch) !== '') }">
    <header class="pk-bar pk-worker-heading">
        <h1>My Packing Workspace</h1>
        <div class="pk-actions">
            <a class="pk-btn" href="{{ \App\Filament\Pages\FulfillmentMyReport::getUrl() }}" aria-label="My packing report"><x-heroicon-o-chart-bar/> My packing stats</a>
            <button type="button" class="pk-btn pk-find" x-on:click="find = !find; if(find) $nextTick(() => $refs.lookup.querySelector('input').focus())" :aria-expanded="find"><x-heroicon-o-magnifying-glass/> Find a package</button>
        </div>
    </header>
    <div x-show="find" x-cloak x-ref="lookup" class="vxf">@include('filament.pages.partials.fulfillment-package-search')</div>
    <div class="pk-metrics" aria-label="My packing summary">
        <a href="#worker-assigned"><b>{{ $assigned->count() }}</b> Assigned</a>
        <a href="#worker-active"><b>{{ $active->count() }}</b> Packing</a>
        <a href="#worker-upcoming"><b>{{ $waiting->count() }}</b> Upcoming</a>
        <a href="#worker-pool"><b>{{ $days->sum() }}</b> Open pool</a>
    </div>
    <section id="worker-active" aria-label="Packing now">
        @foreach($active as $run)
            @php
                $expected = $run->expected_packages;
                $packed = $run->completed_packages;
                $percent = $expected > 0 && $packed !== null ? min(100, max(0, (int) round(100 * $packed / $expected))) : null;
            @endphp
            <div class="pk-active" wire:key="worker-active-{{ $run->id }}">
                <div class="pk-active-name"><strong>{{ $run->show->title }}</strong>@if($run->show->is_slow_pack)<span class="pk-status pk-paused">Long job</span>@endif<span>{{ $run->show->channel?->name ?? '—' }}</span></div>
                <div class="pk-active-progress">
                    @if($percent !== null)
                        <span><strong>{{ $packed }} / {{ $expected }}</strong> packages</span>
                        <progress value="{{ $percent }}" max="100" aria-label="Packages packed for {{ $run->show->title }}"></progress>
                        <span>{{ $percent }}%</span>
                    @else
                        <span>{{ $packed !== null ? $packed.' packages packed' : 'Package count pending' }}</span>
                    @endif
                    @if($run->status === 'paused')<span class="pk-status pk-paused">Paused</span>@endif
                </div>
                <div class="pk-actions">
                    <a class="pk-btn pk-primary" href="{{ \App\Filament\Pages\FulfillmentStationBoard::getUrl(['run'=>$run->id]) }}"><x-heroicon-o-play/> Resume packing</a>
                    <details class="pk-more"><summary>More</summary>
                        <div class="pk-more-actions">
                            <button type="button" class="pk-btn" wire:click="finishPoolRun({{ $run->id }})" wire:confirm="Is everything for this show packed?" wire:loading.attr="disabled">Done packing</button>
                            <button type="button" class="pk-btn" wire:click="releasePoolRun({{ $run->id }})" wire:confirm="Return this show to the pool? Recorded time is kept." wire:loading.attr="disabled">Back to pool</button>
                            <label>Report a problem<textarea aria-label="Describe the issue" wire:model="poolIssues.{{ $run->id }}"></textarea></label>
                            @error('poolIssues.'.$run->id)<small>{{ $message }}</small>@enderror
                            <button type="button" class="pk-btn" wire:click="flagPoolRun({{ $run->id }})" wire:loading.attr="disabled">Send</button>
                        </div>
                    </details>
                </div>
            </div>
        @endforeach
    </section>

    <section id="worker-assigned" class="pk-panel">
        <div class="pk-bar"><h2>My assigned shows — ready to pack ({{ $assigned->count() }})</h2></div>
        @if($assigned->isEmpty())
            <p class="pk-empty">No assigned shows ready to pack.</p>
        @else
            <div class="pk-table-wrap" role="region" aria-label="My assigned shows" tabindex="0">
                <table data-vx-keep-table aria-label="My assigned shows"><thead><tr><th scope="col">Show / streamer</th><th scope="col">Channel</th><th scope="col">Date</th><th scope="col">Packages</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @foreach($assigned as $run)
                            <tr wire:key="worker-assigned-{{ $run->id }}">
                                <td data-label="Show / streamer"><strong>{{ $run->show->title }}</strong><small>{{ $run->show->streamers->pluck('name')->join(', ') }}</small>@if($run->show->is_slow_pack)<small>Long job</small>@endif</td>
                                <td data-label="Channel">{{ $run->show->channel?->name ?? '—' }}</td>
                                <td data-label="Date">{{ $run->show->show_date?->format('D, M j, Y') }}</td>
                                <td data-label="Packages">{{ $run->expected_packages ?? 'Pending' }}</td>
                                <td data-label="Status"><span class="pk-status pk-ready">Ready to pack</span></td>
                                <td data-label="Action"><div class="pk-actions"><button type="button" class="pk-btn pk-primary" wire:click="startPoolRun({{ $run->id }})" wire:loading.attr="disabled"><x-heroicon-o-play/> Start packing</button>
                                    <button type="button" class="pk-text-btn" wire:click="releasePoolRun({{ $run->id }})" wire:confirm="Return this show to the pool? Recorded time is kept." wire:loading.attr="disabled">Back to pool</button></div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section id="worker-upcoming" class="pk-panel">
        <div class="pk-bar"><h2>Upcoming assignments ({{ $waiting->count() }})</h2></div>
        @if($waiting->isEmpty())
            <p class="pk-empty">No upcoming assignments.</p>
        @else
            <div class="pk-table-wrap" role="region" aria-label="Upcoming assignments" tabindex="0">
                <table data-vx-keep-table aria-label="Upcoming assignments"><thead><tr><th scope="col">Show / streamer</th><th scope="col">Channel</th><th scope="col">Scheduled show date</th><th scope="col">Streamer time</th><th scope="col">Packages</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @foreach($waiting as $show)
                            <tr wire:key="worker-upcoming-{{ $show->id }}">
                                <td data-label="Show / streamer"><strong>{{ $show->title }}</strong><small>{{ $show->streamers->pluck('name')->join(', ') }}</small>@if($show->is_slow_pack)<small>Long job</small>@endif</td>
                                <td data-label="Channel">{{ $show->channel?->name ?? '—' }}</td>
                                <td data-label="Scheduled date">{{ $show->show_date?->format('D, M j, Y') }}</td>
                                <td data-label="Streamer time">{{ $show->start_time?->format('g:i A') ?? 'TBD' }}@if($show->end_time) – {{ $show->end_time->format('g:i A') }}@endif</td>
                                <td data-label="Packages">{{ $show->shipments_count > 0 ? $show->shipments_count : 'Pending' }}</td>
                                <td data-label="Status"><span class="pk-status {{ $show->scheduleStateAt($now) === 'live' ? 'pk-live' : 'pk-upcoming' }}">{{ $show->scheduleStateAt($now) === 'live' ? 'Live now' : 'Waiting for show to end' }}</span></td>
                                <td data-label="Action"><button type="button" class="pk-text-btn" wire:click="claimScheduledShow({{ $show->id }}, true)" wire:confirm="Release this assignment?" wire:loading.attr="disabled">Back to pool</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section id="worker-pool" class="pk-panel">
        <div class="pk-bar"><h2>Open packing pool ({{ $count }})</h2></div>
        <div class="pk-worker-filters">
            <div class="pk-date-group" role="group" aria-label="Pool show dates">
                <button type="button" class="pk-btn" wire:click="stepPoolDay(-1)" aria-label="Previous show date"><x-heroicon-o-chevron-left/></button>
                <div class="pk-date-strip">
                    <button type="button" class="pk-btn" wire:click="selectPoolDay('all')" aria-pressed="{{ $day === 'all' ? 'true' : 'false' }}">All dates</button>
                    @foreach($dates as $date)
                        <button type="button" class="pk-btn" wire:key="worker-date-{{ $date }}" wire:click="selectPoolDay('{{ $date }}')" aria-pressed="{{ $day === $date ? 'true' : 'false' }}">{{ $date === $today ? 'Today' : \Carbon\Carbon::parse($date)->format('M j') }} · {{ $days->get($date,0) }}</button>
                    @endforeach
                </div>
                <button type="button" class="pk-btn" wire:click="stepPoolDay(1)" aria-label="Next show date"><x-heroicon-o-chevron-right/></button>
            </div>
            <div class="pk-actions">
                <select wire:model.live="poolChannel" aria-label="Channel"><option value="">All channels</option>
                    @foreach($this->packingChannels as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
                <input type="search" wire:model.live.debounce.350ms="queueSearch" aria-label="Search open shows or streamers" placeholder="Search shows…">
            </div>
        </div>
        @if($pool->isEmpty())
            <p class="pk-empty">No open shows for this selection.</p>
        @else
            <div class="pk-table-wrap" role="region" aria-label="Open packing pool" tabindex="0">
                <table data-vx-keep-table aria-label="Open packing pool"><thead><tr><th scope="col">Show</th><th scope="col">Streamer</th><th scope="col">Channel</th><th scope="col">Date</th><th scope="col">Packages</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @foreach($pool as $item)
                            @php
                                $run = $item instanceof \App\Models\FulfillmentRun ? $item : null;
                                $show = $run ? $run->show : $item;
                                $packages = $run ? $run->expected_packages : ($show->shipments_count > 0 ? $show->shipments_count : null);
                            @endphp
                            <tr wire:key="worker-pool-{{ $show->id }}">
                                <td data-label="Show"><strong>{{ $show->title }}</strong>@if($show->is_slow_pack)<small>Long job</small>@endif@unless($run)<small>{{ $show->scheduleStateAt($now) === 'live' ? 'Live now' : 'Upcoming · claim early' }}</small>@endunless</td>
                                <td data-label="Streamer">{{ $show->streamers->pluck('name')->join(', ') ?: '—' }}</td>
                                <td data-label="Channel">{{ $show->channel?->name ?? '—' }}</td>
                                <td data-label="Date">{{ $show->show_date?->format('D, M j, Y') }}</td>
                                <td data-label="Packages">{{ $packages ?? 'Pending' }}</td>
                                <td data-label="Action"><button type="button" class="pk-btn pk-primary" wire:click="{{ $run ? 'claimPoolRun' : 'claimScheduledShow' }}({{ $item->id }})" wire:loading.attr="disabled">Claim show</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($count > $pool->count())<button type="button" class="pk-btn" wire:click="loadMorePool">Show more</button>@endif
        @endif
    </section>
</div>
</x-filament-panels::page>
