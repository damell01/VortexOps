<x-filament-panels::page>
@php
    $manager = $this->isManager();
    $today = \App\Support\BusinessTime::local()->toDateString();
    $day = $this->selectedPoolDay();
    $days = $this->poolDays;
    $taken = $this->takenShows;
    $active = $taken->whereIn('status', ['packing', 'paused']);
    $assigned = $taken->where('status', 'ready');
    $waiting = $this->upcomingAssignments;
    $scheduled = $this->scheduledPool->filter(fn ($show) => $day === 'all' || $show->show_date->toDateString() === $day);
    $pool = $this->poolShows->toBase()->concat($scheduled);
    $count = $day === 'all' ? $days->sum() : $days->get($day, 0);
    $team = $manager ? $this->teamOptions : [];
    $signoffs = $manager ? $this->signoffQueue : collect();
    $sections = ['packing' => [$manager ? 'Being packed' : 'Packing now', $active],
        'assigned' => [$manager ? 'Assigned shows' : 'My assigned shows', $assigned],
        'upcoming' => ['Upcoming assignments', $waiting], 'open' => ['Open packing pool', $pool]];
@endphp
<div class="pk-work" wire:poll.30s data-vx-no-pagination
     x-data="{ find: @js(trim($packageSearch) !== ''), tab: 'all' }" x-on:fulfillment-signoff-saved.window="$wire.$refresh()">
    <header class="pk-bar">
        <h1>{{ $manager ? 'Fulfillment Center' : 'My Packing Workspace' }}</h1>
        <div class="pk-actions">
            @if($manager)
                @if(\App\Support\FulfillmentAccess::canCreateWorker(auth()->user()))
                    {{ $this->addFulfillmentWorkerAction }}
                @endif
                <button type="button" class="pk-btn pk-primary pk-signoff-button" x-on:click="tab = 'completed'" :aria-pressed="tab === 'completed'" aria-controls="packing-signoffs">
                    <x-heroicon-o-check-badge/> Review sign-offs <span class="pk-signoff-count">{{ $signoffs->count() }}</span>
                </button>
                <a class="pk-btn" href="{{ $this::getUrl(['packing'=>'upcoming']) }}"><x-heroicon-o-calendar-days/> Show schedule</a>
                @if(\App\Filament\Pages\FulfillmentUsers::canAccess())
                    <a class="pk-btn" href="{{ \App\Filament\Pages\FulfillmentUsers::getUrl() }}"><x-heroicon-o-users/> Users</a>
                @endif
                <a class="pk-btn" href="{{ \App\Filament\Pages\FulfillmentReports::getUrl() }}">Reports</a>
            @else
                <a class="pk-btn" href="{{ \App\Filament\Pages\FulfillmentMyReport::getUrl() }}"><x-heroicon-o-chart-bar/> My packing report</a>
            @endif
            <button class="pk-btn" x-on:click="find = !find; if(find) $nextTick(() => $refs.lookup.querySelector('input').focus())" :aria-expanded="find"><x-heroicon-o-magnifying-glass/> Find a package</button>
        </div>
    </header>
    <div x-show="find" x-cloak x-ref="lookup" class="vxf">@include('filament.pages.partials.fulfillment-package-search')</div>
    <div class="pk-metrics">
        <span><b>{{ $assigned->count() }}</b>{{ $manager ? 'Assigned' : 'Assigned to me' }}</span>
        <span><b>{{ $active->count() }}</b>Packing now</span>
        <span><b>{{ $waiting->count() }}</b>Upcoming</span>
        <a href="#packing-open" x-on:click="tab = 'all'"><b>{{ $days->sum() }}</b>Open pool · all dates</a>
        @if($manager)<a href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab'=>'issues']) }}"><b>{{ $this->openIssues->count() }}</b>Open issues</a>@endif
    </div>
    @if($manager)
        <nav class="pk-tabs" aria-label="Show queue">
            @foreach(['all'=>'All shows','open'=>'Open pool','assigned'=>'Assigned','packing'=>'Packing','completed'=>'Completed'] as $id=>$title)
                <button x-on:click="tab = '{{ $id }}'" :aria-pressed="tab === '{{ $id }}'">{{ $title }}</button>
            @endforeach
        </nav>
        <section class="pk-panel pk-signoff-panel" id="packing-signoffs" aria-label="Completed shows awaiting review" x-show="tab === 'completed' || (tab === 'all' && {{ $signoffs->count() }})">
            <div class="pk-bar">
                <div><h2>{{ $signoffs->isEmpty() ? 'All caught up' : 'Ready for sign-off ('.$signoffs->count().')' }}</h2><small>Review finished packing records before marking them signed off.</small></div>
                <a class="pk-btn" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl() }}">Completion history</a>
            </div>
            @forelse($signoffs as $run)
                <div class="pk-signoff-row" wire:key="signoff-queue-{{ $run->id }}">
                    <div><strong>{{ $run->show?->title }}</strong><small>{{ $run->completed_packages }} packages · {{ $run->packers->pluck('name')->join(', ') }}</small></div>
                    @if($run->open_flags_count)<span class="pk-status pk-paused">{{ $run->open_flags_count }} open issues</span>@else<span class="pk-status pk-ready">Finished packing</span>@endif
                    <button type="button" class="pk-btn pk-primary" wire:click="openSignoff({{ $run->id }})" wire:loading.attr="disabled">Review &amp; sign off</button>
                </div>
            @empty
                <p class="pk-empty">No finished shows are waiting for sign-off.</p>
            @endforelse
        </section>
    @endif
    @foreach($sections as $kind => [$title, $items])
        @continue($items->isEmpty() && $kind !== 'open' && ($kind === 'upcoming' || (!$manager && $kind === 'packing')))
        <section class="pk-panel" id="packing-{{ $kind }}" wire:key="packing-{{ $kind }}"
            x-data="{
                index: 0,
                updateIndex() {
                    const rail = this.$refs.rail;
                    if (rail?.clientWidth) this.index = Math.round(rail.scrollLeft / rail.clientWidth);
                },
                move(step) {
                    const rail = this.$refs.rail;
                    rail.scrollBy({ left: step * rail.clientWidth, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
                }
            }" x-on:resize.window.debounce="updateIndex()" x-show="tab === 'all' || tab === '{{ $kind === 'upcoming' ? 'assigned' : $kind }}'">
            <div class="pk-bar">
                <h2>{{ $title }} <small>({{ $kind === 'open' ? $count : $items->count() }})</small></h2>
                @if($items->count() > 1)
                    <div class="pk-slider" role="group" aria-label="{{ $title }} navigation">
                        <button type="button" x-on:click="move(-1)" :disabled="index === 0" aria-label="Previous show"><x-heroicon-o-chevron-left/></button>
                        <span aria-live="polite"><span x-text="index + 1">1</span> / {{ $items->count() }}</span>
                        <button type="button" x-on:click="move(1)" :disabled="index >= {{ $items->count()-1 }}" aria-label="Next show"><x-heroicon-o-chevron-right/></button>
                    </div>
                @endif
                @if($kind === 'open')
                    <div class="pk-actions">
                        <button class="pk-btn" wire:click="stepPoolDay(-1)" aria-label="Previous show date"><x-heroicon-o-chevron-left/></button>
                        <button class="pk-btn" wire:click="selectPoolDay('')" aria-pressed="{{ $day === $today ? 'true' : 'false' }}">Today</button>
                        <select aria-label="Show date" wire:change="selectPoolDay($event.target.value)" wire:key="dates-{{ $day }}">
                            <option value="all" @selected($day==='all')>All dates · {{ $days->sum() }}</option>
                            @foreach($days->keys()->push($today)->push($day)->unique()->reject(fn($d)=>$d==='all')->sort() as $date)
                                <option value="{{ $date }}" @selected($date === $day)>{{ \Carbon\Carbon::parse($date)->format('M j, Y') }} · {{ $days->get($date,0) }}</option>
                            @endforeach
                        </select>
                        <button class="pk-btn" wire:click="stepPoolDay(1)" aria-label="Next show date"><x-heroicon-o-chevron-right/></button>
                        <select wire:model.live="poolChannel" aria-label="Channel">
                            <option value="">All channels</option>
                            @foreach($this->packingChannels as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                        <input type="search" wire:model.live.debounce.350ms="queueSearch" aria-label="Search open shows or streamers" placeholder="Search shows or streamers">
                    </div>
                @elseif($kind==='upcoming')
                    <small>We’ll notify you when packing can start.</small>
                @endif
            </div>
            @if($items->isEmpty())
                <p class="pk-empty">{{ $kind==='open' ? 'No open shows for this selection.' : 'No shows here yet.' }}
                    @if($kind==='open' && $day !== 'all' && $days->sum())<button class="pk-btn" wire:click="selectPoolDay('all')">View all dates ({{ $days->sum() }})</button>@endif
                </p>
            @else
                @include('filament.pages.partials.packing-rows')
                @if($kind === 'open' && $count > $items->count())
                    <button class="pk-btn" wire:click="loadMorePool">Show more</button>
                @endif
            @endif
        </section>
    @endforeach
</div>
@if($manager)
    @island(name: 'signoff')
        @include('fulfillment.signoff-review')
    @endisland
@endif
</x-filament-panels::page>
