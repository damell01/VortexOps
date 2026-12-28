@php
    use App\Filament\Pages\EndOfStreamForm;
    use App\Support\ShowReportingGoLive;
    use Illuminate\Support\Str;

    $user = auth()->user();
    $tz = $user?->timezone ?: config('app.timezone');
    $next = $this->nextShow();
    $nextStart = $next?->startsAt($tz);
    $n = $this->numbers();
    $counts = $this->counts();
    $reports = $this->reports();
    $money = fn ($v) => '$' . number_format((float) $v, 2);

    // A small picture for each card, picked from the show's title.
    $iconFor = fn (string $t) => match (true) {
        (bool) preg_match('/free|giveaway|givvy|givy|promo/i', $t) => 'heroicon-o-gift',
        (bool) preg_match('/box|pack|sealed|hobby/i', $t) => 'heroicon-o-cube',
        (bool) preg_match('/rapid|fire|banger|1,000|2,000/i', $t) => 'heroicon-o-bolt',
        (bool) preg_match('/slab|grade|psa|\$1/i', $t) => 'heroicon-o-tag',
        (bool) preg_match('/high end|grail|chase|claims/i', $t) => 'heroicon-o-sparkles',
        default => 'heroicon-o-video-camera',
    };
@endphp
<div class="vsh" data-vx-page="streamer-home">
    {{-- The time clock is the first action at sign-in, before the show cards. --}}
    <livewire:clock-widget :compact="true" :key="'streamer-home-clock'" />

    {{-- Welcome and the next show, with a Pokémon peeking in. --}}
    <header class="vsh-hero">
        <span class="vsh-hero-ball" aria-hidden="true"></span>
        <div class="vsh-hero-copy">
            <p class="vsh-hero-date">{{ \App\Support\BusinessTime::local()->format('l, F j, Y') }}<x-vx-help topic="page.my-dashboard" :page="true" /></p>
            <h1>My Dashboard</h1>
            <p>Log your shows and keep your reports up to date.</p>
            <a href="{{ \App\Filament\Pages\MyPokedex::getUrl() }}" wire:navigate class="vsh-dex-link"><span class="vsh-dex-link-ball" aria-hidden="true"></span>My Pokédex</a>
        </div>
        <div class="vsh-next">
            <span class="vsh-next-icon" aria-hidden="true"><x-heroicon-o-calendar-days class="h-6 w-6" /></span>
            @if ($next)
                <div class="min-w-0 flex-1"
                     @if ($nextStart) x-data="{ at: {{ $nextStart->getTimestampMs() }}, now: Date.now(),
                        get left() { return Math.max(0, this.at - this.now) },
                        get text() { const m = Math.floor(this.left / 60000), d = Math.floor(m / 1440), h = Math.floor(m / 60) % 24; return (d ? d + 'd ' : '') + (d || h ? h + 'h ' : '') + (m % 60) + 'm' } }"
                     x-init="setInterval(() => now = Date.now(), 20000)" @endif>
                    <p class="vsh-eyebrow" @if ($nextStart) x-text="left <= 15 * 60000 ? (left > 0 ? 'You\'re on soon!' : 'Starting now') : 'Next show'" @endif>Next show</p>
                    <h2 title="{{ $next->title }}">{{ $next->title }}</h2>
                    <p class="vsh-when">
                        {{ ($nextStart ?? $next->show_date)?->format('D, M j') }} ·
                        @if ($nextStart)
                            {{ $nextStart->format('g:i A T') }} <span class="vsh-count" x-show="left > 0">· in <b x-text="text"></b></span>
                        @else
                            Time TBD
                        @endif
                    </p>
                </div>
            @else
                <div class="min-w-0 flex-1">
                    <p class="vsh-eyebrow">Next show</p>
                    <h2>No upcoming shows yet</h2>
                    <p class="vsh-when">New shows appear here as soon as you're scheduled.</p>
                </div>
            @endif
            <a href="#vsh-reports-title" wire:click="setTab('upcoming')" class="vsh-next-link">{{ $next ? 'View show' : 'My shows' }} <x-heroicon-m-arrow-right class="h-4 w-4" /></a>
        </div>
        @if ($buddy = \App\Support\Buddy::visitor(auth()->user()))
            {{-- Its reactions live in resources/js/buddy.js; wire:ignore.self keeps where it is standing across updates. --}}
            <button type="button" class="vsh-hero-mon" wire:ignore.self data-buddy
                    @if ($next && $nextStart) data-show-at="{{ $nextStart->getTimestampMs() }}" data-show-id="{{ $next->id }}" @endif
                    title="Say hi to {{ \App\Support\Buddy::name($buddy) }}"><span class="vsh-mon-body"><img src="/img/pokemon3d/{{ $buddy }}.gif" alt="Your buddy, {{ \App\Support\Buddy::name($buddy) }}"></span></button>
            <div class="vsh-bubble" wire:ignore.self role="status" aria-live="polite" hidden>
                <span class="vsh-bubble-text" wire:ignore></span>
                <button type="button" class="vsh-bubble-change" wire:click="openBuddyPicker">Change buddy</button>
            </div>
        @endif
    </header>

    @if (\App\Filament\Widgets\StreamerPayPeriodWidget::canView())
        <div class="pt-3"><livewire:app.filament.widgets.streamer-pay-period-widget wire:key="streamer-pay-period" lazy /></div>
    @endif

    {{-- Shows that have aired but not been released to packing yet. --}}
    @php $finishable = $this->finishableShows(); @endphp
    @if ($finishable->isNotEmpty())
        <section class="vsh-reports" aria-labelledby="vsh-finish-title" data-vx-finish-shows>
            <div class="vsh-reports-head">
                <h2 id="vsh-finish-title">Finish a show</h2>
            </div>
            <p class="text-sm text-gray-500 dark:text-gray-400">End a show to notify fulfillment, or submit its report to release it automatically.</p>
            @foreach ($finishable as $show)
                <div class="flex flex-wrap items-center justify-between gap-3 py-2" wire:key="finish-show-{{ $show->id }}">
                    <div class="min-w-0">
                        <p class="font-semibold">{{ $show->title }}</p>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $show->show_date?->isToday() ? 'Today' : $show->show_date?->format('D, M j') }}@if ($show->start_time) · {{ $show->start_time->format('g:i A') }}@endif @if ($show->isLive(\App\Support\BusinessTime::local())) · Live @endif</p>
                    </div>
                    <button type="button" class="vsh-next-link" wire:click="endShow({{ $show->id }})" wire:loading.attr="disabled" wire:target="endShow"
                            wire:confirm="End this show and notify fulfillment? Packing can begin now; you can finish your report separately.">End Show</button>
                </div>
            @endforeach
        </section>
    @endif

    {{-- Every report, as cards. --}}
    <section class="vsh-reports" aria-labelledby="vsh-reports-title">
        <div class="vsh-reports-head">
            <h2 id="vsh-reports-title">Your show reports</h2>
            @if ($counts['to_complete'] > 0)<span class="vsh-chip">{{ number_format($counts['to_complete']) }} to complete</span>@endif
            @if (\App\Filament\Pages\Shows::canAccess())
                <a href="{{ \App\Filament\Pages\Shows::getUrl(panel: 'admin') }}" class="vsh-btn" style="margin-left:auto">
                    <x-heroicon-m-plus class="h-4 w-4" /> Add show
                </a>
            @endif
        </div>
        <div class="vsh-toolbar">
            <nav class="vsh-tabs" aria-label="Report views">
                @foreach (\App\Livewire\StreamerHome::TABS as $key => $label)
                    <button type="button" wire:click="setTab('{{ $key }}')" aria-current="{{ $tab === $key ? 'page' : 'false' }}" @class(['is-active' => $tab === $key])>
                        {{ $label }}@if (in_array($key, ['to_complete', 'changes', 'upcoming'], true)) <span class="vsh-tab-count">{{ number_format($counts[$key]) }}</span>@endif
                    </button>
                @endforeach
            </nav>
            <div class="vsh-tools">
                <label class="vsh-search"><x-heroicon-m-magnifying-glass class="h-5 w-5 text-gray-400" /><span class="sr-only">Search shows</span><input type="search" wire:model.live.debounce.400ms="search" placeholder="Search shows…"></label>
                <label class="vsh-period vsh-range" title="{{ $this->rangeLabel() }}">
                    <x-heroicon-o-calendar class="h-5 w-5 shrink-0" />
                    <span class="sr-only">Show dates</span>
                    <select wire:model.live="range">
                        @foreach (\App\Livewire\StreamerHome::RANGES as $value => $label)<option value="{{ $value }}">{{ $value === $range && $value !== '' ? $this->rangeLabel() : $label }}</option>@endforeach
                    </select>
                </label>
            </div>
        </div>

        <div class="vsh-loading" wire:loading.flex wire:target="setTab,search,range,perPage,gotoPage,nextPage,previousPage,period" role="status">
            <span class="vsh-ball" aria-hidden="true"></span> Loading shows…
        </div>
        <div class="vsh-grid" wire:loading.class="opacity-60" wire:target="setTab,search,range,perPage,gotoPage,nextPage,previousPage">
            @forelse ($reports as $show)
                @php
                    $entry = $show->streamerLogEntry;
                    $items = (int) ($entry?->items_count ?? 0);
                    $gives = (int) ($entry?->giveaway_quantity ?? 0);
                    $filed = $entry?->submitted_at !== null;
                    $url = EndOfStreamForm::getUrl(['showId' => $show->id]);
                    $scheduled = $tab === 'upcoming';
                    $pay = $show->payouts;
                    [$state, $tone, $action, $solid] = match (true) {
                        $entry?->status === 'changes_requested' => ['Needs changes', 'rose', 'Fix report', false],
                        $filed && $entry->status === 'admin_approved' => ['Approved', 'green', 'View report', false],
                        $filed => ['Submitted', 'blue', 'View report', false],
                        ! ShowReportingGoLive::covers($show->show_date) => ['Previous show', 'gray', 'View show', false],
                        $entry && ($items > 0 || $entry->draft_saved_at) => ['Draft', 'amber', 'Continue report', false],
                        $scheduled => [$show->show_date?->isToday() ? 'Today' : 'Scheduled', 'violet', 'Log hours & items', true],
                        default => ['Not started', 'rose', 'Log hours & items', true],
                    };
                    $saved = $entry && ! $filed ? ($entry->draft_saved_at ?? ($items > 0 ? $entry->updated_at : null)) : null;
                @endphp
                <article class="vsh-card" wire:key="vsh-show-{{ $show->id }}">
                    <div class="vsh-card-top">
                        <span class="vsh-card-icon"><x-filament::icon :icon="$iconFor((string) $show->title)" class="h-6 w-6" /></span>
                        <div class="min-w-0 flex-1">
                            <p class="vsh-meta">{{ $show->show_date?->format('M j, Y') }}@if ($show->channel) · {{ $show->channel->name }}@endif</p>
                            <h3 title="{{ $show->title }}">{{ $show->title ?: 'Show #' . $show->id }}</h3>
                        </div>
                        <span class="vsh-pill vsh-{{ $tone }}">{{ $state }}</span>
                    </div>
                    @php
                        $gross = (float) ($show->gross_revenue ?? 0);
                        $net = \App\Support\ProfitShareFormula::earningsForShow($show);
                    @endphp
                    {{-- What the show made on Whatnot, then what the report holds. --}}
                    <dl class="vsh-figs vsh-figs--money">
                        <div><dt>Sales</dt><dd>{{ $gross > 0 ? $money($gross) : '—' }}</dd></div>
                        <div><dt>Whatnot net</dt><dd>{{ $net !== null ? $money($net) : '—' }}</dd></div>
                        @if ($pay->isNotEmpty())
                            @php $paidShowPayouts = $pay->filter(fn ($p) => $p->status === 'paid' || $p->batch?->status === 'paid'); @endphp
                            @if ($paidShowPayouts->isNotEmpty())
                                <div><dt>Paid</dt><dd class="vsh-paid">{{ $money($paidShowPayouts->sum('calculated_payout')) }}</dd><p class="vsh-meta">Marked paid</p></div>
                            @endif
                        @endif
                    </dl>
                    <p class="vsh-counts"><span>Items logged <b>{{ number_format($items) }}</b></span><span aria-hidden="true">·</span><span>Giveaways <b>{{ number_format($gives) }}</b></span>@if ($saved)<span class="vsh-saved">Saved {{ $saved->diffForHumans() }}</span>@endif</p>
                    @if ($action)
                        <a href="{{ $url }}" @class(['vsh-btn', 'is-solid' => $solid])>
                            <x-filament::icon :icon="$solid ? 'heroicon-o-list-bullet' : ($filed ? 'heroicon-o-eye' : 'heroicon-o-document-text')" class="h-5 w-5" />
                            {{ $action }}
                        </a>
                    @else
                        <p class="vsh-later">{{ $show->start_time ? 'Starts ' . $show->start_time->format('g:i A') . ' · ' : '' }}Open your report to log items and hours.</p>
                    @endif
                    @if ($entry?->hasPendingRevisionRequest())
                        <p class="vsh-asked"><x-heroicon-m-chat-bubble-left-ellipsis class="h-4 w-4 shrink-0" /> You asked to reopen this. An admin will reply.</p>
                    @elseif ($entry?->canRequestRevision())
                        <button type="button" class="vsh-ask" wire:click="askForChanges({{ $show->id }})">Need to change something?</button>
                    @endif
                </article>
            @empty
                @php
                    [$emptyMon, $emptyTitle, $emptyText] = match ($tab) {
                        'to_complete' => ['eevee', "You're all caught up!", 'Every show you were on has a report filed.'],
                        'upcoming' => ['snorlax', 'Nothing scheduled yet', 'Snorlax is napping until your next show is booked.'],
                        default => ['psyduck', 'No shows here', 'Try another tab or date range.'],
                    };
                @endphp
                <div @class(['vsh-empty', 'is-sleepy' => $emptyMon === 'snorlax'])>
                    <img src="/img/pokemon3d/{{ $emptyMon }}.gif" alt="" aria-hidden="true">
                    @if ($emptyMon === 'snorlax')<span class="vsh-zzz" aria-hidden="true">z<i>z</i><b>z</b></span>@endif
                    <p class="font-semibold">{{ $emptyTitle }}</p>
                    <p class="vsh-meta">{{ $emptyText }}</p>
                </div>
            @endforelse
        </div>

        @if ($reports->total() > 0)
            @php
                $pages = $reports->lastPage();
                $cur = $reports->currentPage();
                $show = collect([1, $cur - 1, $cur, $cur + 1, $pages])->filter(fn ($p) => $p >= 1 && $p <= $pages)->unique()->sort()->values();
            @endphp
            <div class="vsh-pager">
                <p class="vsh-meta">Showing {{ $reports->firstItem() }}–{{ $reports->lastItem() }} of {{ number_format($reports->total()) }} {{ Str::plural('show', $reports->total()) }}</p>
                <nav class="vsh-pages" aria-label="Pages">
                    <button type="button" wire:click="previousPage" @disabled($reports->onFirstPage())><x-heroicon-m-chevron-left class="h-4 w-4" /> Previous</button>
                    @foreach ($show as $i => $p)
                        @if ($i > 0 && $p - $show[$i - 1] > 1)<span aria-hidden="true">…</span>@endif
                        <button type="button" wire:click="gotoPage({{ $p }})" @class(['is-active' => $p === $cur]) aria-current="{{ $p === $cur ? 'page' : 'false' }}">{{ $p }}</button>
                    @endforeach
                    <button type="button" wire:click="nextPage" @disabled(! $reports->hasMorePages())>Next <x-heroicon-m-chevron-right class="h-4 w-4" /></button>
                </nav>
                <label class="vsh-period"><span class="sr-only">Shows per page</span>
                    <select wire:model.live="perPage">@foreach ([6, 12, 24] as $pp)<option value="{{ $pp }}">{{ $pp }} / page</option>@endforeach</select>
                </label>
            </div>
        @endif
    </section>

    <div class="flex flex-wrap items-center gap-3 py-2"><livewire:inventory-recent-changes wire:key="streamer-dashboard-inventory-changes" /></div>

    <section class="vsh-performance" aria-labelledby="vsh-performance-title">
        <div class="vsh-performance-head">
            <div><h2 id="vsh-performance-title">Your performance</h2><p>{{ $n['dates'] }} · {{ \App\Support\BusinessTime::zone() }}</p></div>
            <label class="vsh-period">
                <x-heroicon-o-calendar class="h-5 w-5 shrink-0" />
                <span class="sr-only">Performance period</span>
                <select wire:model.live="period" aria-label="Performance period">
                    @foreach (\App\Livewire\StreamerHome::PERIODS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
            </label>
        </div>
        <div class="vsh-stats vsh-performance-stats" wire:loading.class="opacity-60" wire:target="period">
            @foreach ([
                ['heroicon-o-shopping-cart', 'violet', 'Gross sales', $money($n['gross']), 'Full sales of shows you hosted or cohosted. This is not your personal pay.'],
                ['heroicon-o-document-check', 'green', 'Paid pay runs', $money($n['paid']), 'Only payouts marked paid, grouped by show date rather than payment date.'],
                ['heroicon-o-calendar-days', 'violet', 'Shows', number_format($n['shows']), 'Shows you hosted or cohosted that have started in this period. Upcoming and cancelled shows are excluded.'],
                ['heroicon-o-video-camera', 'blue', 'Streaming hours', number_format($n['hours'], 1).'h', 'Imported show duration, using your reported hours when duration is unavailable. This is not payroll hours worked.'],
                ['heroicon-o-arrow-trending-up', 'green', 'Sales / streaming hour', $n['gross_per_hour'] === null ? '—' : $money($n['gross_per_hour']), 'Combined sales divided by matching streaming hours. Shows with no duration are excluded from both sides.'],
                ['heroicon-o-chart-bar', 'green', 'Gross profit / streaming hour', $n['profit_per_hour'] === null ? '—' : $money($n['profit_per_hour']), 'Whatnot earnings minus approved product costs, divided by matching streaming hours. Before payroll and overhead. Missing costs are excluded.'],
                ['heroicon-o-banknotes', 'amber', 'Whatnot earnings', $n['earnings'] === null ? 'Pending' : $money($n['earnings']), 'Settled earnings where available, otherwise the Whatnot estimate, before product costs and pay. This is not your personal payout.'],
            ] as [$icon, $tone, $label, $value, $tip])
                <div class="vsh-stat">
                    <span class="vsh-stat-icon vsh-{{ $tone }}"><x-filament::icon :icon="$icon" class="h-5 w-5" /></span>
                    <div class="min-w-0">
                        <p class="vsh-stat-label">{{ $label }} <span class="vsh-tip" title="{{ $tip }}" tabindex="0" aria-label="{{ $tip }}"><x-heroicon-o-information-circle class="h-4 w-4" /></span></p>
                        <p class="vsh-stat-value">{{ $value }}</p>
                    </div>
                </div>
            @endforeach
        </div>
        <div class="vsh-performance-summary">
            <span><small>Average sales / show</small><b>{{ $n['gross_per_show'] === null ? '—' : $money($n['gross_per_show']) }}</b></span>
            <span><small>Net units sold</small><b>{{ number_format($n['units']) }}</b></span>
            <span class="vsh-performance-best"><small>Top show by sales</small><b>{{ $n['best_show'] ?? 'No shows yet' }}</b>@if ($n['best_gross'] !== null)<small>{{ $money($n['best_gross']) }}</small>@endif</span>
        </div>
        <p class="vsh-performance-note">Show sales and earnings include your cohosted shows. Paid pay totals include only your own payouts marked paid, grouped by show date. {{ $n['timed_shows'] }} of {{ $n['shows'] }} shows have streaming hours. Gross profit/hour includes {{ $n['profit_timed_shows'] }} shows with recorded costs and hours.@if ($n['earnings_pending']) {{ $n['earnings_pending'] }} shows are awaiting Whatnot earnings and excluded from the earnings total.@endif</p>
        <p class="vsh-performance-note" wire:loading wire:target="period" role="status">Updating your performance…</p>
    </section>

    @if (\App\Livewire\StreamerLeaderboard::canView())
        @vite('resources/js/colosseum.js')<livewire:streamer-leaderboard :arena-compact="true" :key="'streamer-home-leaderboard'" lazy />
    @endif

    {{-- Choose a dashboard buddy: asked once, changeable from the banner or Profile. --}}
    @if ($buddyPrompt)
        <div class="vsh-modal-backdrop" wire:click="skipBuddy"></div>
        <div class="vsh-modal vsh-buddy-modal" data-vx-dialog role="dialog" aria-modal="true" aria-labelledby="vsh-buddy-title" x-data x-on:keydown.escape.window="$event.isTrusted && $wire.skipBuddy()">
            <h2 id="vsh-buddy-title">Choose your dashboard buddy</h2>
            <p class="vsh-meta">They peek in on your dashboard. You can change this any time under Profile → Dashboard buddy.</p>
            <div class="vsh-buddy-grid">
                @foreach (\App\Support\Buddy::CHOICES as $choice)
                    <button type="button" wire:click="chooseBuddy('{{ $choice }}')" @class(['is-current' => auth()->user()?->buddy === $choice])>
                        <img src="/img/pokemon3d/{{ $choice }}.gif" alt="" aria-hidden="true">
                        <span>{{ \App\Support\Buddy::name($choice) }}</span>
                    </button>
                @endforeach
                <button type="button" wire:click="chooseBuddy('random')" @class(['is-current' => auth()->user()?->buddy === 'random'])><span class="vsh-buddy-icon">🎲</span><span>Random daily</span></button>
                <button type="button" wire:click="chooseBuddy('none')" @class(['is-current' => auth()->user()?->buddy === 'none'])><span class="vsh-buddy-icon">✕</span><span>None</span></button>
            </div>
            <div class="vsh-modal-actions"><button type="button" class="vsh-btn" wire:click="skipBuddy">Skip for now</button></div>
        </div>
    @endif

    {{-- Asking for a filed report back: a centered pop-up. --}}
    @if ($revisionFor && ($asking = $this->revisionShow()))
        <div class="vsh-modal-backdrop" wire:click="cancelRevisionRequest"></div>
        <div class="vsh-modal" data-vx-dialog role="dialog" aria-modal="true" aria-labelledby="vsh-ask-title" x-data x-on:keydown.escape.window="$event.isTrusted && $wire.cancelRevisionRequest()">
            <h2 id="vsh-ask-title">Ask to change this report</h2>
            <p class="vsh-meta">{{ $asking->title }} · {{ $asking->show_date?->format('M j, Y') }}</p>
            <label class="vsh-field">What needs changing?
                <textarea wire:model="revisionReason" rows="3" placeholder="e.g. I logged the wrong item" x-init="$el.focus()"></textarea>
            </label>
            <p class="vsh-meta">The report stays as filed until an admin reopens it for you.</p>
            <div class="vsh-modal-actions">
                <button type="button" class="vsh-btn" wire:click="cancelRevisionRequest">Cancel</button>
                <button type="button" class="vsh-btn is-solid" wire:click="submitRevisionRequest" wire:loading.attr="disabled" wire:target="submitRevisionRequest">Send request</button>
            </div>
        </div>
    @endif

<style>
    .vsh { --vsh-line: rgb(229 231 235); --vsh-card: #fff; --vsh-muted: rgb(107 114 128); display:flex; flex-direction:column; gap:1rem; }
    .dark .vsh { --vsh-line: rgb(55 65 81); --vsh-card: rgb(17 24 39); --vsh-muted: rgb(156 163 175); }
    .vsh-violet { --c:#7c3aed; } .vsh-green { --c:#059669; } .vsh-blue { --c:#2563eb; } .vsh-amber { --c:#d97706; } .vsh-rose { --c:#e11d48; } .vsh-gray { --c:#6b7280; }
    .dark .vsh-violet { --c:#a78bfa; } .dark .vsh-green { --c:#34d399; } .dark .vsh-blue { --c:#60a5fa; } .dark .vsh-amber { --c:#fbbf24; } .dark .vsh-rose { --c:#fb7185; } .dark .vsh-gray { --c:#9ca3af; }

    .vsh-hero { position:relative; display:flex; flex-wrap:wrap; align-items:center; gap:1.25rem 2rem; padding:1.6rem 11rem 1.6rem 2rem; border-radius:1.25rem; overflow:hidden; color:#fff;
        background: radial-gradient(120% 140% at 85% 0%, #7c3aed 0%, transparent 55%), linear-gradient(110deg, #1e1b4b 0%, #312e81 45%, #4c1d95 100%); box-shadow: 0 18px 40px -24px rgb(76 29 149 / .8); }
    .vsh-hero-ball { position:absolute; left:-2.2rem; top:50%; width:9rem; height:9rem; transform:translateY(-50%); border-radius:50%; opacity:.16;
        background: radial-gradient(circle at 50% 50%, transparent 0 1.2rem, #fff 1.2rem 1.6rem, transparent 1.6rem), linear-gradient(transparent 46%, #fff 46% 54%, transparent 54%); border:.4rem solid #fff; }
    .vsh-hero-copy { position:relative; flex:1 1 20rem; min-width:0; padding-left:1.5rem; }
    .vsh-hero-date { font-size:.85rem; opacity:.85; font-weight:500; }
    .vsh-dex-link { display:inline-flex; align-items:center; gap:.4rem; margin-top:.6rem; padding:.3rem .75rem .3rem .35rem; border-radius:999px; background: rgb(255 255 255 / .14); color:#fff; font-size:.8rem; font-weight:700; text-decoration:none; transition: background .15s; }
    .vsh-dex-link:hover { background: rgb(255 255 255 / .24); }
    .vsh-dex-link-ball { width:1.15rem; height:1.15rem; background: url('/img/pokeball.svg') center / contain no-repeat; }
    .vsh-hero .vx-help-btn--page { margin-left:.6rem; background: rgb(255 255 255 / .16); color:#fff; vertical-align:0; }
    .vsh-hero .vx-help-btn--page:hover { background: rgb(255 255 255 / .26); }
    .vsh-hero h1 { margin:.2rem 0 .35rem; font-size:clamp(1.6rem, 3vw, 2.4rem); font-weight:800; line-height:1.1; letter-spacing:-.02em; }
    .vsh-hero-copy > p:last-child { opacity:.85; }
    .vsh-wave { display:inline-block; transform-origin: 70% 80%; animation: vsh-wave 1.6s ease-in-out 1 .4s; }
    @keyframes vsh-wave { 0%,100% { transform:rotate(0) } 20%,60% { transform:rotate(14deg) } 40%,80% { transform:rotate(-8deg) } }
    .vsh-next { position:relative; display:flex; align-items:center; gap:1.25rem; padding:1rem 1.25rem; min-width:0; max-width:32rem; flex:1 1 22rem; border:1px solid rgb(255 255 255 / .18); border-radius:1rem; background: rgb(255 255 255 / .08); backdrop-filter: blur(4px); }
    .vsh-next > div:first-child { flex:1; }
    .vsh-eyebrow { font-size:.7rem; font-weight:700; letter-spacing:.1em; text-transform:uppercase; opacity:.8; }
    .vsh-next h2 { margin-top:.15rem; font-size:1.1rem; font-weight:700; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .vsh-count { display:flex; align-items:baseline; gap:.45rem; margin:.15rem 0; font-size:1.6rem; font-weight:800; font-variant-numeric: tabular-nums; letter-spacing:-.01em; }
    .vsh-count i { font-style:normal; opacity:.6; font-weight:600; }
    .vsh-when { font-size:.8rem; opacity:.85; }
    .vsh-next-link { display:inline-flex; align-items:center; gap:.35rem; padding-left:1.25rem; border-left:1px solid rgb(255 255 255 / .2); font-weight:600; font-size:.9rem; white-space:nowrap; align-self:stretch; }
    .vsh-next-link:hover { text-decoration: underline; }
    .vsh-hero-mon { position:absolute; right:1.5rem; bottom:-.3rem; height:8.25rem; width:auto; image-rendering:pixelated; filter: drop-shadow(0 10px 16px rgb(0 0 0 / .35)); animation: vsh-bob 3.2s ease-in-out 2; }
    @keyframes vsh-bob { 0%,100% { transform: translateY(0) } 50% { transform: translateY(-6px) } }

    .vsh-numbers-head { display:flex; align-items:center; justify-content:space-between; gap:.75rem; margin-bottom:-.25rem; }
    .vsh-numbers-head h2 { font-size:1.05rem; font-weight:700; }
    .vsh-numbers-head .vsh-period { min-height:2.4rem; }
    .vsh-stats { display:grid; gap:.9rem; grid-template-columns: repeat(2, minmax(0,1fr)); }
    @media (min-width: 1000px) { .vsh-stats { grid-template-columns: repeat(4, minmax(0,1fr)); } }
    .vsh-stat { display:flex; align-items:center; gap:.9rem; padding:1rem 1.1rem; border:1px solid var(--vsh-line); border-radius:1rem; background: var(--vsh-card); min-width:0; }
    .vsh-stat-icon { display:grid; place-items:center; flex:none; width:3rem; height:3rem; border-radius:.85rem; color: var(--c); background: color-mix(in srgb, var(--c) 13%, transparent); }
    .vsh-stat-label { font-size:.85rem; color: var(--vsh-muted); }
    .vsh-stat > div { flex:1; }
    .vsh-stat-value { display:flex; flex-wrap:wrap; align-items:center; gap:.15rem .4rem; font-size:clamp(1.1rem, 1.55vw, 1.5rem); line-height:1.2; font-weight:800; font-variant-numeric: tabular-nums; overflow-wrap:anywhere; }
    .vsh-tip { flex:none; display:inline-flex; }
    .vsh-tip { color: var(--vsh-muted); cursor: help; }
    .vsh-period { display:inline-flex; align-items:center; gap:.5rem; align-self:start; min-height:2.75rem; padding:0 .25rem 0 .85rem; border:1px solid var(--vsh-line); border-radius:.8rem; background: var(--vsh-card); }
    .vsh-period select { border:0 !important; background-color:transparent !important; outline:0; font-size:.875rem; font-weight:500; padding:.5rem 2rem .5rem .25rem; box-shadow:none; }
    .vsh-period select:focus { box-shadow:none; outline:none; }
    .dark .vsh-period select { color:#e5e7eb; }

    .vsh-reports { display:flex; flex-direction:column; gap:1rem; }
    .vsh-reports-head { display:flex; align-items:center; gap:.75rem; }
    .vsh-reports-head h2 { font-size:1.3rem; font-weight:800; }
    .vsh-chip { padding:.2rem .6rem; border-radius:.5rem; font-size:.75rem; font-weight:600; color: #4c1d95; background: #ede9fe; }
    .dark .vsh-chip { color:#ddd6fe; background: rgb(76 29 149 / .45); }
    .vsh-toolbar { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem; }
    .vsh-tabs { display:flex; gap:.35rem; overflow-x:auto; max-width:100%; }
    .vsh-tabs button { display:inline-flex; align-items:center; gap:.45rem; padding:.55rem .95rem; border-radius:.7rem; font-size:.875rem; font-weight:600; color: var(--vsh-muted); white-space:nowrap; transition: background-color .15s, color .15s; }
    .vsh-tabs button:hover { color: rgb(17 24 39); }
    .dark .vsh-tabs button:hover { color:#fff; }
    .vsh-tabs button.is-active { color:#fff; background: linear-gradient(135deg, #6d28d9, #7c3aed); box-shadow: 0 6px 14px -8px rgb(109 40 217 / .9); }
    .vsh-tab-count { min-width:1.4rem; padding:0 .4rem; border-radius:999px; font-size:.72rem; line-height:1.4rem; text-align:center; background: rgb(0 0 0 / .07); }
    .dark .vsh-tab-count { background: rgb(255 255 255 / .1); }
    .vsh-tabs button.is-active .vsh-tab-count { background:#fff; color:#4c1d95; }
    .vsh-tools { display:flex; flex-wrap:wrap; gap:.6rem; }
    .vsh-search { display:flex; align-items:center; gap:.5rem; min-height:2.75rem; padding:0 .85rem; border:1px solid var(--vsh-line); border-radius:.8rem; background: var(--vsh-card); min-width:13rem; }
    .vsh-search input { border:0; background:transparent; font-size:.875rem; padding:.5rem 0; box-shadow:none; min-width:0; flex:1; }
    .vsh-search input:focus { outline:none; box-shadow:none; }
    .vsh-search:focus-within { border-color:#8b5cf6; }

    .vsh-grid { display:grid; gap:1rem; grid-template-columns: 1fr; transition: opacity .15s; }
    @media (min-width: 768px) { .vsh-grid { grid-template-columns: repeat(2, minmax(0,1fr)); } }
    @media (min-width: 1200px) { .vsh-grid { grid-template-columns: repeat(3, minmax(0,1fr)); } }
    .vsh-card { display:flex; flex-direction:column; gap:.9rem; padding:1.1rem 1.2rem 1.2rem; border:1px solid var(--vsh-line); border-radius:1rem; background: var(--vsh-card); transition: box-shadow .15s, transform .15s; min-width:0; }
    .vsh-card:hover { box-shadow: 0 12px 26px -16px rgb(76 29 149 / .45); transform: translateY(-1px); }
    .vsh-card-top { display:flex; align-items:flex-start; gap:.9rem; padding-bottom:.85rem; border-bottom:1px solid var(--vsh-line); }
    .vsh-card-icon { display:grid; place-items:center; flex:none; width:3rem; height:3rem; border-radius:.8rem; color:#7c3aed; background:#f1ecff; }
    .dark .vsh-card-icon { color:#c4b5fd; background: rgb(76 29 149 / .35); }
    .vsh-card h3 { font-size:1.02rem; font-weight:700; line-height:1.3; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
    .vsh-meta { font-size:.78rem; color: var(--vsh-muted); }
    .vsh-pill { flex:none; padding:.2rem .6rem; border-radius:.45rem; font-size:.72rem; font-weight:700; color: var(--c); background: color-mix(in srgb, var(--c) 12%, transparent); white-space:nowrap; }
    .vsh-figs { display:grid; grid-template-columns: 1fr 1fr; }
    .vsh-figs > div + div { padding-left:1rem; border-left:1px solid var(--vsh-line); }
    .vsh-figs dt { font-size:.8rem; color: var(--vsh-muted); }
    .vsh-figs dd { font-size:1.25rem; font-weight:800; font-variant-numeric: tabular-nums; }
    .vsh-figs--money { padding:.6rem .75rem; margin:0 -.1rem; border-radius:.75rem; background: color-mix(in srgb, #7c3aed 5%, var(--vsh-card)); }
    .vsh-figs--money dd { font-size:1.02rem; overflow-wrap:anywhere; }
    .vsh-btn { display:flex; align-items:center; justify-content:center; gap:.55rem; min-height:2.75rem; margin-top:auto; border:1.5px solid #7c3aed; border-radius:.75rem; font-weight:700; color:#6d28d9; background: var(--vsh-card); transition: background-color .15s, box-shadow .15s; }
    .dark .vsh-btn { color:#c4b5fd; border-color:#8b5cf6; }
    .vsh-btn:hover { background: color-mix(in srgb, #7c3aed 7%, var(--vsh-card)); }
    .vsh-btn.is-solid { color:#fff; border-color:transparent; background: linear-gradient(135deg, #6d28d9, #7c3aed); box-shadow: 0 8px 18px -10px rgb(109 40 217 / .9); }
    .vsh-btn.is-solid:hover { background: linear-gradient(135deg, #5b21b6, #6d28d9); }
    .vsh-figs:has(> div:nth-child(3)) { grid-template-columns: repeat(3, minmax(0,1fr)); }
    .vsh-figs > div:nth-child(3) { padding-left:1rem; border-left:1px solid var(--vsh-line); }
    .vsh-paid { color:#059669; }
    .dark .vsh-paid { color:#34d399; }
    .vsh-later { margin-top:auto; padding:.7rem; border-radius:.75rem; text-align:center; font-size:.85rem; color: var(--vsh-muted); background: color-mix(in srgb, #7c3aed 6%, var(--vsh-card)); }
    .vsh-ask { align-self:center; margin-top:-.35rem; font-size:.8rem; font-weight:600; color: var(--vsh-muted); }
    .vsh-ask:hover { color:#7c3aed; text-decoration: underline; }
    .vsh-asked { display:flex; align-items:center; gap:.4rem; margin-top:-.35rem; font-size:.8rem; color:#2563eb; }
    .vsh-modal-backdrop { position:fixed; inset:0; z-index:90; background: rgb(15 23 42 / .5); backdrop-filter: blur(3px); }
    .vsh-modal { position:fixed; z-index:91; top:50%; left:50%; transform:translate(-50%,-50%); width:min(30rem, calc(100vw - 2rem)); display:flex; flex-direction:column; gap:.75rem; padding:1.4rem; border-radius:1.1rem; background: var(--vsh-card); border:1px solid var(--vsh-line); box-shadow: 0 24px 60px -18px rgb(46 16 101 / .45); }
    .vsh-modal h2 { font-size:1.15rem; font-weight:800; }
    .vsh-field { display:flex; flex-direction:column; gap:.35rem; font-size:.85rem; font-weight:600; }
    .vsh-field textarea { border:1px solid var(--vsh-line); border-radius:.75rem; padding:.65rem .8rem; font-weight:400; background: var(--vsh-card); }
    .vsh-field textarea:focus { outline:none; border-color:#8b5cf6; box-shadow:0 0 0 3px rgb(139 92 246 / .2); }
    .vsh-modal-actions { display:flex; justify-content:flex-end; gap:.5rem; }
    .vsh-modal-actions .vsh-btn { margin-top:0; padding:0 1.1rem; }
    .vsh-empty { grid-column: 1 / -1; display:flex; flex-direction:column; align-items:center; gap:.25rem; padding:2.5rem 1rem; border:1px dashed var(--vsh-line); border-radius:1rem; text-align:center; }
    .vsh-empty img { height:4rem; image-rendering:pixelated; margin-bottom:.4rem; }

    .vsh-pager { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem; }
    .vsh-pages { display:flex; flex-wrap:wrap; align-items:center; gap:.4rem; }
    .vsh-pages button { display:inline-flex; align-items:center; gap:.3rem; min-width:2.6rem; min-height:2.6rem; padding:0 .8rem; justify-content:center; border:1px solid var(--vsh-line); border-radius:.65rem; background: var(--vsh-card); font-size:.875rem; font-weight:600; }
    .vsh-pages button.is-active { color:#fff; border-color:transparent; background:#7c3aed; }
    .vsh-pages button:disabled { opacity:.45; cursor:default; }
    .vsh-pages span { padding:0 .25rem; color: var(--vsh-muted); }

    @media (max-width: 760px) {
        .vsh-hero { padding:1.25rem 1.25rem 7rem; }
        .vsh-hero-copy { padding-left:0; }
        .vsh-hero-ball { display:none; }
        .vsh-hero-mon { height:6.5rem; right:1rem; }
        .vsh-next { flex-direction:column; align-items:flex-start; gap:.5rem; }
        .vsh-next > div:first-child { width:100%; }
        .vsh-next-link { border-left:0; padding-left:0; }
        .vsh-stats { grid-template-columns: 1fr 1fr; }
        .vsh-stat { padding:.85rem; gap:.65rem; }
        .vsh-stat-icon { width:2.4rem; height:2.4rem; }
        .vsh-stat-value { font-size:1.15rem; }
        .vsh-tools { width:100%; display:grid; grid-template-columns:1fr; }
        .vsh-search { min-width:0; }
        .vsh-tools .vsh-period { width:100%; grid-column: 1 / -1; }
        .vsh-period { padding:0; border:0; background:transparent; min-height:0; }
        .vsh-period > svg { display:none; }
        .vsh-period select { flex:1; }
    }
    @media (prefers-reduced-motion: reduce) { .vsh-wave, .vsh-hero-mon { animation:none; } .vsh-card, .vsh-card:hover { transition:none; transform:none; } }

    /* ── Compact pass: the first row of show cards should be on screen without scrolling. ── */
    .vsh { gap:.85rem; }
    .vsh-hero { padding:1rem 6.5rem 1rem 1.75rem; gap:.85rem 1.5rem; border-radius:1.1rem; }
    .vsh-hero-ball { width:6.5rem; height:6.5rem; left:-2rem; border-width:.3rem; }
    .vsh-hero-copy { flex:1 1 18rem; padding-left:1.1rem; }
    .vsh-hero-date { font-size:.78rem; }
    .vsh-hero h1 { margin:.05rem 0 .15rem; font-size:clamp(1.3rem, 2.1vw, 1.8rem); }
    .vsh-hero-copy > p:last-child { font-size:.88rem; }
    .vsh-next { flex:1 1 24rem; max-width:34rem; gap:.85rem; padding:.65rem .9rem; border-radius:.9rem; }
    .vsh-next-icon { display:grid; place-items:center; flex:none; width:2.5rem; height:2.5rem; border-radius:.7rem; background: rgb(255 255 255 / .12); }
    .vsh-next h2 { margin-top:.05rem; font-size:1rem; }
    .vsh-when { font-size:.78rem; }
    .vsh-count { display:inline; margin:0; font-size:inherit; font-weight:500; }
    .vsh-count b { font-weight:800; font-variant-numeric: tabular-nums; }
    .vsh-next-link { padding-left:1rem; font-size:.85rem; }
    .vsh-hero-mon { height:3.75rem; right:1.4rem; bottom:.5rem; animation:none; filter: drop-shadow(0 4px 8px rgb(0 0 0 / .35)); }

    .vsh-stats { gap:.75rem; }
    @media (min-width: 1000px) { .vsh-stats { grid-template-columns: repeat(4, minmax(0,1fr)) auto; } }
    .vsh-stats > .vsh-period--stats { grid-column: 1 / -1; justify-self:end; }
    @media (min-width: 1000px) { .vsh-stats > .vsh-period--stats { grid-column:auto; align-self:center; } }
    .vsh-stat { gap:.75rem; padding:.7rem .9rem; border-radius:.9rem; }
    .vsh-stat-icon { width:2.4rem; height:2.4rem; border-radius:.7rem; }
    .vsh-stat-label { display:flex; align-items:center; gap:.3rem; font-size:.78rem; }
    .vsh-stat-value { font-size:clamp(1.05rem, 1.4vw, 1.35rem); }
    .vsh-period { min-height:2.5rem; }

    .vsh .vx-clock .vxw-card-body { padding:.6rem 1rem; }
    .vsh .vx-clock .vx-clock-big { font-size:17px; }
    .vsh .vx-clock .vx-clock-dot { width:2.4rem; height:2.4rem; }
    .vsh .vx-clock .vxw-eyebrow { display:none; }

    .vsh-reports { gap:.75rem; }
    .vsh-reports-head h2 { font-size:1.15rem; }
    .vsh-tabs button { padding:.45rem .8rem; border-radius:.6rem; }
    .vsh-tabs button.is-active { color:#6d28d9; background:#f1ecff; box-shadow: inset 0 -2px 0 #7c3aed; }
    .dark .vsh-tabs button.is-active { color:#ddd6fe; background: rgb(124 58 237 / .2); box-shadow: inset 0 -2px 0 #a78bfa; }
    .vsh-tabs button.is-active .vsh-tab-count { background:#7c3aed; color:#fff; }
    .vsh-search, .vsh-tools .vsh-period { min-height:2.5rem; }

    .vsh-grid { gap:.85rem; }
    .vsh-card { gap:.6rem; padding:.85rem 1rem .9rem; }
    .vsh-card-top { gap:.75rem; padding-bottom:.6rem; }
    .vsh-card-icon { width:2.5rem; height:2.5rem; border-radius:.7rem; }
    .vsh-card h3 { font-size:.98rem; }
    .vsh-figs--money { padding:0; margin:0; background:none; }
    .vsh-figs--money dt { font-size:.75rem; }
    .vsh-figs--money dd { font-size:1.05rem; }
    .vsh-counts { display:flex; flex-wrap:wrap; align-items:center; gap:.2rem .5rem; font-size:.8rem; color: var(--vsh-muted); }
    .vsh-counts b { color: rgb(17 24 39); font-weight:700; }
    .dark .vsh-counts b { color:#f3f4f6; }
    .vsh-saved { margin-left:auto; font-size:.75rem; }
    .vsh-btn { min-height:2.5rem; border-radius:.65rem; font-size:.92rem; }
    .vsh-later { padding:.55rem; font-size:.8rem; }
    /* The dashboard has no page title of its own; drop the empty header's space. */
    /* The dashboard has no page title, so its header padding is just empty space. */
    .fi-page-header-main-ctn:has(.vsh) { padding-top:14px; }
    .fi-page-content:has(.vsh) { padding-top:0; }
    @media (max-width: 760px) {
        .vsh-hero { padding:1rem 4.25rem 1rem 1rem; }
        .vsh-hero-mon { height:2.75rem; top:.8rem; bottom:auto; right:.8rem; }
        .vsh-next { display:grid; grid-template-columns:auto minmax(0,1fr); align-items:center; gap:.4rem .75rem; margin-right:-3.25rem; }
        .vsh-next > div { min-width:0; }
        .vsh-next-link { grid-column:2; justify-self:start; margin:0; padding:0; border-left:0; }
        .vsh-stat { padding:.65rem .75rem; }
        .vsh-stat-icon { display:none; }
        .vsh-stat-value { font-size:1.05rem; white-space:nowrap; overflow-wrap:normal; }
        .vsh-stats > .vsh-period--stats { justify-self:stretch; }
    }

    /* Pokémon touches */
    /* The buddy (resources/js/buddy.js): the button travels and ducks, the body plays one-off moves, the image leans. */
    .vsh-hero-mon { padding:0; border:0; background:none; cursor:pointer; bottom:-.35rem; z-index:1;
        transform: translate(var(--bx, 0px), 0); transition: transform .38s cubic-bezier(.3,1.3,.6,1); }
    .vsh-hero-mon.is-ducked { transform: translate(var(--bx, 0px), calc(100% + .5rem)); transition-timing-function: cubic-bezier(.5,0,.8,.4); }
    .vsh-hero-mon.is-ducked.is-peeking { transform: translate(var(--bx, 0px), 62%); transition-duration:.6s; }
    .vsh-hero-mon.is-moving { transition:none; }
    .vsh-mon-body { display:block; height:100%; transform-origin:50% 100%; }
    .vsh-hero-mon img { height:100%; width:auto; image-rendering:pixelated; transform-origin:50% 100%;
        transform: translateX(var(--look-x, 0px)) rotate(var(--look-r, 0deg)) scaleX(var(--face, 1)); transition: transform .3s ease-out; }
    .vsh-hero-mon.is-facing img { --face:-1; }
    .vsh-hero-mon.is-watching img { --look-r:-10deg; }
    .vsh-hero-mon:focus-visible { outline:2px solid #fff; outline-offset:3px; border-radius:.5rem; }
    .vsh-mon-body.is-perk { animation: vsh-perk .5s ease-out; }
    .vsh-mon-body.is-hop { animation: vsh-hop .6s cubic-bezier(.3,1.4,.6,1); }
    .vsh-mon-body.is-wiggle { animation: vsh-wiggle 1s ease-in-out; }
    .vsh-mon-body.is-stretch { animation: vsh-stretch .9s ease-in-out; }
    .vsh-mon-body.is-cheer { animation: vsh-cheer 1.5s ease-in-out; }
    @keyframes vsh-perk { 40% { transform: translateY(-5px) scale(1.06); } }
    @keyframes vsh-hop { 45% { transform: translateY(-9px); } 70% { transform: translateY(0) scale(1.06,.94); } }
    @keyframes vsh-wiggle { 20%,60% { transform: rotate(-7deg); } 40%,80% { transform: rotate(7deg); } }
    @keyframes vsh-stretch { 35% { transform: scale(.94,1.12); } 60% { transform: scale(1.05,.95); } }
    @keyframes vsh-cheer { 15%,45%,75% { transform: translateY(-8px) rotate(-4deg); } 30%,60%,90% { transform: translateY(0) rotate(4deg); } }
    /* Morning is sleepy, night is resting: slower and a little dimmer; a show 15 minutes out is a bright buddy. */
    .vsh-hero-mon[data-mood=sleepy] img, .vsh-hero-mon[data-mood=resting] img { filter: saturate(.85) brightness(.95); }
    .vsh-hero-mon[data-mood=resting]::after { content:'z'; position:absolute; top:-.35rem; right:-.1rem; font-weight:800; font-size:.8rem; color:#e9d5ff; animation: vsh-z 2.6s ease-in-out infinite; }
    .vsh-hero-mon.is-excited img { filter: drop-shadow(0 0 6px rgb(253 224 71 / .75)); }
    .vsh-hero-mon.is-excited::after { content:'!'; position:absolute; top:-.45rem; right:-.15rem; font-weight:900; font-size:.95rem; color:#fde047; animation: vsh-z 1.2s ease-in-out infinite; }
    .vsh-bubble { position:absolute; z-index:2; display:flex; align-items:center; gap:.6rem; max-width:min(24rem, calc(100% - 1rem)); white-space:nowrap; padding:.45rem .55rem .45rem .8rem; border-radius:.85rem; background:#fff; color:#3b0764; font-size:.82rem; font-weight:600; line-height:1.3;
        box-shadow: 0 8px 22px rgb(30 10 60 / .3); opacity:0; transform: translateY(6px) scale(.96); transform-origin:85% 100%; transition: opacity .18s, transform .22s cubic-bezier(.3,1.4,.6,1); }
    .vsh-bubble.is-open { opacity:1; transform:none; }
    .vsh-bubble.is-right { transform-origin:15% 100%; }
    .vsh-bubble-text { overflow:hidden; text-overflow:ellipsis; }
    .vsh-bubble-change { flex:none; padding:.2rem .5rem; border-radius:.5rem; font-size:.72rem; font-weight:700; color:#6d28d9; background:#f1ecff; }
    .vsh-bubble-change:hover { background:#e4d9ff; }
    .dark .vsh-bubble { background:#1f1638; color:#f3e8ff; } .dark .vsh-bubble-change { background: rgb(124 58 237 / .3); color:#ddd6fe; }
    @media (max-width: 760px) {
        /* On a phone it sits in the top corner, so it ducks up and out instead. */
        .vsh-hero-mon.is-ducked { transform: translate(var(--bx, 0px), calc(-100% - 1.2rem)); }
        .vsh-hero-mon.is-ducked.is-peeking { transform: translate(var(--bx, 0px), -62%); }
    }
    @media (prefers-reduced-motion: reduce) {
        .vsh-hero-mon, .vsh-hero-mon img, .vsh-bubble { transition:none; }
        .vsh-mon-body, .vsh-hero-mon::after { animation:none !important; }
    }
    .vsh-next { overflow:hidden; }
    .vsh-next::before { content:''; position:absolute; right:-1.6rem; top:50%; width:6.5rem; height:6.5rem; transform:translateY(-50%); border-radius:50%; opacity:.09; pointer-events:none;
        background: radial-gradient(circle, transparent 0 .75rem, #fff .75rem 1.05rem, transparent 1.05rem), linear-gradient(transparent 46%, #fff 46% 54%, transparent 54%); border:.32rem solid #fff; }
    .vsh-next > * { position:relative; }
    .vsh-loading { align-items:center; gap:.5rem; font-size:.85rem; font-weight:600; color: var(--vsh-muted); }
    .vsh-ball { width:1rem; height:1rem; background:url('/img/pokeball.svg') center/contain no-repeat; animation: vsh-spin .8s linear infinite; }
    @keyframes vsh-spin { to { transform: rotate(360deg); } }
    .vsh-empty { position:relative; }
    .vsh-empty.is-sleepy img { filter: saturate(.9); }
    .vsh-zzz { position:absolute; top:1.6rem; left:calc(50% + 1.6rem); font-weight:800; color:#8b5cf6; font-size:.8rem; }
    .vsh-zzz i, .vsh-zzz b { display:inline-block; font-style:normal; animation: vsh-z 2.4s ease-in-out infinite; }
    .vsh-zzz i { font-size:.95rem; animation-delay:.4s; } .vsh-zzz b { font-size:1.1rem; animation-delay:.8s; }
    @keyframes vsh-z { 0%,100% { opacity:.2; transform: translateY(0); } 50% { opacity:1; transform: translateY(-4px); } }
    .vsh-buddy-modal { width:min(40rem, calc(100vw - 2rem)); max-height:calc(100dvh - 2rem); overflow-y:auto; overscroll-behavior:contain; }
    .vsh-buddy-grid { display:grid; grid-template-columns: repeat(auto-fill, minmax(6.5rem, 1fr)); gap:.5rem; }
    .vsh-buddy-grid button { display:flex; flex-direction:column; align-items:center; gap:.25rem; padding:.6rem .4rem; border:1px solid var(--vsh-line); border-radius:.85rem; font-size:.8rem; font-weight:600; transition: border-color .15s, background-color .15s, transform .15s; }
    .vsh-buddy-grid button:hover { border-color:#8b5cf6; background: color-mix(in srgb, #7c3aed 6%, var(--vsh-card)); transform: translateY(-2px); }
    .vsh-buddy-grid button.is-current { border-color:#7c3aed; background:#f1ecff; color:#6d28d9; }
    .dark .vsh-buddy-grid button.is-current { background: rgb(124 58 237 / .2); color:#ddd6fe; }
    .vsh-buddy-grid img { height:3rem; image-rendering:pixelated; }
    @media (max-width: 640px) {
        .vsh-buddy-modal { padding:1rem; gap:.5rem; }
        .vsh-buddy-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); gap:.4rem; }
        .vsh-buddy-grid button { padding:.4rem .2rem; font-size:.7rem; }
        .vsh-buddy-grid img { height:2.4rem; }
    }
    /* One popup at a time: the buddy picker waits until Inventory Updates is acknowledged. */
    body:has([aria-labelledby="updates-title"]) .vsh-buddy-modal, body:has([aria-labelledby="updates-title"]) .vsh-buddy-modal ~ .vsh-modal-backdrop, body:has([aria-labelledby="updates-title"]) .vsh-modal-backdrop:has(+ .vsh-buddy-modal) { display:none; }
    .vsh-buddy-icon { display:grid; place-items:center; height:3rem; font-size:1.6rem; color: var(--vsh-muted); }
    @media (prefers-reduced-motion: reduce) { .vsh-ball, .vsh-zzz i, .vsh-zzz b { animation:none; } }
    .vsh-performance{display:grid;gap:12px;min-width:0}
    .vsh-performance-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
    .vsh-performance-head h2{font-size:18px;font-weight:750;margin:0;color:var(--vxw-text,#111827)}
    .vsh-performance-head p,.vsh-performance-note{font-size:12px;line-height:1.6;color:var(--vxw-muted,#64748b);margin:0}
    .vsh .vsh-performance-stats{grid-template-columns:repeat(4,minmax(0,1fr))}
    .vsh-performance-summary{display:grid;grid-template-columns:1fr 1fr 2fr;border:1px solid var(--vxw-border,#e5e7eb);border-radius:12px;background:var(--vxw-surface,#fff);overflow:hidden}
    .vsh-performance-summary>span{padding:12px 16px;min-width:0;display:grid;align-content:start;gap:4px}
    .vsh-performance-summary>span+span{border-left:1px solid var(--vxw-border,#e5e7eb)}
    .vsh-performance-summary small{font-size:11px;color:var(--vxw-muted,#64748b)}
    .vsh-performance-summary b{font-size:14px;color:var(--vxw-text,#111827);overflow-wrap:anywhere}
    .vsh .vsh-performance-stats .vsh-stat-value{white-space:normal;overflow-wrap:anywhere}
    @media(max-width:900px){.vsh .vsh-performance-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:540px){.vsh-performance-summary{grid-template-columns:1fr 1fr}.vsh-performance-summary .vsh-performance-best{grid-column:1/-1;border-left:0;border-top:1px solid var(--vxw-border,#e5e7eb)}.vsh-performance-head .vsh-period{min-height:44px}}
</style>
</div>
