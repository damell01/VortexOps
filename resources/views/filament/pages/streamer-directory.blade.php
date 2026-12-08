<x-filament-panels::page>
@php
    $people = $this->streamers;
    $labels = \App\Models\Streamer::statusLabels();
    $showLabels = \App\Models\Show::statusLabels();
    $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : null;
    $initials = fn ($name) => collect(preg_split('/[^\p{L}\p{N}]+/u', trim((string) $name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('') ?: '?';
    $tone = fn ($status) => match ($status) { 'active' => 'ok', 'on_leave' => 'warn', default => 'info' };
    $profile = $this->profile;
@endphp
<style>
.vx-sd-grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));padding:16px}
.vx-sd-card{display:flex;flex-direction:column;gap:12px;width:100%;padding:16px;border:1px solid rgb(229 231 235);border-radius:18px;background:#fff;text-align:left;cursor:pointer;transition:border-color .15s,box-shadow .15s,transform .15s}
.vx-sd-card:hover{border-color:var(--primary-400,#818cf8);box-shadow:0 10px 24px -14px rgba(15,23,42,.4);transform:translateY(-1px)}
.vx-sd-card:focus-visible{outline:2px solid var(--primary-500,#6366f1);outline-offset:2px}
.vx-sd-head{display:flex;align-items:center;gap:12px;min-width:0}
.vx-sd-avatar{display:flex;flex:0 0 auto;align-items:center;justify-content:center;width:46px;height:46px;border-radius:14px;background:linear-gradient(135deg,#6366f1,#a855f7);color:#fff;font-weight:800;font-size:1rem;letter-spacing:.02em}
.vx-sd-card.is-off .vx-sd-avatar{background:linear-gradient(135deg,#9ca3af,#6b7280)}
.vx-sd-name{min-width:0;font-size:1rem;font-weight:800;line-height:1.2;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-sd-sub{margin-top:3px;font-size:.75rem;color:rgb(107 114 128);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-sd-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px}
.vx-sd-stat{padding:8px;border-radius:12px;background:rgb(249 250 251)}
.vx-sd-stat small{display:block;font-size:.625rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:rgb(107 114 128)}
.vx-sd-stat b{display:block;margin-top:2px;font-size:.8125rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.vx-sd-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:.75rem;color:rgb(107 114 128)}
.vx-sd-foot span:last-child{font-weight:700;color:var(--primary-600,#4f46e5)}
.vx-sd-veil{position:fixed;inset:0;z-index:60;display:flex;align-items:center;justify-content:center;padding:24px;background:rgba(15,23,42,.55)}
.vx-sd-panel{position:relative;display:flex;flex-direction:column;width:min(1180px,100%);max-height:calc(100dvh - 48px);border-radius:22px;background:#f8fafc;box-shadow:0 30px 60px -20px rgba(15,23,42,.5);overflow:hidden}
.vx-sd-panel-head{display:flex;align-items:center;gap:14px;padding:18px 22px;background:#fff;border-bottom:1px solid rgb(229 231 235)}
.vx-sd-panel-body{flex:1;overflow-y:auto;padding:22px;display:grid;gap:22px;align-content:start}
.vx-sd-kpis{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(140px,1fr))}
.vx-sd-kpi{padding:12px 14px;border:1px solid rgb(229 231 235);border-radius:14px;background:#fff}
.vx-sd-kpi small{display:block;font-size:.6875rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:rgb(107 114 128)}
.vx-sd-kpi b{display:block;margin-top:4px;font-size:1.125rem}
.vx-sd-kpi em{display:block;margin-top:2px;font-style:normal;font-size:.6875rem;color:rgb(107 114 128)}
.vx-sd-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
.vx-sd-tabs button{min-height:36px;padding:0 14px;border-radius:999px;border:1px solid rgb(229 231 235);background:#fff;font-size:.8125rem;font-weight:700}
.vx-sd-tabs button.is-on{border-color:var(--primary-500,#6366f1);background:rgb(238 242 255);color:rgb(67 56 202)}
.vx-sd-money{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;margin-top:10px}
.vx-sd-money div{padding:6px 8px;border-radius:10px;background:rgb(249 250 251)}
.vx-sd-money small{display:block;font-size:.5625rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:rgb(107 114 128)}
.vx-sd-money b{display:block;font-size:.8125rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.vx-sd-info{display:flex;flex-wrap:wrap;gap:8px 18px;font-size:.8125rem;color:rgb(75 85 99)}
.vx-sd-info a{text-decoration:underline}
.vx-sd-close{margin-left:auto;display:flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:12px;border:1px solid rgb(229 231 235)}
.vx-sd-close svg{width:20px;height:20px}
.vx-sd-h{margin-bottom:8px;font-size:.8125rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:rgb(75 85 99)}
.vx-sd-kv{display:grid;gap:6px;font-size:.875rem}
.vx-sd-kv a{text-decoration:underline}
.vx-sd-tags{display:flex;flex-wrap:wrap;gap:6px}
.vx-sd-tag{border-radius:999px;background:rgb(238 242 255);padding:3px 10px;font-size:.75rem;font-weight:700;color:rgb(67 56 202)}
.vx-sd-list{display:grid;gap:10px;grid-template-columns:repeat(auto-fill,minmax(250px,1fr))}
.vx-sd-show{flex-direction:column;align-items:stretch!important}
.vx-sd-show-top{display:flex;align-items:center;gap:12px;min-width:0}
.vx-sd-show{display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid rgb(229 231 235);border-radius:14px;background:#fff}
a.vx-sd-show:hover{border-color:var(--primary-400,#818cf8)}
.vx-sd-date{display:flex;flex:0 0 auto;flex-direction:column;align-items:center;justify-content:center;width:46px;padding:5px 0;border-radius:11px;background:rgb(238 242 255);color:rgb(67 56 202);line-height:1}
.vx-sd-date b{font-size:1.125rem}
.vx-sd-date small{margin-top:2px;font-size:.5625rem;font-weight:800;text-transform:uppercase}
.vx-sd-show.is-past .vx-sd-date{background:rgb(243 244 246);color:rgb(75 85 99)}
.vx-sd-show-title{font-size:.875rem;font-weight:700;line-height:1.3;overflow-wrap:anywhere;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.vx-sd-show-meta{margin-top:2px;font-size:.75rem;color:rgb(107 114 128)}
.vx-sd-none{padding:14px;border:1px dashed rgb(209 213 219);border-radius:14px;font-size:.875rem;color:rgb(107 114 128);text-align:center}
.dark .vx-sd-card,.dark .vx-sd-panel,.dark .vx-sd-show{background:rgb(17 24 39);border-color:rgb(55 65 81)}
.dark .vx-sd-stat{background:rgb(31 41 55)}
.dark .vx-sd-panel-head,.dark .vx-sd-close{border-color:rgb(55 65 81)}
.dark .vx-sd-h{color:rgb(156 163 175)}
.dark .vx-sd-date,.dark .vx-sd-tag{background:rgba(67,56,202,.25);color:rgb(165 180 252)}
.dark .vx-sd-show.is-past .vx-sd-date{background:rgb(31 41 55);color:rgb(209 213 219)}
@media(max-width:640px){.vx-sd-grid{padding:12px;gap:10px}.vx-sd-veil{padding:0;align-items:stretch}.vx-sd-panel{max-height:100dvh;border-radius:0}.vx-sd-panel-head,.vx-sd-panel-body{padding:14px}}
.dark .vx-sd-panel{background:rgb(3 7 18)}.dark .vx-sd-kpi,.dark .vx-sd-tabs button,.dark .vx-sd-panel-head{background:rgb(17 24 39);border-color:rgb(55 65 81)}.dark .vx-sd-money div{background:rgb(31 41 55)}.dark .vx-sd-info{color:rgb(209 213 219)}
</style>

<div class="vxw" data-vx-page="streamer-directory">
    <section class="vxw-card">
        <div class="vxw-card-head">
            <div class="vxw-chips" role="group" aria-label="Status">
                @foreach(['active' => 'Active', 'on_leave' => 'On leave', 'inactive' => 'Inactive', 'all' => 'Everyone'] as $key => $label)
                    <button type="button" @class(['vxw-chip', 'is-active' => $this->status === $key]) wire:click="setStatus('{{ $key }}')" aria-pressed="{{ $this->status === $key ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            <div class="vxw-search w-full sm:w-64">
                <x-filament::icon icon="heroicon-m-magnifying-glass" />
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search name, alias or email" class="vxw-input" aria-label="Search streamers">
            </div>
        </div>

        <div wire:loading.class="opacity-60" wire:target="setStatus,search" style="transition:opacity 150ms">
            @if($people->isEmpty())
                <div class="vxw-empty">
                    <x-filament::icon icon="heroicon-o-user-group" />
                    <div class="vxw-empty-title">{{ filled($this->search) ? 'No streamers match' : 'No streamers here' }}</div>
                    <div class="vxw-empty-text">Try another status above.</div>
                </div>
            @else
                <div class="vx-sd-grid">
                    @foreach($people as $s)
                        <button type="button" wire:key="streamer-{{ $s->id }}" wire:click="openStreamer({{ $s->id }})" @class(['vx-sd-card', 'is-off' => $s->status !== 'active']) aria-label="Open {{ $s->name }}’s schedule">
                            <div class="vx-sd-head">
                                <div class="vx-sd-avatar" aria-hidden="true">{{ $initials($s->name) }}</div>
                                <div class="min-w-0">
                                    <div class="vx-sd-name">{{ $s->name }}</div>
                                    <div class="vx-sd-sub">{{ collect([$s->channel?->name, $s->business?->name])->filter()->implode(' · ') ?: ($s->email ?: 'No channel') }}</div>
                                </div>
                                <span @class(['vxw-pill vxw-pill--dot ml-auto shrink-0', 'vxw-pill--'.$tone($s->status)])>{{ $labels[$s->status] ?? ucfirst((string) $s->status) }}</span>
                            </div>
                            <div class="vx-sd-stats">
                                <div class="vx-sd-stat"><small>Last</small><b>{{ $s->last_show_date ? \Illuminate\Support\Carbon::parse($s->last_show_date)->format('M j') : '—' }}</b></div>
                                <div class="vx-sd-stat"><small>Next</small><b>{{ $s->next_show_date ? \Illuminate\Support\Carbon::parse($s->next_show_date)->format('M j') : '—' }}</b></div>
                                <div class="vx-sd-stat"><small>This month</small><b>{{ $s->shows_this_month }} {{ \Illuminate\Support\Str::plural('show', $s->shows_this_month) }}</b></div>
                            </div>
                            <div class="vx-sd-foot">
                                <span>{{ $s->aliases->isNotEmpty() ? 'Also: '.\Illuminate\Support\Str::limit($s->aliases->pluck('alias')->implode(', '), 32) : '' }}</span>
                                <span>View schedule →</span>
                            </div>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    @if($profile)
        @php
            $p = $profile['streamer'];
            $usd = fn ($v) => '$'.number_format((float) $v, 2);
            $m90 = $profile['money90']; $mm = $profile['moneyMonth'];
        @endphp
        {{-- Closing hides the modal at once in the browser, then tells the server;
             a slow or failed request (e.g. during a deploy) can't leave it stuck open. --}}
        <div wire:key="profile-{{ $p->id }}-{{ $this->profileOpenCount }}" x-data="{ open: true, tab: @js($profile['upcoming']->isEmpty() && $profile['recent']->isNotEmpty() ? 'past' : 'upcoming'), close() { if (!this.open) return; this.open = false; const u = new URL(location.href); u.searchParams.delete('streamer'); history.replaceState(history.state, '', u); $wire.closeStreamer().catch(() => {}); } }" x-show="open" x-cloak x-on:keydown.escape.window="close()">
            <div class="vx-sd-veil" x-on:click.self="close()">
                <div class="vx-sd-panel" role="dialog" aria-modal="true" aria-label="{{ $p->name }}’s schedule and shows" x-trap.inert.noscroll="open">
                    <div class="vx-sd-panel-head">
                        <div class="vx-sd-avatar" aria-hidden="true">{{ $initials($p->name) }}</div>
                        <div class="min-w-0">
                            <div class="vx-sd-name" style="white-space:normal;font-size:1.25rem">{{ $p->name }}</div>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <span @class(['vxw-pill vxw-pill--dot', 'vxw-pill--'.$tone($p->status)])>{{ $labels[$p->status] ?? ucfirst((string) $p->status) }}</span>
                                @if($p->channel)<span class="vx-sd-tag">{{ $p->channel->name }}</span>@endif
                                @foreach($profile['usualDays'] as $d)<span class="vx-sd-tag">{{ $d }}</span>@endforeach
                                @if($profile['usualTime'])<span class="vx-sd-tag">around {{ $profile['usualTime'] }}</span>@endif
                            </div>
                        </div>
                        <button type="button" class="vx-sd-close" x-on:click="close()" aria-label="Close"><x-filament::icon icon="heroicon-m-x-mark" /></button>
                    </div>
                    <div class="vx-sd-panel-body">
                        <div class="vx-sd-info">
                            @if($p->email)<span>Email: <a href="mailto:{{ $p->email }}">{{ $p->email }}</a></span>@endif
                            @if($p->phone)<span>Phone: <a href="tel:{{ preg_replace('/[^0-9+]/', '', $p->phone) }}">{{ $p->phone }}</a></span>@endif
                            @if($p->business)<span>Business: {{ $p->business->name }}</span>@endif
                            @if($p->aliases->isNotEmpty())<span>Also shows up as: {{ $p->aliases->pluck('alias')->implode(', ') }}</span>@endif
                            @if(! $p->email && ! $p->phone)<span>No contact details on file.</span>@endif
                        </div>

                        <div class="vx-sd-kpis">
                            <div class="vx-sd-kpi"><small>Shows this month</small><b>{{ $profile['thisMonth'] }}</b><em>{{ $profile['total'] }} all time</em></div>
                            <div class="vx-sd-kpi"><small>Gross this month</small><b>{{ $usd($mm['gross']) }}</b><em>{{ $usd($m90['gross']) }} last 90 days</em></div>
                            <div class="vx-sd-kpi"><small>Net this month</small><b>{{ $usd($mm['net']) }}</b><em>{{ $usd($m90['net']) }} last 90 days</em></div>
                            <div class="vx-sd-kpi"><small>Product cost this month</small><b>{{ $usd($mm['cost']) }}</b><em>{{ $usd($m90['cost']) }} last 90 days</em></div>
                        </div>

                        <section>
                            <div class="vx-sd-tabs" role="tablist">
                                <button type="button" role="tab" x-bind:class="tab === 'upcoming' && 'is-on'" x-on:click="tab = 'upcoming'">Upcoming ({{ $profile['upcoming']->count() }})</button>
                                <button type="button" role="tab" x-bind:class="tab === 'past' && 'is-on'" x-on:click="tab = 'past'">Previous shows ({{ $profile['recent']->count() }})</button>
                            </div>

                            <div x-show="tab === 'upcoming'" class="vx-sd-list">
                                @forelse($profile['upcoming'] as $show)
                                    @php $url = $this->showUrl($show); @endphp
                                    <{{ $url ? 'a' : 'div' }} @if($url) href="{{ $url }}" wire:navigate @endif class="vx-sd-show" wire:key="up-{{ $show->id }}">
                                        <div class="vx-sd-show-top">
                                            <div class="vx-sd-date"><b>{{ $show->show_date?->format('j') }}</b><small>{{ $show->show_date?->format('M D') }}</small></div>
                                            <div class="min-w-0">
                                                <div class="vx-sd-show-title">{{ $show->title ?: 'Show #'.$show->id }}</div>
                                                <div class="vx-sd-show-meta">{{ $show->start_time?->format('g:i A') ?: 'Time not set' }}@if($show->channel) · {{ $show->channel->name }}@endif</div>
                                            </div>
                                        </div>
                                    </{{ $url ? 'a' : 'div' }}>
                                @empty
                                    <div class="vx-sd-none" style="grid-column:1/-1">Nothing scheduled yet.</div>
                                @endforelse
                            </div>

                            <div x-show="tab === 'past'" x-cloak class="vx-sd-list">
                                @forelse($profile['recent'] as $show)
                                    @php $url = $this->showUrl($show); $cost = $show->streamerLogEntry?->product_cost; @endphp
                                    <{{ $url ? 'a' : 'div' }} @if($url) href="{{ $url }}" wire:navigate @endif class="vx-sd-show is-past" wire:key="past-{{ $show->id }}">
                                        <div class="vx-sd-show-top">
                                            <div class="vx-sd-date"><b>{{ $show->show_date?->format('j') }}</b><small>{{ $show->show_date?->format('M D') }}</small></div>
                                            <div class="min-w-0">
                                                <div class="vx-sd-show-title">{{ $show->title ?: 'Show #'.$show->id }}</div>
                                                <div class="vx-sd-show-meta">{{ $show->start_time?->format('g:i A') ?: 'Time not set' }}@if($show->channel) · {{ $show->channel->name }}@endif @if($show->status) · {{ $showLabels[$show->status] ?? ucfirst(str_replace('_', ' ', $show->status)) }}@endif</div>
                                            </div>
                                        </div>
                                        <div class="vx-sd-money">
                                            <div><small>Gross</small><b>{{ $show->gross_revenue !== null ? $usd($show->gross_revenue) : '—' }}</b></div>
                                            <div><small>Net</small><b>{{ $show->whatnot_net !== null ? $usd($show->whatnot_net) : '—' }}</b></div>
                                            <div><small>Cost</small><b>{{ $cost !== null ? $usd($cost) : '—' }}</b></div>
                                        </div>
                                    </{{ $url ? 'a' : 'div' }}>
                                @empty
                                    <div class="vx-sd-none" style="grid-column:1/-1">No shows yet.</div>
                                @endforelse
                            </div>
                        </section>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
</x-filament-panels::page>
