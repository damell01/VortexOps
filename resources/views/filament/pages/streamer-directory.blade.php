<x-filament-panels::page>
@php
    $people = $this->streamers;
    $labels = \App\Models\Streamer::statusLabels();
    $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : null;
@endphp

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

        <div class="vxw-rows" wire:loading.class="opacity-60" wire:target="setStatus,search" style="transition:opacity 150ms">
            @forelse($people as $s)
                <div class="vxw-row" wire:key="streamer-{{ $s->id }}">
                    <div class="vxw-row-main">
                        <div class="vxw-row-line">
                            <span class="vxw-row-title">{{ $s->name }}</span>
                            <span @class(['vxw-pill vxw-pill--dot', 'vxw-pill--ok' => $s->status === 'active', 'vxw-pill--warn' => $s->status === 'on_leave', 'vxw-pill--info' => ! in_array($s->status, ['active', 'on_leave'], true)])>{{ $labels[$s->status] ?? ucfirst((string) $s->status) }}</span>
                        </div>
                        <div class="vxw-row-line">
                            @if($s->channel)<span>{{ $s->channel->name }}</span>@endif
                            @if($s->business)<span>{{ $s->business->name }}</span>@endif
                            @if($s->email)<a href="mailto:{{ $s->email }}" class="underline">{{ $s->email }}</a>@endif
                            @if($s->phone)<a href="tel:{{ preg_replace('/[^0-9+]/', '', $s->phone) }}" class="underline">{{ $s->phone }}</a>@endif
                        </div>
                        @if($s->aliases->isNotEmpty())
                            <div class="vxw-row-line"><span>Also shows up as: {{ $s->aliases->pluck('alias')->implode(', ') }}</span></div>
                        @endif
                    </div>
                    <div class="vxw-row-side" style="text-align:right">
                        <span class="vxw-meta">Last show: {{ $day($s->last_show_date) ?? 'none yet' }}</span>
                        <span class="vxw-meta">Next show: {{ $day($s->next_show_date) ?? 'not scheduled' }}</span>
                        <span class="vxw-meta">{{ $s->shows_this_month }} {{ \Illuminate\Support\Str::plural('show', $s->shows_this_month) }} this month</span>
                    </div>
                </div>
            @empty
                <div class="vxw-empty">
                    <x-filament::icon icon="heroicon-o-user-group" />
                    <div class="vxw-empty-title">{{ filled($this->search) ? 'No streamers match' : 'No streamers here' }}</div>
                    <div class="vxw-empty-text">Try another status above.</div>
                </div>
            @endforelse
        </div>
    </section>
</div>
</x-filament-panels::page>
