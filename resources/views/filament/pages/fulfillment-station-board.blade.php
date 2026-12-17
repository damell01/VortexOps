<x-filament-panels::page>
<style>
.vxf-compact-packing{padding:8px;border-radius:12px}.vxf-compact-packing .vxf-sbar{padding:8px;gap:8px;margin-bottom:8px}.vxf-compact-packing .vxf-sbar h1{font-size:16px}.vxf-compact-packing .vxf-sbar p{font-size:12px}.vxf-pack-clock{display:flex;flex-direction:column;white-space:nowrap;padding:5px 10px;border:1px solid var(--vxf-line);border-radius:10px;background:var(--vxf-card)}.vxf-pack-clock strong{font-size:23px;font-variant-numeric:tabular-nums;color:var(--vxf-ink);line-height:1.2}.vxf-compact-packing .vxf-current{padding:10px;gap:12px;border-radius:12px}.vxf-compact-packing .vxf-bigletter{min-width:52px;height:52px;padding:0 8px;font-size:32px;border-radius:12px;box-shadow:none}.vxf-compact-packing .vxf-current h2{font-size:19px;overflow-wrap:anywhere;word-break:normal;margin:2px 0}.vxf-compact-packing .vxf-current .vxf-chips{margin-top:4px;gap:4px}.vxf-compact-packing .vxf-card__head{padding:8px 10px}.vxf-compact-packing .vxf-buyer{min-height:40px;padding:4px 6px;gap:6px}.vxf-compact-packing .vxf-letter{width:30px;height:30px;font-size:15px}.vxf-compact-packing .vxf-big{min-height:38px;font-size:14px}.vxf-compact-packing .vxf-acttile{min-height:44px;padding:8px;font-size:13px}.vxf-compact-packing .vxf-acttile svg{width:18px;height:18px}.vxf-compact-packing .vxf-finish-primary{grid-column:1/-1;background:#15803d;color:white;border-color:#15803d;min-height:48px}.vxf-optional-scan summary{cursor:pointer;font-weight:600;font-size:13px}.vxf-optional-scan[open] summary{margin-bottom:8px}@media(min-width:1024px){.vxf-compact-packing .vxf-sb{grid-template-columns:minmax(210px,1fr) minmax(0,2fr) minmax(180px,.8fr);gap:8px;align-items:start}.vxf-compact-packing .vxf-buyers{max-height:clamp(160px,calc(100dvh - 390px),540px);overflow:auto}.vxf-compact-packing .vxf-sb>section:nth-child(2){max-height:clamp(220px,calc(100dvh - 300px),800px);overflow:auto;gap:6px!important}.vxf-compact-packing .vxf-big-actions{position:sticky;top:12px}.fi-page:has(.vxf-compact-packing) .fi-page-content{gap:8px}.fi-page:has(.vxf-compact-packing) .fi-header{margin-bottom:0}}@media(max-width:700px){.vxf-pack-clock{white-space:normal}.vxf-compact-packing .vxf-sbar{flex-wrap:wrap}}
</style>
@php
    $run = $this->run;
    $tz = \App\Support\BusinessTime::zone();
    $show = $run?->show;
    $current = $this->current;
    $buyers = $this->buyers;
    $packedBuyers = $buyers->where('status', 'packed')->count();
    $search = mb_strtolower(trim($buyerSearch));
    $visibleBuyers = $search === '' ? $buyers : $buyers->filter(fn ($b) => str_contains(mb_strtolower($b->buyer_username), $search) || mb_strtolower($b->letter) === $search);
    // A page of buyers at a time; by default the page holding the current buyer.
    $perPage = \App\Filament\Pages\FulfillmentStationBoard::BUYERS_PER_PAGE;
    $buyerPages = $search === '' ? max(1, (int) ceil($buyers->count() / $perPage)) : 1;
    $currentIndex = $current ? $buyers->values()->search(fn ($b) => $b->id === $current->id) : false;
    $page = $search !== '' ? 1 : max(1, min($buyerPages, $buyerPage ?? ($currentIndex === false ? 1 : intdiv($currentIndex, $perPage) + 1)));
    $pageBuyers = $search === '' ? $buyers->values()->forPage($page, $perPage) : $visibleBuyers;
    $expected = $run?->expected_packages;
    $done = (int) ($run?->completed_packages ?? 0);
    $pct = $expected ? min(100, round($done / max(1, $expected) * 100)) : ($buyers->count() ? round($packedBuyers / $buyers->count() * 100) : 0);
@endphp
@unless ($run?->isOnStation()) @include('fulfillment.dev-banner') @endunless
@if ($show && $this->isManager())<x-fulfillment-show-tabs :show="$show" :run="$run" active="packing" style="margin-bottom:10px" />@endif
<div class="vxf" data-vxf-pulse x-on:vxf-pulse.window="vxfPulseRefresh($el, $wire)" x-data="{
        theme: (() => { try { return localStorage.getItem('vxf-board-theme') || 'auto' } catch (e) { return 'auto' } })(),
        effective() { return this.theme === 'auto' ? (document.documentElement.classList.contains('dark') ? 'dark' : 'light') : this.theme },
        set(t) { this.theme = t; try { localStorage.setItem('vxf-board-theme', t) } catch (e) {} this.apply() },
        apply() { const r = document.documentElement; if (this.theme === 'auto') delete r.dataset.vxfBoard; else r.dataset.vxfBoard = this.theme },
        help: false,
        firstHelp() { try { if (! localStorage.getItem('vxf-help-board')) { this.help = true; localStorage.setItem('vxf-help-board', '1') } } catch (e) {} },
    }" x-init="apply(); @if ($run && $run->isOnStation()) firstHelp() @endif">
