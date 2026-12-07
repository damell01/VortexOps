<x-filament-panels::page>
@php
    $items = $this->tab === 'items' ? $this->items : collect();
    $resets = $this->tab === 'resets' ? $this->resets : collect();
    $canRestore = $this->canRestoreItems();
    $canUndo = $this->canUndoResets();
    $units = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
@endphp

<div class="vxw" data-vx-page="recently-deleted">
    <section class="vxw-card">
        <nav class="vxw-pipeline" aria-label="What was removed">
            <button type="button" class="vxw-tab" wire:click="setTab('items')" aria-current="{{ $this->tab === 'items' ? 'true' : 'false' }}">
                <span class="vxw-tab-label">Deleted items</span>
                <span class="vxw-tab-count">{{ $this->tab === 'items' ? $items->count() : '—' }}</span>
            </button>
            <button type="button" class="vxw-tab" wire:click="setTab('resets')" aria-current="{{ $this->tab === 'resets' ? 'true' : 'false' }}">
                <span class="vxw-tab-label">Stock resets</span>
                <span class="vxw-tab-count">{{ $this->tab === 'resets' ? $resets->count() : '—' }}</span>
            </button>
        </nav>

        <div class="vxw-card-head" style="border-top:1px solid var(--vxw-border)">
            <div class="vxw-chips" role="group" aria-label="Date range">
                @foreach(\App\Filament\Pages\RecentlyDeleted::RANGES as $days => $label)
                    <button type="button" @class(['vxw-chip', 'is-active' => $this->days === $days]) wire:click="setDays({{ $days }})" aria-pressed="{{ $this->days === $days ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            @if($this->tab === 'items')
                <div class="vxw-search w-full sm:w-64">
                    <x-filament::icon icon="heroicon-m-magnifying-glass" />
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search name or SKU" class="vxw-input" aria-label="Search deleted items">
                </div>
            @endif
        </div>

        <div wire:loading.class="opacity-60" wire:target="setTab,setDays,search,restore,restoreSelected,undoReset,undoResetsFrom" style="transition:opacity 150ms">
        @if($this->tab === 'items')
            @if($canRestore && $items->isNotEmpty())
                <div class="vxw-card-foot" style="border-top:0;border-bottom:1px solid var(--vxw-border)">
                    <span class="vxw-meta">
                        @if(count($this->selected))
                            <strong class="text-[var(--vxw-text)]">{{ count($this->selected) }}</strong> selected
                        @else
                            Tick items to restore several at once.
                        @endif
                    </span>
                    <div class="flex flex-wrap gap-2">
                        @if(count($this->selected))
                            <button type="button" class="vxw-btn vxw-btn--ghost vxw-btn--sm" wire:click="clearSelection">Clear</button>
                            <button type="button" class="vxw-btn vxw-btn--sm" wire:click="restoreSelected(false)" wire:confirm="Restore {{ count($this->selected) }} selected products with zero stock?">Restore only</button>
                            <button type="button" class="vxw-btn vxw-btn--primary vxw-btn--sm" wire:click="restoreSelected(true)" wire:confirm="Restore {{ count($this->selected) }} selected products and put their stock back where it was?">Restore with stock</button>
                        @else
                            <button type="button" class="vxw-btn vxw-btn--sm" wire:click="selectAll">Select all {{ $items->count() }}</button>
                        @endif
                    </div>
                </div>
            @endif

            <div class="vxw-rows">
                @forelse($items as $row)
                    <div class="vxw-row" wire:key="deleted-{{ $row['id'] }}">
                        <div class="vxw-row-main" style="grid-template-columns:auto minmax(0,1fr);display:grid;column-gap:12px;align-items:start">
                            @if($canRestore)
                                <input type="checkbox" class="mt-1 h-[18px] w-[18px] rounded" wire:model.live="selected" value="{{ $row['id'] }}" aria-label="Select {{ $row['name'] }}">
                            @else
                                <span></span>
                            @endif
                            <div class="grid gap-1">
                                <span class="vxw-row-title" style="white-space:normal">{{ $row['name'] }}</span>
                                <div class="vxw-row-line">
                                    <span>Deleted {{ $row['deleted_at']?->diffForHumans() }} · {{ $row['deleted_at']?->format('M j, g:i A') }}</span>
                                    @if($row['sku'])<span>SKU {{ $row['sku'] }}</span>@endif
                                </div>
                                <div class="vxw-row-line">
                                    @if($row['units'] > 0)
                                        <span class="vxw-pill vxw-pill--info" style="height:22px">{{ $units($row['units']) }} units written off</span>
                                        @foreach($row['by_location'] as $place)
                                            <span>{{ $place['location'] }}: {{ $units($place['units']) }}</span>
                                        @endforeach
                                    @else
                                        <span>Had no stock when deleted</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                        @if($canRestore)
                            <div class="vxw-row-side">
                                @if($row['units'] > 0)
                                    <button type="button" class="vxw-btn vxw-btn--sm" wire:click="restore({{ $row['id'] }}, false)" wire:confirm="Restore {{ $row['name'] }} with zero stock?">Restore only</button>
                                    <button type="button" class="vxw-btn vxw-btn--primary vxw-btn--sm" wire:click="restore({{ $row['id'] }}, true)" wire:confirm="Restore {{ $row['name'] }} and put {{ $units($row['units']) }} units back where they were?">Restore with stock</button>
                                @else
                                    <button type="button" class="vxw-btn vxw-btn--primary vxw-btn--sm" wire:click="restore({{ $row['id'] }}, false)" wire:confirm="Restore {{ $row['name'] }}?">Restore</button>
                                @endif
                            </div>
                        @endif
                    </div>
                @empty
                    <div class="vxw-empty">
                        <x-filament::icon icon="heroicon-o-archive-box" />
                        <div class="vxw-empty-title">{{ filled($this->search) ? 'No deleted items match' : 'Nothing deleted in this period' }}</div>
                        <div class="vxw-empty-text">Try a longer date range above.</div>
                    </div>
                @endforelse
            </div>
        @else
            @if($canUndo && $resets->contains(fn ($r) => $r['undoable'] && ! $r['undone']))
                <div class="vxw-card-foot" style="border-top:0;border-bottom:1px solid var(--vxw-border);justify-content:flex-start">
                    <x-filament::icon icon="heroicon-m-information-circle" class="h-4 w-4 text-[var(--vxw-faint)]" />
                    <span class="vxw-meta"><strong class="text-[var(--vxw-text)]">Undo from this day on</strong> puts stock back to how it was before that day's resets — that day and every later reset still in place.</span>
                </div>
            @endif
            <div class="vxw-rows">
                @forelse($resets->groupBy('day') as $day => $dayResets)
                    @php
                        $pending = $resets->filter(fn ($r) => $r['day'] >= $day && $r['undoable'] && ! $r['undone']);
                        $pendingUnits = $units($pending->sum('units'));
                        $dayLabel = \Illuminate\Support\Carbon::parse($day)->format('D, M j');
                    @endphp
                    <div class="vxw-row" wire:key="reset-day-{{ $day }}" style="background:var(--vxw-surface-2)">
                        <div class="vxw-row-main">
                            <span class="vxw-row-title">{{ $dayLabel }}</span>
                            <span class="vxw-meta">{{ $dayResets->count() }} {{ \Illuminate\Support\Str::plural('reset', $dayResets->count()) }} · {{ $units($dayResets->sum('units')) }} units removed</span>
                        </div>
                        <div class="vxw-row-side">
                            @if($canUndo && $pending->isNotEmpty())
                                <button type="button" class="vxw-btn vxw-btn--primary vxw-btn--sm" wire:click="undoResetsFrom('{{ $day }}')" wire:loading.attr="disabled" wire:target="undoResetsFrom"
                                    wire:confirm="Put stock back to how it was before {{ $dayLabel }}? This undoes {{ $pending->count() }} {{ \Illuminate\Support\Str::plural('reset', $pending->count()) }} ({{ $pendingUnits }} units) made that day or later. Counts that changed since are added to, not overwritten.">
                                    Undo from this day on
                                </button>
                            @elseif($dayResets->every(fn ($r) => $r['undone']))
                                <span class="vxw-pill vxw-pill--ok vxw-pill--dot">All undone</span>
                            @endif
                        </div>
                    </div>
                    @foreach($dayResets as $reset)
                    <div class="vxw-row" wire:key="reset-{{ $reset['id'] }}">
                        <div class="vxw-row-main">
                            <div class="vxw-row-line">
                                <span @class(['vxw-pill vxw-pill--dot', 'vxw-pill--warn' => $reset['scope'] === 'All stock', 'vxw-pill--info' => $reset['scope'] !== 'All stock'])>{{ $reset['scope'] }}</span>
                                <span>{{ $reset['at']?->format('g:i A') }}</span>
                                <span>by {{ $reset['by'] }}</span>
                            </div>
                            <span class="vxw-row-title" style="white-space:normal">{{ $reset['reason'] ?: 'No reason given' }}</span>
                            <div class="vxw-row-line">
                                <span>{{ $units($reset['units']) }} units · {{ $reset['products'] }} {{ \Illuminate\Support\Str::plural('product', $reset['products']) }}</span>
                                @if($reset['locations'])<span>{{ implode(', ', $reset['locations']) }}</span>@endif
                            </div>
                        </div>
                        <div class="vxw-row-side">
                            @if($reset['undone'])
                                <span class="vxw-pill vxw-pill--ok vxw-pill--dot">Undone</span>
                            @elseif($canUndo && $reset['undoable'])
                                <button type="button" class="vxw-btn vxw-btn--sm" wire:click="undoReset('{{ $reset['id'] }}')" wire:confirm="Put back the {{ $units($reset['units']) }} units this one reset removed? Counts that changed since are added to, not overwritten.">Undo just this</button>
                            @endif
                        </div>
                    </div>
                    @endforeach
                @empty
                    <div class="vxw-empty">
                        <x-filament::icon icon="heroicon-o-arrow-path" />
                        <div class="vxw-empty-title">No stock resets in this period</div>
                        <div class="vxw-empty-text">Try a longer date range above.</div>
                    </div>
                @endforelse
            </div>
        @endif
        </div>
    </section>

    <p class="vxw-meta">Restoring adds the removed units back at the location and cost they were removed at. Counts that changed since are added to, never overwritten. Each restore is logged in Inventory History and can't be applied twice.</p>
</div>
</x-filament-panels::page>
