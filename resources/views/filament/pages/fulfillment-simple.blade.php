<x-filament-panels::page>
@php
    $manager = $this->isManager();
    $me = auth()->id();
    $taken = $this->takenShows;
    $pool = $this->poolShows;
    $signoffs = $manager ? $this->signoffQueue : collect();
    $packages = fn ($run) => $run->expected_packages !== null
        ? $run->expected_packages . ' ' . \Illuminate\Support\Str::plural('package', (int) $run->expected_packages)
        : ($run->buyer_count ? $run->buyer_count . ' ' . \Illuminate\Support\Str::plural('buyer', (int) $run->buyer_count) : 'Count coming');
    $meta = fn ($run) => collect([
        $run->show?->show_date?->format('D, M j'),
        $run->show?->channel?->name,
        $run->show?->streamers->pluck('name')->join(', ') ?: null,
    ])->filter()->join(' · ');
@endphp
<div class="vxs" wire:poll.30s>
    <header class="vxs-head">
        <div>
            <h1>Fulfillment</h1>
            <p>{{ $manager ? 'Shows ready to pack. Give one to a worker, or let anyone take it.' : 'Pick a show from the pool, start packing, and tap Done when it is packed.' }}</p>
        </div>
        <div class="vxs-head__tools">
            <label class="sr-only" for="vxs-jobs">Job length</label>
            <select id="vxs-jobs" class="vxs-select" wire:model.live="jobs"><option value="all">All jobs</option><option value="slow">Long jobs</option><option value="quick">Quick jobs</option></select>
            <label class="vxs-search">
                <span class="sr-only">Search shows</span>
                <x-heroicon-o-magnifying-glass aria-hidden="true" />
                <input type="search" wire:model.live.debounce.400ms="queueSearch" placeholder="Search shows">
            </label>
            @unless ($manager)
                <a class="vxs-btn vxs-btn--ghost" href="{{ \App\Filament\Pages\FulfillmentMyReport::getUrl() }}" wire:navigate><x-heroicon-o-chart-bar /> My packing report</a>
            @endunless
        </div>
    </header>

    @if ($manager)
        <div class="vxs-find" x-data="{ open: {{ trim($packageSearch) !== '' ? 'true' : 'false' }} }">
            <button type="button" class="vxs-link" x-on:click="open = ! open" x-bind:aria-expanded="open"><x-heroicon-o-magnifying-glass aria-hidden="true" /> Find a package</button>
            <div x-show="open" x-cloak>@include('filament.pages.partials.fulfillment-package-search')</div>
        </div>
    @endif

    {{-- Waiting for the manager's sign-off. --}}
    @if ($signoffs->isNotEmpty())
        <section class="vxs-section" aria-labelledby="vxs-signoff">
            <div class="vxs-section__head">
                <h2 id="vxs-signoff">Ready for sign-off <span class="vxs-count">{{ $signoffs->count() }}</span></h2>
            </div>
            <div class="vxs-rail" data-vxs-rail x-data="vxsRail" x-on:scroll.passive.debounce.60ms="sync()">
                @foreach ($signoffs as $run)
                    <article class="vxs-card vxs-card--ok" wire:key="signoff-{{ $run->id }}">
                        <p class="vxs-card__tag"><x-heroicon-m-check-badge /> Packed</p>
                        <h3>{{ $run->show?->title ?? 'Show #' . $run->show_id }}</h3>
                        <p class="vxs-card__meta">{{ $run->completed_packages }} packages · {{ $run->packers->pluck('name')->join(', ') ?: 'Unassigned' }}@if ($run->finished_at) · {{ $run->finished_at->diffForHumans(short: true) }}@endif</p>
                        @if ($run->open_flags_count)
                            <p class="vxs-card__warn"><x-heroicon-m-exclamation-triangle /> {{ $run->open_flags_count }} open {{ \Illuminate\Support\Str::plural('problem', $run->open_flags_count) }}</p>
                        @endif
                        <div class="vxs-card__actions">
                            <button type="button" class="vxs-btn vxs-btn--primary" wire:click="openSignoff({{ $run->id }})">Review &amp; sign off</button>
                        </div>
                    </article>
                @endforeach
            </div>
            @include('filament.pages.partials.fulfillment-simple-dots')
        </section>
    @endif

    {{-- What has been taken: yours (or everyone's, for a manager). --}}
    <section class="vxs-section" aria-labelledby="vxs-taken">
        <div class="vxs-section__head">
            <h2 id="vxs-taken">{{ $manager ? 'Being packed' : 'My shows' }} <span class="vxs-count">{{ $taken->count() }}</span></h2>
        </div>
        @if ($taken->isEmpty())
            <p class="vxs-empty">{{ $manager ? 'Nobody has taken a show yet.' : 'You have no show right now. Take one from the pool below.' }}</p>
        @else
            <div class="vxs-rail" data-vxs-rail x-data="vxsRail" x-on:scroll.passive.debounce.60ms="sync()">
                @foreach ($taken as $run)
                    @php
                        $workers = $run->show?->fulfillmentUsers ?? collect();
                        $mine = $workers->contains('id', $me);
                        $state = ['ready' => 'Not started', 'packing' => 'Packing', 'paused' => 'Paused'][$run->status] ?? ucfirst($run->status);
                    @endphp
                    <article class="vxs-card {{ $mine ? 'vxs-card--mine' : '' }} vxs-card--{{ $run->status }}" wire:key="taken-{{ $run->id }}">
                        <p class="vxs-card__tag">
                            <span class="vxs-dot" aria-hidden="true"></span> {{ $state }}
                            @if ($run->show?->is_slow_pack) <span class="vxs-pill">Long job</span>@endif
                        </p>
                        <h3>{{ $run->show?->title ?? 'Show #' . $run->show_id }}</h3>
                        <p class="vxs-card__meta">{{ $meta($run) }}</p>
                        <dl class="vxs-card__facts">
                            <div><dt>To pack</dt><dd>{{ $packages($run) }}</dd></div>
                            <div><dt>{{ $mine ? 'Taken by' : 'Worker' }}</dt><dd>{{ $mine ? 'You' : ($workers->pluck('name')->join(', ') ?: '—') }}</dd></div>
                        </dl>
                        @if ($run->open_flags_count)
                            <p class="vxs-card__warn"><x-heroicon-m-exclamation-triangle /> {{ $run->open_flags_count }} open {{ \Illuminate\Support\Str::plural('problem', $run->open_flags_count) }}</p>
                        @endif
                        <div class="vxs-card__actions">
                            @if ($mine && $run->status === 'ready')
                                <button type="button" class="vxs-btn vxs-btn--primary vxs-btn--big" wire:click="startPoolRun({{ $run->id }})" wire:loading.attr="disabled"><x-heroicon-o-play /> Start packing</button>
                            @elseif ($mine)
                                <button type="button" class="vxs-btn vxs-btn--success vxs-btn--big" wire:click="finishPoolRun({{ $run->id }})" wire:confirm="Is everything for this show packed?" wire:loading.attr="disabled"><x-heroicon-o-check /> Done packing</button>
                            @endif
                            @if ($mine || $manager)
                                <button type="button" class="vxs-btn vxs-btn--ghost" wire:click="releasePoolRun({{ $run->id }})" wire:confirm="Put this show back in the pool for someone else? Packing time so far is kept." wire:loading.attr="disabled"><x-heroicon-o-arrow-uturn-left /> Back to pool</button>
                            @endif
                        </div>
                        @if ($mine && in_array($run->status, ['packing', 'paused'], true))
                            <details class="vxs-problem">
                                <summary>Report a problem</summary>
                                <textarea wire:model="poolIssues.{{ $run->id }}" rows="2" placeholder="What's wrong? e.g. item missing, damaged card"></textarea>
                                @error('poolIssues.' . $run->id)<small>{{ $message }}</small>@enderror
                                <button type="button" class="vxs-btn vxs-btn--danger" wire:click="flagPoolRun({{ $run->id }})">Send</button>
                            </details>
                        @endif
                    </article>
                @endforeach
            </div>
            @include('filament.pages.partials.fulfillment-simple-dots')
        @endif
    </section>

    {{-- The pool, one show date at a time. --}}
    @php
        $days = $this->poolDays;
        $day = $this->selectedPoolDay();
        $total = $days->sum();
        $keys = $days->keys()->values();
        $at = $day === 'all' ? null : $keys->search($day);
        $label = fn (string $d, string $f = 'M j') => \Illuminate\Support\Carbon::parse($d)->format($f);
        // Quick buttons: the chosen day and the next two with shows (or the first three).
        $quick = $keys->slice(max(0, min((int) $at, $keys->count() - 3)), 3);
    @endphp
    <section class="vxs-section" aria-labelledby="vxs-pool">
        <div class="vxs-section__head">
            <h2 id="vxs-pool">Ready to pack <span class="vxs-count">{{ $total }}</span></h2>
        </div>
        @if ($total > 0)
            <div class="vxs-days" role="group" aria-label="Show date">
                <p class="vxs-days__title"><x-heroicon-o-calendar-days aria-hidden="true" /> Show date</p>
                <div class="vxs-days__nav">
                    <button type="button" class="vxs-iconbtn" wire:click="stepPoolDay(-1)" @disabled($at === 0) aria-label="Previous show date"><x-heroicon-o-arrow-left /></button>
                    <label class="sr-only" for="vxs-day">Show date</label>
                    <select id="vxs-day" class="vxs-select vxs-days__pick" x-on:change="$wire.selectPoolDay($event.target.value)">
                        <option value="all" @selected($day === 'all')>All dates · {{ $total }}</option>
                        @foreach ($days as $d => $n)
                            <option value="{{ $d }}" @selected($day === $d)>{{ $label($d, 'D, M j') }} · {{ $n }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="vxs-iconbtn" wire:click="stepPoolDay(1)" @disabled($at !== null && $at === $keys->count() - 1) aria-label="Next show date"><x-heroicon-o-arrow-right /></button>
                </div>
                <div class="vxs-days__quick">
                    <button type="button" class="vxs-chip" wire:click="selectPoolDay('all')" aria-pressed="{{ $day === 'all' ? 'true' : 'false' }}"><span>All dates</span> <strong>{{ $total }}</strong></button>
                    @foreach ($quick as $d)
                        <button type="button" class="vxs-chip" wire:click="selectPoolDay('{{ $d }}')" aria-pressed="{{ $day === $d ? 'true' : 'false' }}"><span>{{ $label($d) }}</span> <strong>{{ $days[$d] }}</strong></button>
                    @endforeach
                </div>
            </div>
            <div class="vxs-section__head">
                <h3 class="vxs-subhead">
                    @if ($day === 'all')
                        All {{ $total }} {{ \Illuminate\Support\Str::plural('show', $total) }} ready to pack
                    @else
                        {{ $pool->count() }} {{ \Illuminate\Support\Str::plural('show', $pool->count()) }} ready for {{ $label($day) }}
                    @endif
                </h3>
                @if ($pool->count() > 1)<span class="vxs-hint" aria-hidden="true">Swipe for more <x-heroicon-m-arrow-right /></span>@endif
            </div>
        @endif
        @if ($pool->isEmpty())
            <p class="vxs-empty">No shows waiting. When a stream ends it shows up here{{ $manager ? '' : ' and you get a notification' }}.</p>
        @else
            <div class="vxs-rail" data-vxs-rail x-data="vxsRail" x-on:scroll.passive.debounce.60ms="sync()">
                @foreach ($pool as $run)
                    <article class="vxs-card" wire:key="pool-{{ $run->id }}">
                        <p class="vxs-card__tag">
                            <span class="vxs-dot" aria-hidden="true"></span> {{ $run->started_at ? 'Started, back in the pool' : 'Stream ended' }}
                            @if ($run->show?->is_slow_pack) <span class="vxs-pill">Long job</span>@endif
                        </p>
                        <h3>{{ $run->show?->title ?? 'Show #' . $run->show_id }}</h3>
                        <p class="vxs-card__meta">{{ $meta($run) }}</p>
                        <dl class="vxs-card__facts">
                            <div><dt>To pack</dt><dd>{{ $packages($run) }}</dd></div>
                            <div><dt>Ready since</dt><dd>{{ $run->ready_at?->diffForHumans(short: true) ?? '—' }}</dd></div>
                        </dl>
                        <div class="vxs-card__actions">
                            <button type="button" class="vxs-btn vxs-btn--primary vxs-btn--big" wire:click="claimPoolRun({{ $run->id }})" wire:loading.attr="disabled"><x-heroicon-o-hand-raised /> Take this show</button>
                            @if ($manager)
                                <label class="vxs-btn vxs-btn--ghost vxs-assign" data-native-select>
                                    <x-heroicon-o-user aria-hidden="true" /> <span>Assign to worker</span>
                                    <select aria-label="Give to a worker" x-on:change="if ($event.target.value) { $wire.set('poolAssignees.{{ $run->id }}', $event.target.value, false); $wire.assignPoolRun({{ $run->id }}) }">
                                        <option value="">Give to a worker…</option>
                                        @foreach ($this->teamOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                                    </select>
                                </label>
                            @endif
                        </div>
                        @error('poolAssignees.' . $run->id)<small class="vxs-error">{{ $message }}</small>@enderror
                    </article>
                @endforeach
            </div>
            @include('filament.pages.partials.fulfillment-simple-dots')
        @endif
    </section>

    @unless ($manager)
        @php $comingUp = $this->upcomingAssignments; @endphp
        @if ($comingUp->isNotEmpty())
            <section class="vxs-section" aria-labelledby="vxs-coming">
                <div class="vxs-section__head"><h2 id="vxs-coming">Coming up <span class="vxs-count">{{ $comingUp->count() }}</span></h2></div>
                <p class="vxs-sub">Shows you're assigned to that haven't ended yet. They move to My shows when the stream ends.</p>
                <ul class="vxs-done">
                    @foreach ($comingUp as $show)
                        <li wire:key="coming-{{ $show->id }}">
                            <x-heroicon-m-calendar-days aria-hidden="true" class="vxs-muted-icon" />
                            <span><strong>{{ $show->title }}</strong> · {{ collect([$show->show_date?->format('D, M j'), $show->start_time?->timezone(\App\Support\BusinessTime::zone())->format('g:i A'), $show->channel?->name])->filter()->join(' · ') }}</span>
                            <span class="vxs-pill">Waiting for show to end</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
        @if ($this->recentlyPacked->isNotEmpty())
            <section class="vxs-section" aria-labelledby="vxs-done">
                <div class="vxs-section__head"><h2 id="vxs-done">Recently packed</h2></div>
                <ul class="vxs-done">
                    @foreach ($this->recentlyPacked as $run)
                        <li wire:key="done-{{ $run->id }}">
                            <x-heroicon-m-check-circle aria-hidden="true" />
                            <span><strong>{{ $run->show?->title }}</strong> · {{ $run->finished_at?->diffForHumans(short: true) }}</span>
                            <span class="vxs-pill">{{ $run->status === 'approved' ? 'Signed off' : 'Waiting for sign-off' }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endunless

    @if ($manager)
        <p class="vxs-foot">
            <a href="{{ \App\Filament\Pages\FulfillmentHome::getUrl(['packing' => 'upcoming']) }}" wire:navigate>Show schedule</a>
            · <a href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['tab' => 'issues']) }}" wire:navigate>Problems{{ $this->openIssues->isNotEmpty() ? ' (' . $this->openIssues->count() . ')' : '' }}</a>
            · <a href="{{ \App\Filament\Pages\FulfillmentReports::getUrl() }}" wire:navigate>Reports</a>
        </p>
        @island(name: 'signoff')
            @include('fulfillment.signoff-review')
        @endisland
    @endif
</div>
@script
<script>
    Alpine.data('vxsRail', () => ({
        index: 0, count: 0,
        init() { this.$nextTick(() => this.sync()); },
        sync() {
            const cards = [...this.$el.children];
            this.count = cards.length;
            const left = this.$el.scrollLeft;
            this.index = cards.reduce((best, card, i) => Math.abs(card.offsetLeft - this.$el.offsetLeft - left) < Math.abs(cards[best].offsetLeft - this.$el.offsetLeft - left) ? i : best, 0);
            this.$el.parentElement.querySelectorAll(':scope > .vxs-dots').forEach((dots) => dots.dispatchEvent(new CustomEvent('vxs-rail', { detail: { index: this.index, count: this.count } })));
        },
        go(i) { const card = this.$el.children[i]; if (card) this.$el.scrollTo({ left: card.offsetLeft - this.$el.offsetLeft, behavior: 'smooth' }); },
    }));
</script>
@endscript
</x-filament-panels::page>