@if (! $run)
    {{-- Choose a station or a show --}}
    <div class="vxf-head">
        <div><h1>Station Board</h1><p>Open the show you're packing and press Start Packing.</p></div>
        <a class="vxf-btn" href="{{ \App\Filament\Pages\FulfillmentHome::getUrl() }}"><x-heroicon-o-arrow-left /> Fulfillment Home</a>
    </div>
    @if ($this->isManager())
    <section aria-labelledby="vxf-pick-station">
        <h2 id="vxf-pick-station" class="vxf-step"><b>1</b> Your station</h2>
        <div class="vxf-tiles">
            @foreach ($this->stations as $station)
                @php $active = $station->activeRun; @endphp
                <button type="button" wire:click="chooseStation({{ $station->id }})" @class(['vxf-tile', 'vxf-tile--busy' => $active, 'is-selected' => $stationId === $station->id]) aria-pressed="{{ $stationId === $station->id ? 'true' : 'false' }}">
                    <span class="vxf-tile__top"><strong>{{ $station->name }}</strong>
                        <span class="vxf-pill vxf-pill--{{ $active ? 'packing' : 'ready' }}">{{ $active ? 'Packing' : 'Free' }}</span></span>
                    <span class="vxf-tile__sub">{{ $active?->show?->title ?? 'Ready for a show' }}</span>
                    @if ($stationId === $station->id)<span class="vxf-tile__check" aria-hidden="true"><x-heroicon-s-check-circle /></span>@endif
                </button>
            @endforeach
        </div>
    </section>
    @endif
    <section aria-labelledby="vxf-pick-show">
        <h2 id="vxf-pick-show" class="vxf-step">@if ($this->isManager())<b>2</b> @endif Open a show</h2>
        @forelse ($this->startable as $ready)
            @if ($loop->first)<div class="vxf-showcards">@endif
            <article class="vxf-showcard">
                <span class="vxf-showcard__icon" aria-hidden="true"><x-heroicon-o-inbox-stack /></span>
                <div style="flex:1;min-width:0">
                    <strong>{{ $ready->show->title }}</strong>
                    <span class="vxf-sub">{{ $ready->show->channel?->name ?? 'No channel' }} · {{ $ready->show->show_date?->format('M j') }}</span>
                    <span class="vxf-chips" style="margin-top:6px"><span class="vxf-chip">{{ $ready->expected_packages !== null ? $ready->expected_packages . ' packages' : 'count pending' }}</span>@if ($ready->show->is_slow_pack)<span class="vxf-chip">Long job</span>@endif</span>
                </div>
                <button type="button" class="vxf-btn vxf-btn--primary" wire:click="openRun({{ $ready->id }})">Open <x-heroicon-o-arrow-right /></button>
            </article>
            @if ($loop->last)</div>@endif
        @empty
            <p class="vxf-empty vxf-card">No shows are waiting for you. Assigned shows appear here when they're ready.</p>
        @endforelse
    </section>

@elseif ($run->status === 'ready')
    {{-- Before packing: confirm the station and start --}}
    @php $needsReport = \App\Services\FulfillmentQueue::requiresApprovedReport() && ! \App\Services\FulfillmentQueue::reportApproved($show); @endphp
    <div class="vxf-board vxf-ready" wire:key="board-ready-{{ $run->id }}">
        <section class="vxf-ready__show">
            <a class="vxf-backlink" href="{{ \App\Filament\Pages\FulfillmentHome::getUrl() }}"><x-heroicon-o-arrow-left /> Fulfillment Home</a>
            <p class="vxf-eyebrow">Ready to pack</p>
            <h1 style="display:flex;align-items:center;gap:12px"><x-show-cover :show="$show" :size="48" /><span>{{ $show->title }}</span></h1>
            <div class="vxf-chips">
                <span class="vxf-chip"><x-heroicon-o-video-camera /> {{ $show->show_date?->format('M j') }}{{ $show->start_time ? ' · ' . $show->start_time->timezone($tz)->format('g:i A') : '' }}</span>
                <span class="vxf-chip"><x-heroicon-o-signal /> {{ $show->channel?->name ?? 'No channel' }}</span>
                <span class="vxf-chip"><x-heroicon-o-user /> {{ $show->streamers->pluck('name')->join(', ') ?: 'No streamer' }}</span>
            </div>
            <div class="vxf-bignums">
                <div><x-heroicon-o-users /><b>{!! $run->buyer_count ?? '<span class="vxf-unknown">—</span>' !!}</b><span>buyers</span></div>
                <div><x-heroicon-o-receipt-percent /><b>{!! $run->order_count ?? '<span class="vxf-unknown">—</span>' !!}</b><span>orders</span></div>
                <div><x-heroicon-o-cube /><b>{!! $run->expected_packages ?? '<span class="vxf-unknown">—</span>' !!}</b><span>packages</span></div>
            </div>
            <div class="vxf-packers">
                <span class="vxf-sub">Packing this show</span>
                @forelse ($show->fulfillmentUsers as $u)
                    <span class="vxf-person"><i>{{ mb_strtoupper(mb_substr($u->name, 0, 1)) }}</i>{{ $u->name }}</span>
                @empty
                    <span class="vxf-person vxf-person--none">Not assigned yet</span>
                @endforelse
            </div>
            <ul class="vxf-whatnext">
                <li><x-heroicon-o-language /> Buyers load A–Z, each with a letter.</li>
                <li><x-heroicon-o-tv /> The TV whiteboard shows your progress live.</li>
            </ul>
        </section>
        <section class="vxf-ready__go">
            @if ($needsReport)
                <p class="vxf-alert" role="alert"><x-heroicon-o-lock-closed style="width:18px;height:18px;flex-shrink:0" /> The streamer report has to be approved before packing can start.</p>
            @endif
            @if ($this->isManager() && ! $run->started_at && $this->stations->isNotEmpty())
                {{-- Managers may put the show on a station; packers just start. --}}
                <details class="vxf-stationpick" @if ($stationId) open @endif>
                    <summary class="vxf-step">Station <span class="vxf-sub">(optional)</span></summary>
                    <div class="vxf-tiles vxf-tiles--pick" role="radiogroup" aria-label="Station (optional)">
                        @foreach ($this->stations as $station)
                            @php $busy = $station->activeRun; @endphp
                            <button type="button" role="radio" aria-checked="{{ (int) $stationId === $station->id ? 'true' : 'false' }}" wire:click="$set('stationId', {{ (int) $stationId === $station->id ? 'null' : $station->id }})" @disabled($busy)
                                @class(['vxf-tile', 'vxf-tile--busy' => $busy, 'is-selected' => (int) $stationId === $station->id])>
                                <span class="vxf-tile__top"><strong>{{ $station->name }}</strong>@if ((int) $stationId === $station->id)<span class="vxf-tile__check" aria-hidden="true"><x-heroicon-s-check-circle /></span>@endif</span>
                                <span class="vxf-tile__sub">{{ $busy ? 'Busy · ' . $busy->show?->title : 'Free' }}</span>
                            </button>
                        @endforeach
                    </div>
                </details>
            @endif
            @error('stationId')<p class="vxf-flash vxf-flash--bad" role="alert">{{ $message }}</p>@enderror
            <button type="button" class="vxf-big vxf-big--go vxf-big--hero" wire:click="startPacking" wire:loading.attr="disabled" @disabled($needsReport)>
                <x-heroicon-o-play /> Start Packing
            </button>
            <p class="vxf-sub">Your packing time starts when you press Start Packing.</p>
            @if ($flash)<p class="vxf-flash vxf-flash--{{ $flash['ok'] ? 'ok' : 'bad' }}" role="status">{{ $flash['text'] }}</p>@endif
        </section>
    </div>

