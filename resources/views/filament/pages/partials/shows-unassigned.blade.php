{{-- Unassigned queue, opened from the header's "Unassigned" modal: a grid of show
     cards with one assign bar pinned on top, rather than a long stacked list. --}}
<style>
.vx-ua{display:grid;gap:14px}
.vx-ua-groups{display:grid;gap:8px;grid-template-columns:repeat(auto-fill,minmax(200px,1fr))}
.vx-ua-group{display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:44px;padding:10px 12px;border:1px solid rgb(229 231 235);border-radius:12px;background:#fff;text-align:left;font-size:.875rem}
.vx-ua-group:hover{border-color:var(--primary-400,#818cf8)}
.vx-ua-bar{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 12px;border:1px solid rgb(229 231 235);border-radius:14px;background:rgba(255,255,255,.96);backdrop-filter:blur(6px);box-shadow:0 4px 14px -8px rgba(15,23,42,.25)}
.vx-ua-bar .vx-ua-count{font-size:.875rem;font-weight:700;white-space:nowrap}
.vx-ua-bar .vx-ua-hint{font-size:.75rem;color:rgb(107 114 128)}
.vx-ua-bar select{flex:1 1 200px;min-width:0;min-height:40px;border-radius:10px;font-size:.875rem}
.vx-ua-btn{min-height:40px;padding:0 14px;border-radius:10px;font-size:.8125rem;font-weight:700;white-space:nowrap}
.vx-ua-btn.primary{background:var(--primary-600,#4f46e5);color:#fff}
.vx-ua-btn.primary:disabled{opacity:.45;cursor:not-allowed}
.vx-ua-btn.ghost{border:1px solid rgb(209 213 219);background:#fff;color:rgb(55 65 81)}
.vx-ua-grid{display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(250px,1fr))}
.vx-ua-card{position:relative;display:flex;flex-direction:column;gap:8px;padding:14px;border:1px solid rgb(229 231 235);border-radius:16px;background:#fff;transition:border-color .15s,box-shadow .15s}
.vx-ua-card:hover{box-shadow:0 6px 18px -10px rgba(15,23,42,.35)}
.vx-ua-card.is-picked{border-color:var(--primary-500,#6366f1);box-shadow:0 0 0 2px rgba(99,102,241,.25)}
.vx-ua-top{display:flex;align-items:flex-start;justify-content:space-between;gap:10px}
.vx-ua-date{display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:48px;padding:6px 4px;border-radius:12px;background:rgb(238 242 255);color:rgb(67 56 202);line-height:1}
.vx-ua-date b{font-size:1.25rem}
.vx-ua-date small{margin-top:2px;font-size:.625rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.vx-ua-pick{display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:10px;cursor:pointer}
.vx-ua-pick input{width:20px;height:20px;border-radius:6px;cursor:pointer}
.vx-ua-chan{align-self:flex-start;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;border-radius:999px;background:rgb(238 242 255);padding:2px 8px;font-size:.6875rem;font-weight:700;color:rgb(67 56 202)}
.vx-ua-title{font-size:.9375rem;font-weight:700;line-height:1.3;overflow-wrap:anywhere;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.vx-ua-time{font-size:.75rem;color:rgb(107 114 128)}
.vx-ua-card select{margin-top:auto;width:100%;min-height:40px;border-radius:10px;font-size:.875rem}
.vx-ua-empty{padding:32px 16px;border:1px dashed rgb(209 213 219);border-radius:16px;text-align:center;font-size:.875rem;color:rgb(107 114 128)}
.dark .vx-ua-group,.dark .vx-ua-card,.dark .vx-ua-btn.ghost{background:rgb(17 24 39);border-color:rgb(55 65 81);color:rgb(229 231 235)}
.dark .vx-ua-bar{background:rgba(17,24,39,.96);border-color:rgb(55 65 81)}
.dark .vx-ua-date,.dark .vx-ua-chan{background:rgba(67,56,202,.25);color:rgb(165 180 252)}
.dark .vx-ua-bar select,.dark .vx-ua-card select{background:rgb(3 7 18);border-color:rgb(75 85 99);color:rgb(229 231 235)}
@media(max-width:640px){.vx-ua-bar .vx-ua-hint{display:none}.vx-ua-bar select{flex-basis:100%}.vx-ua-bar .vx-ua-btn{flex:1}}
</style>
@php $ids = $page->unassignedShows->pluck('id')->map(fn ($id) => (string) $id)->values(); @endphp
<div class="vx-ua" x-data="{ ids: @js($ids) }">
    @if(\App\Filament\Pages\MarketplaceReconciliation::canAccess())
        <section class="vx-ua-bar">
            <div class="flex-1"><strong>Marketplace sales</strong><p class="vx-ua-hint">Assign Marketplace orders to streamers for regular payroll. No show report required.</p></div>
            <a class="vx-ua-btn ghost inline-flex items-center gap-2" href="{{ \App\Filament\Pages\MarketplaceReconciliation::getUrl(panel:'admin') }}"><x-filament::icon icon="heroicon-o-shopping-bag" class="h-5 w-5"/> Review Marketplace sales</a>
        </section>
    @endif

    @if($page->detectedHostGroups->isNotEmpty())
        <section>
            <p class="text-sm font-semibold">Detected streamer groups</p>
            <p class="mb-2 mt-0.5 text-xs text-gray-500">Suggested from “w/” or “with” in titles. Review before assigning; unclear titles stay below.</p>
            <div class="vx-ua-groups">
                @foreach($page->detectedHostGroups as $group)
                    <button type="button" wire:key="host-{{ $group['key'] }}" wire:click="mountAction('reviewDetectedHost', {{ \Illuminate\Support\Js::from(['group' => $group['key']]) }})" class="vx-ua-group">
                        <span class="font-semibold">{{ $group['name'] }}</span><span class="text-xs text-gray-500">{{ $group['shows']->count() }} shows · Review</span>
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    @if($page->unassignedShows->isNotEmpty())
        <div class="vx-ua-bar">
            <span class="vx-ua-count" x-text="($wire.selectedUnassignedShows?.length || 0) + ' selected'">0 selected</span>
            <span class="vx-ua-hint">Tick cards, pick a streamer, assign them all at once — or use each card’s own picker.</span>
            <button type="button" class="vx-ua-btn ghost"
                x-on:click="$wire.selectedUnassignedShows = ($wire.selectedUnassignedShows?.length === ids.length) ? [] : [...ids]"
                x-text="($wire.selectedUnassignedShows?.length === ids.length) ? 'Clear' : 'Select all'">Select all</button>
            <select wire:model="bulkStreamerId" aria-label="Streamer for selected shows">
                <option value="">Choose streamer…</option>
                @foreach($page->streamers as $st)<option value="{{ $st->id }}">{{ $st->name }}</option>@endforeach
            </select>
            <button type="button" class="vx-ua-btn primary" x-bind:disabled="! ($wire.selectedUnassignedShows?.length)"
                wire:click="assignSelectedShows" wire:confirm="Assign all selected unassigned shows to this streamer?" wire:loading.attr="disabled" wire:target="assignSelectedShows">
                <span wire:loading.remove wire:target="assignSelectedShows">Assign selected</span><span wire:loading wire:target="assignSelectedShows">Assigning…</span>
            </button>
            @error('selectedUnassignedShows')<p class="w-full text-sm text-red-600">{{ $message }}</p>@enderror
            @error('bulkStreamerId')<p class="w-full text-sm text-red-600">{{ $message }}</p>@enderror
        </div>
    @endif

    @if($page->unassignedShows->isNotEmpty())
        <div class="vx-ua-grid">
            @foreach($page->unassignedShows as $show)
                <article wire:key="unassigned-{{ $show->id }}" class="vx-ua-card"
                    x-bind:class="($wire.selectedUnassignedShows || []).map(String).includes('{{ $show->id }}') && 'is-picked'">
                    <div class="vx-ua-top">
                        <div class="vx-ua-date" aria-hidden="true">
                            <b>{{ $show->show_date?->format('j') ?? '–' }}</b><small>{{ $show->show_date?->format('D') ?? '' }}</small>
                        </div>
                        <label class="vx-ua-pick" title="Select for bulk assign">
                            <input type="checkbox" wire:model="selectedUnassignedShows" value="{{ $show->id }}" aria-label="Select {{ $show->title }}">
                        </label>
                    </div>
                    <span class="vx-ua-chan" title="Channel">{{ $show->channel?->display_title ?: ($show->channel?->name ?? 'No channel') }}</span>
                    <div class="vx-ua-title" title="{{ $show->title }}">{{ $show->title }}</div>
                    <div class="vx-ua-time">{{ $show->show_date?->format('D, M j') }} · {{ $show->start_time?->format('g:i A') ?: 'Time not set' }}</div>
                    <select aria-label="Assign streamer to {{ $show->title }}" wire:loading.attr="disabled" wire:target="assignStreamer" wire:change="assignStreamer({{ $show->id }}, $event.target.value)">
                        <option value="">Assign streamer…</option>
                        @foreach($page->streamers as $st)<option value="{{ $st->id }}">{{ $st->name }}</option>@endforeach
                    </select>
                </article>
            @endforeach
        </div>
    @else
        <div class="vx-ua-empty">Every show this month has a streamer.</div>
    @endif
</div>