@elseif ($run->isOnStation())
    {{-- Packing --}}
    @php $canWork = $this->canWork(); $paused = $run->status === 'paused'; @endphp
    <div class="vxf-board vxf-compact-packing" wire:key="board-packing-{{ $run->id }}" x-data="{ focusScan() { if (this.$refs.scan) { const panel = this.$refs.scan.closest('details'); if (panel) panel.open = true; this.$refs.scan.focus() } },
            beep(ok) { try { const C = window.AudioContext || window.webkitAudioContext; if (!C) return; this.ac ??= new C(); const t = this.ac.currentTime; (ok ? [[880, 0]] : [[220, 0], [180, 0.18]]).forEach(([f, d]) => { const o = this.ac.createOscillator(), g = this.ac.createGain(); o.frequency.value = f; o.type = ok ? 'sine' : 'square'; g.gain.setValueAtTime(0.12, t + d); g.gain.exponentialRampToValueAtTime(0.001, t + d + 0.16); o.connect(g).connect(this.ac.destination); o.start(t + d); o.stop(t + d + 0.17); }); } catch (e) {} try { navigator.vibrate?.(ok ? 40 : [90, 60, 90]); } catch (e) {} } }"
         @vxf-scan-done.window="$nextTick(() => focusScan())" @vxf-scan-result.window="beep($event.detail.ok ?? $event.detail[0]?.ok)">
        <header class="vxf-sbar">
            <span class="vxf-sbar__station {{ $paused ? 'is-paused' : '' }}"><i aria-hidden="true"></i>{{ $run->station?->name ? $run->station->name . ' · ' : '' }}{{ $paused ? 'Paused · ' . \App\Models\FulfillmentRun::pauseReasonLabel($run->pause_reason) : 'Packing' }}</span>
            <x-show-cover :show="$show" :size="40" class="vxf-sbar__cover" />
            <div class="vxf-sbar__show">
                <h1 title="{{ $show->title }}">{{ $show->title }}</h1>
                <p>{{ $show->show_date?->format('M j') }}{{ $show->start_time ? ' · ' . $show->start_time->timezone($tz)->format('g:i A') : '' }}
                    · {{ $show->channel?->name ?? 'No channel' }} · {{ $show->streamers->pluck('name')->join(', ') ?: 'No streamer' }}
                    · <strong>{{ $run->packers->pluck('name')->join(', ') }}</strong> since {{ $run->started_at?->timezone($tz)->format('g:i A') }}</p>
            </div>
            <div class="vxf-pack-clock" wire:key="packing-clock-{{ $run->id }}-{{ $run->status }}-{{ $run->paused_seconds }}" x-data="{ base: {{ $run->activeSeconds() }}, anchor: Date.now(), seconds: {{ $run->activeSeconds() }}, running: @js(! $paused), tick: null, init() { this.tick = setInterval(() => { this.seconds = this.base + (this.running ? Math.max(0, Math.floor((Date.now() - this.anchor) / 1000)) : 0) }, 1000) }, destroy() { clearInterval(this.tick) }, format() { return [Math.floor(this.seconds / 3600), Math.floor(this.seconds / 60) % 60, this.seconds % 60].map(n => String(n).padStart(2, '0')).join(':') } }">
                <span class="vxf-sub">{{ $paused ? 'Paused · active time' : 'Active packing time' }}</span>
                <strong x-text="format()">{{ sprintf('%02d:%02d:%02d', intdiv($run->activeSeconds(), 3600), intdiv($run->activeSeconds(), 60) % 60, $run->activeSeconds() % 60) }}</strong>
            </div>
            <div class="vxf-sbar__tools">
                <button type="button" class="vxf-iconbtn" @click="help = true" aria-label="How to pack" title="How to pack"><x-heroicon-o-question-mark-circle /></button>
                <button type="button" class="vxf-iconbtn" @click="set(effective() === 'dark' ? 'light' : 'dark')" :aria-label="effective() === 'dark' ? 'Switch to light' : 'Switch to dark'" :title="effective() === 'dark' ? 'Light board' : 'Dark board'">
                    <span x-show="effective() !== 'dark'"><x-heroicon-o-moon /></span><span x-show="effective() === 'dark'" x-cloak><x-heroicon-o-sun /></span>
                </button>
                <a class="vxf-iconbtn" href="{{ route('fulfillment.whiteboard', ['station' => $run->station_occupied_id]) }}" target="_blank" rel="noopener" aria-label="Open this station on the TV" title="TV view"><x-heroicon-o-tv /></a>
            </div>
        </header>

        @if ($flash)
            <p class="vxf-toast vxf-flash vxf-flash--{{ $flash['ok'] ? 'ok' : 'bad' }}" role="status" aria-live="polite" wire:key="flash-{{ $flash['at'] }}"
               x-data="{ on: true }" x-init="setTimeout(() => on = false, {{ $flash['ok'] ? 2600 : 6000 }})" x-show="on" x-transition.opacity.duration.300ms>
                @if ($flash['ok'])<x-heroicon-o-check-circle />@else<x-heroicon-o-exclamation-triangle />@endif {{ $flash['text'] }}</p>
        @endif

        <div class="vxf-sb">
            {{-- Buyers A–Z --}}
            <section class="vxf-card" aria-labelledby="vxf-buyers" style="min-width:0">
                <div class="vxf-card__head"><h2 id="vxf-buyers" style="color:var(--vxf-ink)">Buyers A–Z</h2><span class="vxf-sub vxf-num">{{ $buyers->count() }} buyers</span></div>
                <div style="padding:8px 8px 0"><label class="sr-only" for="vxf-buyer-search">Search buyer</label>
                    <input id="vxf-buyer-search" class="vxf-input" type="search" placeholder="Search buyer or letter…" wire:model.live.debounce.250ms="buyerSearch"></div>
                <div class="vxf-buyers" role="list">
                    @forelse ($pageBuyers as $b)
                        <div role="listitem">
                            <button type="button" wire:key="b-{{ $b->id }}" wire:click="selectBuyer({{ $b->id }})"
                                class="vxf-buyer {{ $b->status === 'packed' ? 'vxf-buyer--packed' : '' }} {{ $b->status === 'held' ? 'vxf-buyer--held' : '' }}"
                                aria-current="{{ $current?->id === $b->id ? 'true' : 'false' }}" @disabled($paused)>
                                <span class="vxf-letter">{{ $b->letter }}</span>
                                <span style="flex:1;min-width:0">
                                    <span class="vxf-buyer__name">{{ $b->buyer_username }}</span>
                                    <span class="vxf-sub">{{ $b->packages_count }} pkg · {{ $b->item_count }} {{ \Illuminate\Support\Str::plural('item', (int) $b->item_count) }}{{ $b->status === 'held' ? ' · On hold' : '' }}</span>
                                </span>
                                @if ($b->status === 'packed')<x-heroicon-o-check-circle style="width:20px;height:20px;color:#16a34a" aria-label="Packed" />@endif
                                @if ($b->status === 'held')<x-heroicon-o-exclamation-triangle style="width:20px;height:20px;color:#d97706" aria-label="On hold" />@endif
                            </button>
                        </div>
                    @empty
                        <p class="vxf-empty">No buyer matches.</p>
                    @endforelse
                </div>
                @if ($buyerPages > 1)
                    @php $first = $buyers->values()->forPage($page, $perPage)->first(); $last = $buyers->values()->forPage($page, $perPage)->last(); @endphp
                    <nav class="vxf-pager" aria-label="Buyer pages">
                        <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--icon" wire:click="setBuyerPage({{ $page - 1 }})" @disabled($page <= 1) aria-label="Previous buyers"><x-heroicon-o-chevron-left /></button>
                        <span class="vxf-num" style="font-weight:700;font-size:13px">{{ $first?->letter }}–{{ $last?->letter }}</span>
                        <button type="button" class="vxf-btn vxf-btn--sm vxf-btn--icon" wire:click="setBuyerPage({{ $page + 1 }})" @disabled($page >= $buyerPages) aria-label="Next buyers"><x-heroicon-o-chevron-right /></button>
                        <span class="vxf-sub vxf-num">Page {{ $page }} of {{ $buyerPages }}</span>
                    </nav>
                @endif
            </section>

            {{-- Current buyer --}}
            <section aria-labelledby="vxf-current" style="display:flex;flex-direction:column;gap:12px;min-width:0">
                @if ($current)
                    <div class="vxf-current">
                        <div class="vxf-bigletter {{ strlen($current->letter) > 1 ? 'vxf-bigletter--sm' : '' }}" aria-label="Buyer letter {{ $current->letter }}">{{ $current->letter }}</div>
                        <div style="flex:1;min-width:200px">
                            <p class="vxf-eyebrow">Current buyer{{ $current->status === 'held' ? ' · on hold' : '' }}</p>
                            <h2 id="vxf-current">{{ $current->buyer_username }}</h2>
                            <div class="vxf-chips">
                                <span class="vxf-chip">{{ $current->order_count }} {{ \Illuminate\Support\Str::plural('order', $current->order_count) }}</span>
                                <span class="vxf-chip">{{ $current->packages_count ?: '—' }} {{ \Illuminate\Support\Str::plural('package', $current->packages_count ?: 2) }}</span>
                                <span class="vxf-chip">{{ $current->item_count }} {{ \Illuminate\Support\Str::plural('item', (int) $current->item_count) }}</span>
                                @if ($current->packing_started_at)<span class="vxf-chip">Started {{ $current->packing_started_at->timezone($tz)->format('g:i:s A') }}</span>@endif
                            </div>
                        </div>
                    </div>

                    <details class="vxf-card vxf-optional-scan" style="padding:8px 10px"><summary>Optional item verification</summary>
                        <form wire:submit="scan" class="vxf-scan" aria-label="Scan an item to verify">
                            <x-heroicon-o-qr-code aria-hidden="true" />
                            <label for="vxf-scan-input" class="sr-only">Scan item barcode</label>
                            <input id="vxf-scan-input" x-ref="scan" type="text" inputmode="text" enterkeyhint="done" autocapitalize="off" spellcheck="false" autocomplete="off" placeholder="Scan an item to verify…" wire:model="scanCode" aria-describedby="vxf-scan-help vxf-scan-feedback" @disabled($paused || ! $canWork || $current->status === 'packed')>
                            <button type="submit" class="vxf-btn vxf-btn--sm vxf-btn--primary" @disabled($paused || ! $canWork)>Verify</button>
                        </form>
                        <p id="vxf-scan-help" class="vxf-sub" style="margin:6px 0 0">Scan the item barcode and press Enter. A verified item updates the checklist; a mismatch is rejected.</p>
                        <div id="vxf-scan-feedback" aria-live="polite" aria-atomic="true">
                            @error('barcode') <p role="alert" class="vxf-alert" style="margin-top:8px">{{ $message }}</p> @enderror
                            <p wire:loading wire:target="scan" class="vxf-sub" style="margin-top:6px">Checking barcode…</p>
                        </div>
                        @php $cov = $this->coverage; @endphp
                        @if ($cov && $cov['supported'])
                            <ul class="vxf-items" style="margin-top:8px">
                                @foreach ($cov['lines'] as $line)
                                    <li>
                                        <span class="vxf-check {{ $line['verified'] >= $line['expected'] ? 'vxf-check--ok' : '' }}" aria-hidden="true">@if ($line['verified'] >= $line['expected'])<x-heroicon-o-check />@endif</span>
                                        @if (! empty($line['image']))<img src="{{ $line['image'] }}" alt="" loading="lazy" width="44" height="44" class="vxf-item-photo">@endif
                                        <span style="flex:1;min-width:0;font-weight:600">{{ $line['name'] }}</span>
                                        <span class="vxf-num" style="font-weight:800">{{ $line['verified'] }}/{{ $line['expected'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                            @if (! $cov['complete'] && $this->isManager())
                                <div style="display:flex;gap:8px;margin-top:8px">
                                    <label class="sr-only" for="vxf-exception">Exception note</label>
                                    <input id="vxf-exception" class="vxf-input" placeholder="Manager exception note (missing barcode…)" wire:model="exceptionNote">
                                    <button type="button" class="vxf-btn vxf-btn--sm" wire:click="approveException">Approve exception</button>
                                </div>
                            @endif
                        @else
                            <p class="vxf-sub" style="margin:8px 0 0">Item verification is not available for this buyer: their orders are not mapped to inventory items. Check the items against the packing slip.</p>
                        @endif
                    </details>

                    @if ($this->currentPackages->isNotEmpty())
                        <div class="vxf-card" style="padding:4px 14px">
                            <ul class="vxf-items">
                                @foreach ($this->currentPackages as $package)
                                    <li wire:key="p-{{ $package->id }}">
                                        <span class="vxf-check {{ $package->status === 'packed' ? 'vxf-check--ok' : '' }}" aria-hidden="true">@if ($package->status === 'packed')<x-heroicon-o-check />@endif</span>
                                        <span style="flex:1;min-width:0"><strong>Package {{ $loop->iteration }}</strong>
                                            <span class="vxf-sub">{{ $package->order_ids ? 'Order ' . implode(', ', (array) $package->order_ids) : '' }}{{ $package->shipment?->item_count ? ($package->order_ids ? ' · ' : '') . $package->shipment->item_count . ' ' . \Illuminate\Support\Str::plural('item', (int) $package->shipment->item_count) : '' }}</span>
                                            @if($package->shipment?->tracking_number)<span class="vxf-sub" style="display:block;overflow-wrap:anywhere">{{ $package->shipment->carrier ?: 'Carrier pending' }} · Tracking {{ $package->shipment->tracking_number }}</span>@endif</span>
                                        @php $label = $this->labels[$package->id] ?? null; @endphp
                                        @if ($label && $label['url'])
                                            <button type="button" class="vxf-btn vxf-btn--sm" x-on:click="$dispatch('vxf-label', {{ \Illuminate\Support\Js::from(['id' => $package->id, 'src' => route('fulfillment.label', $package->id), 'url' => $label['url'], 'title' => $current->letter . ' · ' . $current->buyer_username . ' · package ' . $loop->iteration]) }})" title="Show the label here and print it{{ $label['printed'] ? ' · printed ' . $label['printed'] . '× already' : '' }}"><x-heroicon-o-printer /> {{ $label['printed'] ? 'Preview / reprint' : 'Preview label' }}@if ($label['printed'])<span class="vxf-pill" style="margin-left:4px">{{ $label['printed'] }}×</span>@endif</button>
                                        @elseif ($package->shipment_id)
                                            <span class="vxf-btn vxf-btn--sm" aria-disabled="true" style="opacity:.55;cursor:not-allowed" title="This shipment's label has not synced from Whatnot yet. Refresh it on Shipping & Labels.">
                                                <x-heroicon-o-printer /> No label yet</span>
                                        @endif
                                        @if ($package->status === 'packed')
                                            <span class="vxf-pill vxf-pill--packing">Packed{{ $package->packed_at ? ' ' . $package->packed_at->timezone($tz)->format('g:i A') : '' }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @else
                    <p class="vxf-empty">No imported buyers. Use the physical packing worksheet, flag any issues, then finish the show.</p>
                @endif
            </section>

            {{-- Actions --}}
            <section class="vxf-big-actions" aria-label="Packing actions">
                @if ($canWork)
                    @if ($paused)
                        <button type="button" class="vxf-big vxf-big--go" wire:click="resume"><x-heroicon-o-play /> Resume Packing</button>
                    @else
                        <div class="vxf-pair">
                            <button type="button" class="vxf-big" wire:click="step(-1)" aria-label="Previous buyer"><x-heroicon-o-arrow-left /> Prev</button>
                            <button type="button" class="vxf-big" wire:click="step(1)" aria-label="Next buyer" title="View next buyer">Next <x-heroicon-o-arrow-right /></button>
                        </div>
                        <button type="button" class="vxf-big" x-on:click="focusScan()"><x-heroicon-o-qr-code /> Scan Item</button>
                    @endif
                    <div class="vxf-acttiles">
                        @unless ($paused)
                            <button type="button" class="vxf-acttile vxf-acttile--bad" wire:click="openFlag"><x-heroicon-o-flag /><span>Flag Issue</span></button>
                            <div x-data="{ open: false }" class="vxf-pausepick" @keydown.escape.window="open = false" style="position:relative;display:contents">
                                <button type="button" class="vxf-acttile vxf-acttile--warn" @click="open = true" :aria-expanded="open"><x-heroicon-o-pause /><span>Pause</span></button>
                                <div x-show="open" x-cloak x-transition.opacity class="vxf-pausepick__backdrop" @click.self="open = false" role="dialog" aria-modal="true" aria-labelledby="vxf-pause-title">
                                    <div class="vxf-pausepick__card">
                                        <h2 id="vxf-pause-title">Why are you pausing?</h2>
                                        <div class="vxf-pausepick__grid">
                                            @foreach (\App\Models\FulfillmentRun::PAUSE_REASONS as $key => $label)
                                                <button type="button" class="vxf-big" wire:click="pause('{{ $key }}')" @click="open = false">{{ $label }}</button>
                                            @endforeach
                                        </div>
                                        <label class="vxf-sub" for="vxf-pause-note" style="display:block;margin-top:10px">Note (optional)</label>
                                        <input id="vxf-pause-note" type="text" class="vxf-input" wire:model="pauseReason" maxlength="200" placeholder="e.g. waiting on 2 more boxes" style="width:100%">
                                        <button type="button" class="vxf-btn vxf-btn--sm" style="margin-top:10px" @click="open = false">Cancel</button>
                                    </div>
                                </div>
                            </div>
                            @if ($run->station_occupied_id)
                                <button type="button" class="vxf-acttile vxf-acttile--bad" wire:click="blockStation" wire:confirm="Mark this station blocked, pause packing, and alert the fulfillment managers?"><x-heroicon-o-no-symbol /><span>Station Blocked</span></button>
                            @endif
                        @endunless
                        <button type="button" class="vxf-acttile vxf-acttile--brand vxf-finish-primary" wire:click="confirmDone" wire:confirm="Finish packing this show and record the completion time?" wire:loading.attr="disabled"><x-heroicon-o-check-badge /><span>Finish Packing</span></button>
                    </div>
                    @if ($this->isManager() && $current && $current->status === 'packed')
                        <button type="button" class="vxf-btn vxf-btn--sm" wire:click="reopenBuyer({{ $current->id }})" wire:confirm="Reopen {{ $current->letter }} so it can be packed again?">Reopen buyer</button>
                    @endif
                @else
                    <p class="vxf-sub">You are viewing this station. Only the assigned packers can pack.</p>
                @endif
            </section>
        </div>

        <div class="vxf-help" x-show="help" x-cloak x-transition.opacity @keydown.escape.window="help = false" role="dialog" aria-modal="true" aria-labelledby="vxf-help-title">
            <div class="vxf-help__card" @click.outside="help = false">
                <h2 id="vxf-help-title">How to pack a show</h2>
                <ol>
                    <li><b>A</b><span><strong>Pack buyers in letter order.</strong> The big letter is the buyer you're on. It starts at A.</span></li>
                    <li><b><x-heroicon-o-qr-code /></b><span><strong>Optional item scanning.</strong> The scan box is always ready. If scanning isn't set up for a buyer, check against the packing slip.</span></li>
                    <li><b><x-heroicon-o-check /></b><span><strong>Browse buyers.</strong> Browse buyers and their orders as needed. Individual packing confirmations are not required.</span></li>
                    <li><b><x-heroicon-o-flag /></b><span><strong>Something wrong? Flag Issue.</strong> That buyer is put on hold and a manager is told. Keep packing the rest.</span></li>
                    <li><b><x-heroicon-o-pause /></b><span><strong>Taking a break? Pause.</strong> The timer stops until you resume.</span></li>
                    <li><b><x-heroicon-o-check-badge /></b><span><strong>All done? Finish Show.</strong> Confirm once to record the completion time. The fulfillment admin then signs it off.</span></li>
                </ol>
                <button type="button" class="vxf-btn vxf-btn--primary" @click="help = false">Got it</button>
            </div>
        </div>

        {{-- In-app label print: the label loads from this site into the window; Print prints just the label. --}}
        <div x-data="{ open: false, l: null, loading: true, failed: false,
                verified: false, labelSize: localStorage.getItem('vxf-label-size') || '4x6', show(d) { this.l = d; this.loading = true; this.failed = false; this.verified = false; this.open = true; $wire.labelPreviewed(d.id) },
                print() { if (!this.verified || this.loading || this.failed) return; const f = this.$refs.frame; try { f.contentWindow.focus(); f.contentWindow.print(); $wire.labelOpened(this.l.id) } catch (e) { window.open(this.l.url, '_blank', 'noopener'); $wire.labelOpened(this.l.id) } } }"
             x-on:vxf-label.window="show($event.detail)" x-on:keydown.escape.window="open = false">
            <div x-show="open" x-cloak class="vxf-label-backdrop" x-on:click.self="open = false" role="dialog" aria-modal="true" aria-labelledby="vxf-label-title">
                <div class="vxf-label-card">
                    <div class="vxf-label-head">
                        <h2 id="vxf-label-title"><x-heroicon-o-printer /> <span x-text="l?.title"></span></h2>
                        <button type="button" class="vxf-iconbtn" x-on:click="open = false" aria-label="Close"><x-heroicon-o-x-mark /></button>
                    </div>
                    <div class="vxf-label-frame">
                        <p x-show="loading && !failed" class="vxf-sub">Loading the Whatnot label preview…</p>
                        <p x-show="failed" class="vxf-sub" role="alert">This label could not be previewed. Open it in a new tab or refresh the shipment in Shipping &amp; Labels.</p>
                        <template x-if="open && l"><iframe x-ref="frame" :src="l.src" title="Shipping label" x-on:load="loading = false"></iframe></template>
                    </div>
                    <div style="padding:10px 18px;background:#faf5ff;border-top:1px solid #ede9fe">
                        <label style="display:flex;gap:9px;align-items:center;font-size:13px;font-weight:700;color:#3b215b"><input type="checkbox" x-model="verified" style="width:18px;height:18px"> I verified the buyer, package, and tracking details before printing.</label>
                    </div>
                    <div style="padding:9px 18px;border-top:1px solid #ede9fe;display:flex;align-items:center;gap:12px;flex-wrap:wrap">
                        <label style="font-size:12px;font-weight:700">Label paper
                            <select x-model="labelSize" @change="localStorage.setItem('vxf-label-size', labelSize)" style="border-radius:7px;font-size:12px;margin-left:6px">
                                <option value="4x6">4 × 6 thermal</option>
                                <option value="letter">Letter paper</option>
                            </select>
                        </label>
                        <span class="vxf-sub">Choose your printer and matching paper size in the browser print dialog. This preference is saved on this device.</span>
                    </div>
                    <div class="vxf-label-foot">
                        <a class="vxf-btn" :href="l?.src" target="_blank" rel="noopener noreferrer">Open label in browser</a>
                        <button type="button" class="vxf-btn vxf-btn--primary vxf-btn--lg" x-on:click="print()" :disabled="loading || failed || !verified"><x-heroicon-o-printer /> Print</button>
                    </div>
                </div>
            </div>
        </div>

        @if ($reviewing && ($r = $this->review))
            @php $ready = $r['buyers'] > 0 && ! $r['blockingIssues']; @endphp
            <div class="vxf-drawer-backdrop" wire:click="$set('reviewing', false)"></div>
            <div class="vxf-review" role="dialog" aria-modal="true" aria-labelledby="vxf-review-title" x-data="{ sure: false }" @keydown.escape.window="$wire.set('reviewing', false)">
                <div class="vxf-review__head">
                    <p class="vxf-eyebrow">Final check</p>
                    <h2 id="vxf-review-title">Is {{ $show->title }} done?</h2>
                    <p class="vxf-sub" style="margin:0">Look it over. Once you confirm, the show goes to the fulfillment admin for final sign-off.</p>
                </div>
                <div class="vxf-review__stats">
                    <div class="vxf-review__stat {{ $r['packedBuyers'] === $r['buyers'] ? 'is-ok' : 'is-bad' }}"><b>{{ $r['packedBuyers'] }}<small>/{{ $r['buyers'] }}</small></b><span>buyers packed</span></div>
                    @if ($r['packages'])
                        <div class="vxf-review__stat {{ $r['packedPackages'] === $r['packages'] ? 'is-ok' : 'is-bad' }}"><b>{{ $r['packedPackages'] }}<small>/{{ $r['packages'] }}</small></b><span>packages packed</span></div>
                    @endif
                    <div class="vxf-review__stat {{ $r['openIssues'] ? 'is-warn' : 'is-ok' }}"><b>{{ $r['openIssues'] }}</b><span>open {{ \Illuminate\Support\Str::plural('issue', $r['openIssues']) }}{{ $r['issues'] > $r['openIssues'] ? ' · ' . ($r['issues'] - $r['openIssues']) . ' resolved' : '' }}</span></div>
                    <div class="vxf-review__stat"><b>{{ $r['seconds'] >= 3600 ? gmdate('G\h i\m', $r['seconds']) : intdiv($r['seconds'], 60) . 'm' }}</b><span>packing time</span></div>
                </div>
                <div class="vxf-card" style="padding:14px;margin-top:12px">
                    <h3 style="font-weight:800;margin-bottom:8px">Packing readiness checklist</h3>
                    <div style="display:grid;gap:7px;font-size:13px">
                        <div>{{ $r['packedPackages'] }}/{{ $r['packages'] }} packages packed · {{ $r['unverifiedPackages'] }} not yet marked packed</div>
                        <div>{{ $r['openIssues'] }} unresolved issues · {{ $r['blockingIssues'] }} blocking</div>
                        <div>{{ $r['missingLabels'] }} linked shipments without a synced Whatnot label</div>
                        <div class="vxf-sub">Missing labels are shown for review; packing sign-off remains governed by existing completion and blocking-issue rules. Printing verification is performed before each label print.</div>
                    </div>
                </div>
                @if ($r['blockingIssues'])
                    <div class="vxf-alert" role="alert"><div><strong>{{ $r['blockingIssues'] }} open {{ \Illuminate\Support\Str::plural('issue', $r['blockingIssues']) }} must be resolved first</strong><span class="vxf-sub">Ask the fulfillment admin to resolve it.</span></div></div>
                @else
                    @php $rc = $r['reconcile'] ?? null; $missing = $rc['missing_orders'] ?? []; @endphp
                    @if ($missing)
                        <div class="vxf-alert vxf-alert--warn" role="alert"><div><strong>{{ count($missing) }} {{ \Illuminate\Support\Str::plural('order', count($missing)) }} with no package</strong>
                            <div class="vxf-review__left">@foreach (array_slice($missing, 0, 10) as $m)<span><b>{{ $m['buyer'] ?: '—' }}</b> {{ $m['order'] ? '#' . $m['order'] : '' }}{{ $m['item'] ? ' · ' . \Illuminate\Support\Str::limit($m['item'], 30) : '' }}</span>@endforeach @if (count($missing) > 10)<span>+{{ count($missing) - 10 }} more</span>@endif</div>
                            <span class="vxf-sub">These are on Whatnot but were not packed here ({{ collect($missing)->contains('why', 'Buyer was not on the board') ? 'some buyers ordered after packing started' : 'not in a packed package' }}). Pack them or flag them; if they are handled, you can still confirm.</span></div></div>
                    @endif
                    <label class="vxf-review__confirm"><input type="checkbox" x-model="sure"> <span>I confirm packing for this show is complete.</span></label>
                @endif
                <div class="vxf-review__foot">
                    <button type="button" class="vxf-btn" wire:click="$set('reviewing', false)">Keep packing</button>
                    <button type="button" class="vxf-btn vxf-btn--primary vxf-btn--lg" wire:click="confirmDone" @disabled(! $ready) x-bind:disabled="{{ $ready ? '! sure' : 'true' }}"><x-heroicon-o-check-badge /> Confirm, show is done</button>
                </div>
            </div>
        @endif

        @if ($showFlag)
            <div class="vxf-drawer-backdrop" wire:click="$set('showFlag', false)"></div>
            <div class="vxf-drawer vxf-board" style="border-radius:0" role="dialog" aria-modal="true" aria-labelledby="vxf-flag-title" @keydown.escape.window="$wire.set('showFlag', false)">
                <div class="vxf-drawer__head"><h2 id="vxf-flag-title" style="color:var(--vxf-ink)">Flag an issue</h2>
                    <button type="button" class="vxf-icon-btn" style="color:var(--vxf-ink)" wire:click="$set('showFlag', false)" aria-label="Close"><x-heroicon-o-x-mark /></button></div>
                <div class="vxf-drawer__body">
                    @if ($current)<p style="margin:0"><span class="vxf-letter" style="display:inline-grid">{{ $current->letter }}</span> <strong>{{ $current->buyer_username }}</strong></p>@endif
                    <fieldset style="border:0;margin:0;padding:0"><legend class="vxf-field" style="margin-bottom:6px">What's wrong?</legend>
                        <div class="vxf-grid2">
                            @foreach (\App\Services\FulfillmentFlagService::CATEGORIES as $key => $label)
                                <label class="vxf-btn" style="justify-content:flex-start;{{ $flagType === $key ? 'border-color:#8b5cf6;background:color-mix(in srgb,#8b5cf6 22%,transparent)' : '' }}"><input type="radio" name="flagType" value="{{ $key }}" wire:model.live="flagType" style="accent-color:#8b5cf6"> {{ $label }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                    <label class="vxf-field">Order number (optional)<input class="vxf-input" wire:model="flagOrder"></label>
                    <label class="vxf-field">What happened<textarea class="vxf-textarea" rows="4" wire:model="flagDetails" placeholder="e.g. not on the shelf at Main Warehouse"></textarea></label>
                    @error('flagDetails')<p class="vxf-flash vxf-flash--bad" role="alert">{{ $message }}</p>@enderror
                    <p class="vxf-sub" style="margin:0">The buyer is put on hold and the fulfillment manager is notified. Keep packing the other buyers.</p>
                </div>
                <div class="vxf-drawer__foot">
                    <button type="button" class="vxf-btn" wire:click="$set('showFlag', false)">Cancel</button>
                    <button type="button" class="vxf-btn vxf-btn--primary" style="background:#ea580c;border-color:#ea580c" wire:click="submitFlag">Send flag</button>
                </div>
            </div>
        @endif
    </div>

@else
    {{-- Finished --}}
    <div class="vxf-head">
        <div><h1>{{ $show->title }}</h1><p>{{ \App\Models\FulfillmentRun::statusLabel($run->status) }}{{ $run->station?->name ? ' · ' . $run->station->name : '' }}</p></div>
        <div class="vxf-actions">
            <a class="vxf-btn" href="{{ \App\Filament\Pages\FulfillmentActivity::getUrl(['run' => $run->id]) }}">Open show log</a>
            <a class="vxf-btn" href="{{ \App\Filament\Pages\FulfillmentHome::getUrl() }}">Fulfillment Home</a>
        </div>
    </div>
    @if ($flash)<p class="vxf-flash vxf-flash--{{ $flash['ok'] ? 'ok' : 'bad' }}" role="status">{{ $flash['text'] }}</p>@endif
    <section class="vxf-card vxf-card__body" style="display:grid;gap:12px">
        <dl class="vxf-kv">
            <div><dt>Packing start</dt><dd>{{ $run->started_at?->timezone($tz)->format('M j · g:i A') ?? '—' }}</dd></div>
            <div><dt>Packing complete</dt><dd>{{ $run->finished_at?->timezone($tz)->format('M j · g:i A') ?? '—' }}</dd></div>
            <div><dt>Buyers</dt><dd>{{ $run->buyer_count ?? '—' }}</dd></div>
            <div><dt>Packages</dt><dd>{{ $run->completed_packages }}{{ $run->expected_packages !== null ? ' / ' . $run->expected_packages : '' }}</dd></div>
            <div><dt>Packers</dt><dd>{{ $run->packers->pluck('name')->join(', ') ?: '—' }}</dd></div>
            <div><dt>Final sign-off</dt><dd>{{ $run->approved_at ? 'Signed off by ' . $run->approver?->name . ' · ' . $run->approved_at->timezone($tz)->format('M j, g:i A') : 'Waiting for the fulfillment admin' }}</dd></div>
        </dl>
        @if ($run->discrepancies)
            <div class="vxf-alert" role="note"><div><strong>For the sign-off</strong><ul style="margin:4px 0 0;padding-left:18px">@foreach ($run->discrepancies as $d)<li>{{ $d }}</li>@endforeach</ul></div></div>
        @endif
        @if ($this->canManageHandoff() && in_array($run->status, ['completed', 'approved'], true))
            <section style="display:grid;gap:10px">
                <h2>Payroll handoff</h2>
                @if ($run->packers->count() === 1)
                    @php
                        $singleCounts = app(\App\Services\PayoutService::class)->importedShipmentSplit($run->show);
                    @endphp
                    <p>Assigned worker: {{ $run->packers->first()->name }}</p>
                    @if ($singleCounts !== null)
                        <p>{{ $singleCounts['pwe'] }} PWEs · {{ $singleCounts['labels'] }} labels — imported from Whatnot. Shipment-based compensation is calculated in the weekly draft pay run.</p>
                    @else
                        <p class="vxf-sub">Waiting for complete Whatnot shipment counts. Payroll will flag missing counts for review.</p>
                    @endif
                @elseif ($run->payroll_handoff_at)
                    <p>Sent for payroll review.</p>
                @else
                    <p class="vxf-sub">Multiple historical contributors — manager review is required only for this exception.</p>
                    @php
                        $importedCounts = app(\App\Services\PayoutService::class)->importedShipmentSplit($run->show);
                    @endphp
                    @if ($importedCounts !== null)
                        <p>Whatnot: {{ $importedCounts['pwe'] }} PWEs · {{ $importedCounts['labels'] }} labels</p>
                    @else
                    <p class="vxf-sub">Whatnot counts are incomplete. Verify a physical worksheet for review.</p>
                    <label class="vxf-field">Total shipments (PWEs + labels)<input type="number" min="0" class="vxf-input" wire:model="reportedShipments"></label>
                    @error('reportedShipments')<p role="alert">{{ $message }}</p>@enderror
                    <label class="vxf-field">PWEs<input type="number" min="0" class="vxf-input" wire:model="reportedPwes"></label>
                    @error('reportedPwes')<p role="alert">{{ $message }}</p>@enderror
                    <label><input type="checkbox" wire:model="hardCopyVerified"> Physical worksheet verified</label>
                    @endif
                    <button type="button" class="vxf-btn" wire:click="verifyWorksheet" wire:loading.attr="disabled">Verify counts</button>
                    @if ($run->verified_at)
                        <p>Verified counts: {{ $run->reported_shipments }} shipments · {{ $run->reported_pwes }} PWEs</p>
                        <label class="vxf-field">Packer split<select class="vxf-input" wire:model.live="splitMethod"><option value="single">Single packer</option><option value="even">Even split</option><option value="custom">Custom split</option></select></label>
                        @if ($splitMethod === 'custom')
                            <p class="vxf-sub">Assign counts to every contributor. Totals must match verified counts.</p>
                            @foreach ($run->packers as $packer)
                                <div wire:key="split-{{ $packer->id }}" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:8px;align-items:center">
                                    <strong>{{ $packer->name }}</strong>
                                    <label class="vxf-field">PWEs<input type="number" min="0" step="1" class="vxf-input" wire:model="splitAllocations.{{ $packer->id }}.pwe"></label>
                                    <label class="vxf-field">Labels<input type="number" min="0" step="1" class="vxf-input" wire:model="splitAllocations.{{ $packer->id }}.labels"></label>
                                </div>
                            @endforeach
                        @endif
                        <label class="vxf-field">Split notes<textarea class="vxf-textarea" wire:model="splitNotes"></textarea></label>
                        @error('splitNotes')<p role="alert">{{ $message }}</p>@enderror
                        <button type="button" class="vxf-btn vxf-btn--primary" wire:click="handoffToPayroll" wire:loading.attr="disabled">Send to payroll</button>
                    @endif
                @endif
            </section>
        @endif
        @if ($run->acknowledged_at)
            <p class="vxf-sub" style="margin:0">Confirmed done by {{ $run->acknowledger?->name }} · {{ $run->acknowledged_at->timezone($tz)->format('M j, g:i A') }}</p>
        @elseif ($run->packers->contains('id', auth()->id()))
            <button type="button" class="vxf-btn vxf-btn--primary" style="justify-self:start" wire:click="acknowledge">Confirm this show is done</button>
        @endif
    </section>
@endif
</div>
</x-filament-panels::page>
