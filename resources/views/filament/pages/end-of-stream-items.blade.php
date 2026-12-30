@php
    $summary = $this->summary;
    $lines = $this->lineItems;
    $whatnot = $this->whatnotReference;
    $reportBlocked = $this->reportBlockedReason();
    $reportEntry = $this->logEntry();
    $reportEditBlocked = $this->reportEditBlockedReason();
    $reportSubmitted = $reportEntry?->isSubmitted() && $reportEntry?->status !== 'changes_requested';
    $dispositions = \App\Models\StreamerLogItem::DISPOSITIONS;
    $isAdminViewer = auth()->user()?->isAdmin() || auth()->user()?->isOwner();
@endphp

<x-filament-panels::page>
    {{-- A scan anywhere on this page goes into the report. The camera reports
         through a window event carrying only the code; the page resolves it
         to an item, checks it is one this report may draw on, and stages it. --}}
    <div x-data x-on:barcode-scanned.window="$wire.scanIntoPicker($event.detail.value)"></div>

    @if (! $this->show)
        <div class="vxw" style="width:100%;max-width:none" data-vx-show-picker>
            <section class="vxw-card">
                <div class="vxw-card-body">
                    <div class="vxw-eyebrow">Log a show</div>
                    <h2 class="vxw-h1">Choose a show to log</h2>
                    <p class="vxw-sub">{{ $this->showPickerTab === 'upcoming' ? 'You can start a report before the show begins.' : ($this->showPickerTab === 'all' ? 'Select a show to start or continue its report.' : 'Select a past show to start or continue its report.') }}</p>
                    <div class="flex flex-wrap items-center gap-2 mt-3">
                        @foreach(['past'=>'Past shows','upcoming'=>'Upcoming','all'=>'All shows'] as $key=>$label)
                            <button type="button" wire:click="$set('showPickerTab','{{ $key }}')" @class(['vxw-btn','vxw-btn--primary'=>$this->showPickerTab===$key]) aria-pressed="{{ $this->showPickerTab===$key?'true':'false' }}">{{ $label }}</button>
                        @endforeach
                        <input type="search" wire:model.live.debounce.300ms="showPickerSearch" class="vxw-input" style="max-width:320px" placeholder="Search shows" aria-label="Search shows">
                    </div>
                </div>
            </section>

            <div class="vxw-tiles">
                @forelse ($this->shows as $show)
                    <button type="button" wire:key="pick-show-{{ $show->id }}" wire:click="selectShow('{{ $show->id }}')" wire:loading.attr="disabled" wire:target="selectShow" class="vxw-tile">
                        <span class="vxw-tile-title">{{ $show->title }}</span>
                        <span class="vxw-row-line">
                            <span>{{ $show->show_date?->format('D, M j') ?? '—' }}</span>
                            @if($show->start_time)<span>{{ $show->start_time->format('g:i A') }}</span>@endif
                            @if($show->units_sold !== null)<span>{{ number_format($show->units_sold) }} Whatnot orders</span>@endif
                        </span>
                        <span class="vxw-tile-foot">
                            <span class="vxw-link text-[13px]">{{ $show->streamerLogEntry?->submitted_at ? 'View report' : ($show->streamerLogEntry?->draft_saved_at ? 'Continue report' : 'Start report') }}</span>
                            <x-filament::icon icon="heroicon-m-arrow-right" class="h-4 w-4 text-[var(--vxw-faint)]" />
                        </span>
                    </button>
                @empty
                    <div class="vxw-card col-span-full">
                        <div class="vxw-empty">
                            <x-filament::icon icon="heroicon-o-check-circle" />
                            <div class="vxw-empty-title">Nothing to log right now</div>
                            <div class="vxw-empty-text">No matching shows. Try another tab or search.</div>
                        </div>
                    </div>
                @endforelse
            </div>
            @if($this->shows->count() >= $this->showPickerLimit && $this->showPickerLimit < 300)<button type="button" class="vxw-btn" wire:click="loadMoreShows">Load more shows</button>@endif
        </div>
    @else
        <div class="vxw" data-vx-eos-report>
            @php
                // Reuse payroll's show formula; previewing never creates a payout.
                $shareStreamer = $isAdminViewer ? $reportEntry?->streamer : auth()->user()?->streamer;
                $shareEligible = !$reportBlocked && $shareStreamer
                    && in_array($shareStreamer->payout_type, ['profit_share', 'hybrid'], true)
                    && $this->show->streamers->contains('id', $shareStreamer->id);
                $shareRevenue = \App\Support\ProfitShareFormula::earningsForShow($this->show);
                $shareEstimate = null;
                $shareWorking = null;
                $sharePending = false;
                $sharePrimary = true;
                if ($shareEligible) {
                    $participants = $this->show->streamers;
                    $hasPrimary = $participants->contains(fn ($s) => (bool) ($s->pivot->is_primary ?? false));
                    $participant = $participants->firstWhere('id', $shareStreamer->id);
                    $sharePrimary = $participants->count() <= 1 || ($hasPrimary
                        ? (bool) ($participant->pivot->is_primary ?? false)
                        : $participants->first()?->id === $shareStreamer->id);
                    $sharePending = $shareRevenue === null
                        || ($lines->isEmpty() && ! $reportSubmitted)
                        || $lines->contains(fn ($line) => $line->unit_cost === null)
                        || (\App\Support\ProfitShareFormula::ratePerHour() !== null && $this->hoursStreamed === '')
                        ;
                    if (!$sharePending) {
                        $shareWorking = \App\Support\ProfitShareFormula::forShow(
                            grossRevenue: (float) $shareRevenue,
                            productCost: (float) $summary['productCost'],
                            hours: round(min(24, max(0, (float) $this->hoursStreamed)), 2),
                            shipments: (float) ($this->shipments !== '' ? $this->shipments : ($whatnot['shipments'] ?? 0)),
                            percentage: (float) ($shareStreamer->payout_percentage ?? 0),
                        );
                        $shareEstimate = $sharePrimary ? $shareWorking['earnings'] : 0.0;
                    }
                }
            @endphp
            {{-- Show header + Whatnot reference numbers --}}
            <section class="vxw-card">
                <div class="vxw-card-body">
                    <div class="vxw-hero">
                        <div>
                            <div class="vxw-eyebrow">
                                {{ $this->show->show_date?->format('D, M j, Y') }}
                                @if($this->show->start_time) · {{ $this->show->start_time->format('g:i A') }} @endif
                                @if($this->show->channel) · {{ $this->show->channel->name }} @endif
                            </div>
                            <h2 class="vxw-h1">{{ $this->show->title }}</h2>
                        </div>
                        <div class="vxw-hero-actions" style="width:auto">
                            <span class="vxw-meta inline-flex items-center gap-1.5" aria-live="polite">
                                <span wire:dirty class="vx-eos-unsaved inline-flex items-center gap-1.5 vxw-tone-warn"><span class="vxw-spin" aria-hidden="true"></span>Saving…</span>
                                <span wire:loading.remove>
                                    @if($this->lastSavedAt)
                                        <x-filament::icon icon="heroicon-m-check" class="inline h-3.5 w-3.5 vxw-tone-ok" /> Saved {{ \Illuminate\Support\Carbon::parse($this->lastSavedAt)->diffForHumans() }}
                                    @else
                                        Autosave on
                                    @endif
                                </span>
                            </span>
                            <button type="button" wire:click="selectShow('')" class="vxw-btn vxw-btn--sm">Change show</button>
                        </div>
                    </div>
                </div>

                {{-- No order count. It is Whatnot's tally of transactions, and
                     nothing on this page is reconciled against it — the report
                     records what physically left the shelf, giveaways and
                     promos included, which Whatnot has no order for. Showing
                     it invited a comparison that was never meant to balance. --}}
                <div class="vxw-stats">
                    @foreach ([
                        ['Sales', $whatnot['sales'] !== null ? '$'.number_format((float)$whatnot['sales'], 2) : '—'],
                        ['Earnings', $whatnot['earnings'] !== null ? '$'.number_format((float)$whatnot['earnings'], 2) : '—'],
                        ['Buyers', $whatnot['buyers'] !== null ? number_format($whatnot['buyers']) : '—'],
                        ['Giveaways', $whatnot['giveaways'] !== null ? number_format($whatnot['giveaways']) : '—'],
                        ['Shipments', number_format($whatnot['shipments'] ?? 0)],
                    ] as [$label, $value])
                        <div class="vxw-stat" title="From Whatnot, for reference. Items you log don't have to match Whatnot orders one-for-one.">
                            <div class="vxw-stat-label">{{ $label }}</div>
                            <div class="vxw-stat-value" style="font-size:17px">{{ $value }}</div>
                        </div>
                    @endforeach
                    @if ($shareEligible)
                        <div class="vxw-stat vx-eos-share" aria-live="polite" aria-atomic="true" title="{{ $sharePending ? 'Fill in hours, shipments and item costs to see your estimate.' : 'Updates as you fill out this report. Subject to admin review.' }}">
                            <div class="vxw-stat-label">Est. profit share</div>
                            <div class="vxw-stat-value" style="font-size:17px">{{ $sharePending ? 'Pending' : '$' . number_format($shareEstimate, 2) }}</div>
                        </div>
                    @endif
                </div>
            </section>


            @if (! $reportBlocked && $this->show && ! \App\Support\ShowReportingGoLive::covers($this->show->show_date))
                <div class="vxw-alert vxw-alert--info">
                    <x-filament::icon icon="heroicon-o-clock" />
                    <div>
                        <div class="font-semibold">Previous show</div>
                        <div class="mt-0.5">This show is from before show reports started, so nothing is waiting on it. You can still log items here if you'd like to try it out.</div>
                    </div>
                </div>
            @endif

            @if ($reportBlocked)
                <div class="vxw-alert vxw-alert--warn" role="alert">
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                    <div>
                        <div class="font-semibold">This report cannot be started yet</div>
                        <div class="mt-0.5">{{ $reportBlocked }}</div>
                        @if($isAdminViewer)
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <a class="vxw-btn vxw-btn--sm" href="{{ \App\Filament\Resources\ShowResource::getUrl('view', ['record' => $this->show]) }}">Open show</a>
                                <span class="vxw-meta">Assign someone there, or use <strong>Detect Streamers</strong> on the Shows list.</span>
                            </div>
                        @endif
                    </div>
                </div>
            @else
                @if($reportEditBlocked)
                    <div class="vxw-alert vxw-alert--warn" role="status">
                        <x-filament::icon icon="heroicon-o-lock-closed" />
                        <div>
                            <div class="font-semibold">Report is read-only</div>
                            <p class="mt-1">{{ $reportEditBlocked }}</p>
                            @if($this->canReopenItemReport())
                                <button type="button" class="vxw-btn vxw-btn--primary mt-3" wire:click="reopenItemReport" wire:confirm="Reopen this filed report for editing? Stock stays posted until you make a change. Review and resubmit the revised report when finished." wire:loading.attr="disabled" wire:target="reopenItemReport">Reopen for Editing</button>
                            @endif
                        </div>
                    </div>
                @endif
                <fieldset class="m-0 min-w-0 w-full border-0 p-0" @disabled($reportEditBlocked !== null)>
                <div class="vxw-split">
                    <main class="grid gap-4">
                        {{-- One page, no steps: time & shipments first (the part that matters), items optional, then notes and Submit. --}}
                            {{-- Hours Worked is what the person says they worked.
                                 The clock is shown beside it to compare, and the
                                 show's Whatnot length only as a reference: it is
                                 never filled in or paid. --}}
                            @php $clock = $this->clockRecord; @endphp
                            <section class="vxw-card">
                                <div class="vxw-card-head">
                                    <div>
                                        <h3 class="vxw-h2">{{ $isAdminViewer ? 'Time & shipments' : 'Your time' }}</h3>
                                    </div>
                                </div>
                                <div class="vxw-card-body grid gap-3 sm:grid-cols-2 {{ $isAdminViewer && $this->splitsShipments ? 'xl:grid-cols-4' : '' }}">
                                    <div class="vxw-field">
                                        <label class="vxw-label" for="eos-hours">Hours worked</label>
                                        <input id="eos-hours" data-vx-keypad="decimal" type="number" min="0" max="24" step="0.01" inputmode="decimal" wire:model.live.debounce.500ms="hoursStreamed" class="vxw-input vxw-num" placeholder="e.g. 3.5" />
                                        <div class="vxw-hint">
                                            @if ($clock['minutes'] > 0)
                                                Clocked for this show: <b>{{ \App\Models\TimeEntry::formatMinutes($clock['minutes']) }}</b> ({{ number_format($clock['minutes'] / 60, 2) }} hrs)
                                                @if ((string) round($clock['minutes'] / 60, 2) !== (string) $hoursStreamed)
                                                    · <button type="button" wire:click="useClockedHours" class="vxw-link">Use clocked time</button>
                                                @endif
                                            @elseif ($clock['open'])
                                                You're still clocked in for this show.
                                            @else
                                                No clock record for this show (<a class="vxw-link" href="{{ \App\Filament\Pages\Timekeeping::getUrl() }}">Timekeeping</a>). @if ($this->show?->show_duration) Whatnot says {{ number_format($this->show->show_duration / 60, 2) }} hrs. @endif
                                            @endif
                                        </div>
                                        @if ($hoursStreamed === '')<div class="vxw-hint" style="color:var(--vxw-warn, #b45309)">Without hours worked, no hourly pay is added for this show.</div>@endif
                                    </div>
                                    {{-- Streamers only give hours (and items). Shipments are counted from the
                                         show on their own; admins can correct them, and the envelope / package
                                         split, here when reviewing. --}}
                                    @if ($isAdminViewer)
                                    <label class="vxw-field">
                                        <span class="vxw-label">Shipments</span>
                                        <input type="number" min="0" step="1" inputmode="numeric" wire:model.live.debounce.500ms="shipments" data-vx-keypad="integer" class="vxw-input vxw-num" />
                                        <span class="vxw-hint">This show has {{ number_format($whatnot['shipments'] ?? 0) }} on record.</span>
                                    </label>
                                    @if ($this->splitsShipments)
                                        {{-- Envelopes and packages are paid at different rates. --}}
                                        <label class="vxw-field">
                                            <span class="vxw-label">Envelopes (PWE)</span>
                                            <input id="eos-pwe" data-vx-keypad="integer" type="number" min="0" step="1" inputmode="numeric" wire:model.live.debounce.500ms="pweCount" class="vxw-input vxw-num" placeholder="0" />
                                            <span class="vxw-hint">Shipments sent in a plain white envelope.</span>
                                        </label>
                                        <label class="vxw-field">
                                            <span class="vxw-label">Packages</span>
                                            <input id="eos-packages" data-vx-keypad="integer" type="number" min="0" step="1" inputmode="numeric" wire:model.live.debounce.500ms="labelCount" class="vxw-input vxw-num" placeholder="0" />
                                            <span class="vxw-hint">
                                                Shipments sent as a labelled package.
                                                @if ($pweCount === '' && $labelCount === '')
                                                    <span style="color:var(--vxw-warn, #b45309)">Leave both blank and every shipment is paid as a package.</span>
                                                @elseif ((int) $pweCount + (int) $labelCount !== (int) $shipments && $shipments !== '')
                                                    <span style="color:var(--vxw-warn, #b45309)">Envelopes + packages = {{ (int) $pweCount + (int) $labelCount }}, but shipments says {{ (int) $shipments }}.</span>
                                                @endif
                                            </span>
                                        </label>
                                    @endif
                                    @else
                                        <div class="vxw-field">
                                            <span class="vxw-label">Shipments</span>
                                            <div class="vxw-stat-value" style="font-size:17px;padding:6px 0">{{ number_format((int) ($this->shipments !== '' ? $this->shipments : ($whatnot['shipments'] ?? 0))) }}</div>
                                            <span class="vxw-hint">Counted from the show for you. Nothing to fill in.</span>
                                        </div>
                                    @endif
                                </div>
                            </section>



                            <section class="vxw-card">
                                <div class="vxw-card-head">
                                    <div>
                                        <h3 class="vxw-h2">What did you use? <span class="vxw-pill" style="font-size:11px;vertical-align:middle">Optional</span></h3>
                                        <p class="vxw-sub">Search or scan the items from this show. Change the type for giveaways or promos.</p>
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" class="vxw-btn vxw-btn--primary" wire:click="openBrowse" wire:loading.attr="disabled" wire:target="openBrowse">
                                            <x-filament::icon icon="heroicon-m-magnifying-glass" /> Add items
                                        </button>
                                        <button type="button" class="vxw-btn"
                                            x-on:click="window.dispatchEvent(new CustomEvent('open-camera-scanner', { detail: { title: 'Scan an item', helper: 'Adds it to this report' } }))">
                                            <x-filament::icon icon="heroicon-m-camera" /> Scan
                                        </button>
                                        <button type="button" class="vxw-btn vxw-btn--ghost" wire:click="toggleManualItem">
                                            <x-filament::icon icon="heroicon-m-plus" /> Unlisted item
                                        </button>
                                    </div>
                                </div>

                                @if ($this->showManualItemForm)
                                    <div class="vxw-card-body" style="background:var(--vxw-warn-soft);border-bottom:1px solid var(--vxw-border)">
                                        <div class="mb-3 flex items-start justify-between gap-3">
                                            <div>
                                                <div class="vxw-label">Add an item that isn't in inventory</div>
                                                <div class="vxw-hint">An admin will match it to a product later.</div>
                                            </div>
                                            <button type="button" class="vxw-iconbtn" wire:click="toggleManualItem" aria-label="Close"><x-filament::icon icon="heroicon-m-x-mark" /></button>
                                        </div>
                                        <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_100px_170px_auto] sm:items-end">
                                            <label class="vxw-field">
                                                <span class="vxw-label">Item name</span>
                                                <input wire:model="manualName" type="text" class="vxw-input" placeholder="e.g. Japanese Mystery Slab" />
                                            </label>
                                            <label class="vxw-field">
                                                <span class="vxw-label">Qty</span>
                                                <input wire:model="manualQuantity" data-vx-keypad="integer" min="1" type="number" inputmode="numeric" class="vxw-input" />
                                            </label>
                                            <label class="vxw-field">
                                                <span class="vxw-label">Type</span>
                                                <select wire:model="manualDisposition" class="vxw-select">
                                                    @foreach($dispositions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                                </select>
                                            </label>
                                            <button type="button" class="vxw-btn vxw-btn--primary" wire:click="addManualItemFromForm" wire:loading.attr="disabled" wire:target="addManualItemFromForm">Add</button>
                                        </div>
                                    </div>
                                @endif

                                <div class="vxw-card-head" style="border-bottom:0;padding-bottom:4px">
                                    <div class="vxw-meta"><strong class="text-[var(--vxw-text)]">{{ number_format($summary['units']) }}</strong> {{ \Illuminate\Support\Str::plural('unit', $summary['units']) }} on this report</div>
                                    @if($summary['unmatched'] > 0)
                                        <span class="vxw-pill vxw-pill--warn">{{ $summary['unmatched'] }} unmatched</span>
                                    @endif
                                </div>

                                @if ($lines->isEmpty())
                                    <div class="vxw-empty">
                                        <x-filament::icon icon="heroicon-o-archive-box" />
                                        <div class="vxw-empty-title">No items yet</div>
                                        <div class="vxw-empty-text">Tap <strong>Add items</strong> to pick from inventory, or scan a barcode.</div>
                                    </div>
                                @else
                                    <div x-data="{ itemTab: 'all' }" class="grid gap-2 px-[18px] pb-4 max-sm:px-[14px]">
                                        <div class="vxw-seg" role="group" aria-label="Filter report items">
                                            <button type="button" x-on:click="itemTab = 'all'" x-bind:aria-pressed="itemTab === 'all'">All ({{ $summary['units'] }})</button>
                                            <button type="button" x-on:click="itemTab = 'sold'" x-bind:aria-pressed="itemTab === 'sold'">Sold ({{ $summary['sold'] }})</button>
                                            <button type="button" x-on:click="itemTab = 'giveaway'" x-bind:aria-pressed="itemTab === 'giveaway'">Giveaways ({{ $summary['giveaway'] }})</button>
                                        </div>
                                        @foreach ($lines as $line)
                                            <article x-show="itemTab === 'all' || itemTab === @js($line->disposition ?? 'sold')" wire:key="show-line-{{ $line->id }}" class="rounded-[var(--vxw-radius-sm)] border border-[var(--vxw-border)] p-3">
                                                <div class="flex items-start justify-between gap-3">
                                                    <div class="min-w-0">
                                                        <div class="text-[14px] font-semibold leading-snug text-[var(--vxw-text)]">{{ $line->item_name }}</div>
                                                        @if($line->isMatched())
                                                            <div class="vxw-meta mt-0.5">SKU {{ $line->inventoryItem?->sku ?? '—' }}</div>
                                                        @else
                                                            <span class="vxw-pill vxw-pill--warn mt-1" style="height:20px;font-size:11px">Not in inventory</span>
                                                        @endif
                                                    </div>
                                                    <div class="flex items-center gap-1">
                                                        <div class="text-right">
                                                            <div class="vxw-fig-label">Line cost</div>
                                                            <div class="vxw-fig-value">${{ number_format($line->total_cost, 2) }}</div>
                                                        </div>
                                                        <button type="button" class="vxw-iconbtn vxw-iconbtn--danger" wire:click="removeLineItem({{ $line->id }})" wire:confirm="Remove this item from the show report?" aria-label="Remove {{ $line->item_name }}">
                                                            <x-filament::icon icon="heroicon-m-trash" />
                                                        </button>
                                                    </div>
                                                </div>

                                                <div class="mt-3 flex flex-wrap items-end gap-x-4 gap-y-3">
                                                    <div class="vxw-field">
                                                        <span class="vxw-hint">Quantity</span>
                                                        <div class="vxw-qty">
                                                            <button type="button" wire:click="setLineQuantity({{ $line->id }}, {{ max(1, $line->quantity - 1) }})" @disabled($line->quantity <= 1) aria-label="One fewer">−</button>
                                                            <input type="number" min="1" inputmode="numeric" value="{{ $line->quantity }}" wire:change="setLineQuantity({{ $line->id }}, $event.target.value)" data-vx-keypad="integer" aria-label="Quantity of {{ $line->item_name }}" />
                                                            <button type="button" wire:click="setLineQuantity({{ $line->id }}, {{ $line->quantity + 1 }})" aria-label="One more">+</button>
                                                        </div>
                                                    </div>
                                                    <div class="vxw-field">
                                                        <span class="vxw-hint">Type</span>
                                                        <div class="vxw-seg" role="group" aria-label="Type for {{ $line->item_name }}">
                                                            @foreach($dispositions as $value => $label)
                                                                <button type="button" aria-pressed="{{ ($line->disposition ?? 'sold') === $value ? 'true' : 'false' }}"
                                                                    @if(($line->disposition ?? 'sold') !== $value) wire:click="setLineDisposition({{ $line->id }}, '{{ $value }}')" @endif>{{ $value === 'promo' ? 'Promo' : $label }}</button>
                                                            @endforeach
                                                        </div>
                                                    </div>
                                                    <div class="vxw-field" style="width:130px">
                                                        <span class="vxw-hint">Unit cost</span>
                                                        <input type="number" min="0" step="0.01" inputmode="decimal" class="vxw-input vxw-num" style="min-height:38px"
                                                            value="{{ number_format($line->effectiveUnitCost(), 2, '.', '') }}"
                                                            wire:change="setLineCost({{ $line->id }}, $event.target.value)" data-vx-keypad="decimal" aria-label="Unit cost of {{ $line->item_name }}" />
                                                    </div>
                                                    <div class="pb-2 text-[12px]">
                                                        @if ($line->costIsFromInventory())
                                                            <span class="vxw-meta">{{ $line->isMatched() ? 'From inventory' : 'Type the cost' }}</span>
                                                        @else
                                                            <button type="button" wire:click="clearLineCost({{ $line->id }})" class="vxw-link">Use inventory cost</button>
                                                        @endif
                                                    </div>
                                                </div>
                                            </article>
                                        @endforeach
                                    </div>
                                @endif
                            </section>




                    </main>

                    <aside class="vxw-aside">
                        <div class="vxw-desktop-only grid">
                            @if($reportSubmitted)
                                <button type="button" class="vxw-btn vxw-btn--primary w-full justify-center" disabled>Report submitted</button>
                            @else
                                <button type="button" class="vxw-btn vxw-btn--primary w-full justify-center" style="min-height:46px" @if(\App\Support\EndOfStreamChecklist::requiredFor(auth()->user())) wire:click="openSubmissionChecklist" @else wire:click="submit" wire:confirm="Submit this show report?" @endif wire:loading.attr="disabled" wire:target="submit">
                                    <span wire:loading wire:target="submit" class="vxw-spin" aria-hidden="true"></span>
                                    Submit show report
                                </button>
                            @endif
                        </div>
                        <section class="vxw-card">
                            <div class="vxw-card-head"><h3 class="vxw-h2">Report summary</h3></div>
                            <div class="vxw-card-body" style="padding-block:6px 12px">
                                <dl class="vxw-dl">
                                    <div><dt>Sold</dt><dd>{{ $summary['sold'] }}</dd></div>
                                    <div><dt>Giveaways</dt><dd>{{ $summary['giveaway'] }}</dd></div>
                                    <div><dt>Promo</dt><dd>{{ $summary['promo'] }}</dd></div>
                                    <div><dt>Other</dt><dd>{{ $summary['other'] }}</dd></div>
                                    <div class="is-total"><dt>Total units</dt><dd>{{ $summary['units'] }}</dd></div>
                                    @if ($summary['units'] > 0)
                                        <div><dt>Inventory cost</dt><dd>${{ number_format($summary['productCost'], 2) }}</dd></div>
                                        <div><dt>Giveaway cost</dt><dd>${{ number_format($summary['giveawayCost'], 2) }}</dd></div>
                                    @endif

                                </dl>
                            </div>
                            <div class="vxw-card-foot" style="justify-content:flex-start">
                                @if($summary['items'] === 0)
                                    <span class="vxw-meta">Add show items to begin.</span>
                                @elseif($summary['unmatched'] > 0)
                                    <span class="vxw-meta vxw-tone-warn">{{ $summary['unmatched'] }} unlisted {{ \Illuminate\Support\Str::plural('item', $summary['unmatched']) }} will need admin matching.</span>
                                @else
                                    <span class="vxw-meta vxw-tone-ok">Everything is ready.</span>
                                @endif
                            </div>
                        </section>
                        @if ($shareEligible)
                            <section class="vxw-card vx-eos-share-detail">
                                <div class="vxw-card-head"><h3 class="vxw-h2">How your estimated share is calculated</h3></div>
                                <div class="vxw-card-body">
                                    @if ($shareWorking)
                                        <dl class="vxw-dl">
                                            <div><dt>Whatnot earnings</dt><dd>${{ number_format($shareWorking['gross_revenue'], 2) }}</dd></div>
                                            <div><dt>Product costs (excluding giveaways)</dt><dd>− ${{ number_format($shareWorking['product_cost'] - $summary['giveawayCost'], 2) }}</dd></div>
                                            <div><dt>Giveaway costs</dt><dd>− ${{ number_format($summary['giveawayCost'], 2) }}</dd></div>
                                            @if ($shareWorking['burden'] > 0)
                                                <div><dt>Operating costs</dt><dd>− ${{ number_format($shareWorking['burden'], 2) }}</dd></div>
                                            @endif
                                            <div><dt>Profit eligible for share</dt><dd>${{ number_format($shareWorking['net_revenue'], 2) }}</dd></div>
                                            <div><dt>Profit share percentage</dt><dd>{{ number_format($shareWorking['percentage'], 2) }}%</dd></div>
                                            <div class="is-total"><dt>Estimated profit share</dt><dd>${{ number_format($shareEstimate, 2) }}</dd></div>
                                        </dl>
                                    @else
                                        <p class="vxw-meta">Waiting for earnings or report details before an estimate can be calculated.</p>
                                    @endif
                                    @if (! $sharePrimary)<p class="vxw-meta">This show's profit share goes to the primary streamer. Collaboration splits are handled separately.</p>@endif
                                    <p class="vxw-meta mt-2">This is the live profit-share estimate, not total pay or a finalized pay-run amount.</p>
                                </div>
                            </section>
                        @endif
                            <section class="vxw-card">
                                <div class="vxw-card-head">
                                    <div>
                                        <h3 class="vxw-h2">Show notes <span class="vxw-meta font-normal">(optional)</span></h3>
                                        
                                    </div>
                                </div>
                                <div class="vxw-card-body">
                                    <label class="sr-only" for="eos-notes">Show notes</label>
                                    <textarea id="eos-notes" rows="3" wire:model.live.debounce.700ms="logNotes" class="vxw-textarea" placeholder="Inventory issues, unusual giveaways, an item not in the catalog…"></textarea>
                                </div>
                            </section>
                            @php
                                $preview = $this->deductionPreview;
                            @endphp
                            <section class="vxw-card">
                                <div class="vxw-card-head">
                                    <div>
                                        <h3 class="vxw-h2">Before you submit</h3>
                                        <p class="vxw-sub">{{ $summary['units'] > 0 ? 'What this report takes from inventory, and anything fulfillment should know.' : 'Anything fulfillment should know. No items logged — that is fine, they are optional.' }}</p>
                                    </div>
                                    @if($reportSubmitted)<span class="vxw-pill vxw-pill--ok vxw-pill--dot">Submitted</span>@endif
                                </div>
                                <div class="vxw-card-body grid gap-4" style="border-top:1px solid var(--vxw-border)">
                                    @if ($summary['units'] <= 0)
                                    @elseif (! empty($preview))
                                        <div class="vxw-alert vxw-alert--warn">
                                            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                                            <div>
                                                <div class="font-semibold">Inventory exceptions</div>
                                                <ul class="vxw-issues mt-1.5">@foreach ($preview as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                                                <div class="vxw-hint mt-2">You can still submit — an admin will reconcile these.</div>
                                            </div>
                                        </div>
                                    @else
                                        <div class="vxw-alert vxw-alert--ok">
                                            <x-filament::icon icon="heroicon-o-check-circle" />
                                            <div>All matched items have enough stock.</div>
                                        </div>
                                    @endif

                                    {{-- Asked here, at the end, because this is the last
                                         moment the person who ran the show is still
                                         thinking about it — and hours before anybody
                                         opens the shipment list. --}}
                                    <div class="grid gap-3 rounded-[var(--vxw-radius-sm)] border border-[var(--vxw-border)] p-3">
                                        <label class="vxw-check">
                                            <input type="checkbox" wire:model.live="isSlowPack">
                                            <span>
                                                <span class="vxw-label block">Flag this show as slow to pack</span>
                                                <span class="vxw-hint block">Big boxes, awkward shapes, or lots of small orders. Fulfillment sees this on the shipment list.</span>
                                            </span>
                                        </label>
                                        <label class="sr-only" for="eos-fulfillment-notes">Notes for fulfillment</label>
                                        <textarea id="eos-fulfillment-notes" wire:model.blur="fulfillmentNotes" rows="2" class="vxw-textarea" style="min-height:64px" placeholder="Anything fulfillment should know before they start — optional"></textarea>
                                    </div>
                                </div>
                            </section>
                        <div class="vxw-desktop-only grid gap-2">
                            @if($reportSubmitted)
                                <button type="button" class="vxw-btn vxw-btn--primary w-full justify-center" disabled>Report submitted</button>
                            @else
                                <button type="button" class="vxw-btn vxw-btn--primary w-full justify-center" style="min-height:46px" @if(\App\Support\EndOfStreamChecklist::requiredFor(auth()->user())) wire:click="openSubmissionChecklist" @else wire:click="submit" wire:confirm="Submit this show report?" @endif wire:loading.attr="disabled" wire:target="submit">Submit show report</button>
                            @endif
                        </div>
                    </aside>
                </div>

                {{-- Phone: primary action always within thumb reach --}}
                <div class="vxw-actionbar" data-vx-mobile-actions>
                    <button type="button" class="vxw-btn" wire:click="openBrowse">Add items</button>
                    @if($reportSubmitted)
                        <button type="button" class="vxw-btn vxw-btn--primary" disabled>Submitted</button>
                    @else
                        <button type="button" class="vxw-btn vxw-btn--primary" @if(\App\Support\EndOfStreamChecklist::requiredFor(auth()->user())) wire:click="openSubmissionChecklist" @else wire:click="submit" wire:confirm="Submit this show report?" @endif wire:loading.attr="disabled" wire:target="submit">Submit report</button>
                    @endif
                </div>
                </fieldset>
            @endif
        </div>

        @if($this->showInventoryPicker && ! $reportBlocked && ! $reportEditBlocked)
            @php
                $total = $this->inventoryTotal;
                $staged = $this->stagedSummary;
                $alreadyInReport = $lines->groupBy('inventory_item_id')->map(fn ($rows) => $rows->sum('quantity'));
            @endphp
            @teleport('body')
            <div class="vxw-sheet-wrap" role="dialog" aria-modal="true" aria-labelledby="eos-picker-title"
                x-data x-init="$nextTick(() => $el.querySelector('input[type=search]')?.focus())" @keydown.escape.window="$wire.closeBrowse()">
                <div class="vxw-sheet-backdrop" wire:click="closeBrowse"></div>
                <section class="vxw-sheet">
                    <div class="vxw-sheet-grab" aria-hidden="true"></div>
                    <div class="vxw-sheet-head">
                        <div>
                            <h3 id="eos-picker-title" class="vxw-h2">Add items</h3>
                            <p class="vxw-hint">Search or scan, then set how many were used.</p>
                        </div>
                        <button type="button" class="vxw-iconbtn" wire:click="closeBrowse" aria-label="Close"><x-filament::icon icon="heroicon-m-x-mark" /></button>
                    </div>
                    <div class="vxw-sheet-tools">
                        <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto_200px_auto] sm:items-center">
                            {{-- Barcode and UPC are searched too, so a scanner
                                 aimed at this box works without the camera. --}}
                            <div class="vxw-search">
                                <x-filament::icon icon="heroicon-m-magnifying-glass" />
                                <input type="search" wire:model.live.debounce.250ms="search" placeholder="Search name, SKU or barcode…" class="vxw-input" aria-label="Search inventory" />
                            </div>
                            <button type="button" class="vxw-btn"
                                x-on:click="window.dispatchEvent(new CustomEvent('open-camera-scanner', { detail: { title: 'Scan an item', helper: 'Adds it to this report' } }))">
                                <x-filament::icon icon="heroicon-m-camera" /> Scan
                            </button>
                            <select wire:model.live="pickerCategory" class="vxw-select" aria-label="Category">
                                <option value="">All categories</option>
                                @foreach($this->pickerCategories as $category)<option value="{{ $category }}">{{ $category }}</option>@endforeach
                            </select>
                            <label class="vxw-check items-center rounded-[var(--vxw-radius-sm)] border border-[var(--vxw-border-strong)] bg-[var(--vxw-surface)] px-3" style="min-height:40px">
                                <input type="checkbox" wire:model.live="pickerStagedOnly" />
                                <span class="whitespace-nowrap text-[13px] font-medium">Selected only</span>
                            </label>
                        </div>
                        {{--
                            Say how many matched, not just how many are drawn.
                            A silent cut reads as "we do not stock that" when it
                            means "narrow your search", and the two look
                            identical on screen.
                        --}}
                        <p class="vxw-meta" aria-live="polite">
                            <span wire:loading wire:target="search,pickerCategory,pickerStagedOnly" class="vxw-spin mr-1 inline-block align-[-2px]" aria-hidden="true"></span>
                            @if($total === 0)
                                Nothing matches.
                            @elseif($total > $this->inventory->count())
                                Showing {{ number_format($this->inventory->count()) }} of {{ number_format($total) }} — keep typing to narrow it down.
                            @else
                                {{ number_format($total) }} {{ \Illuminate\Support\Str::plural('item', $total) }}.
                            @endif
                        </p>
                    </div>

                    <div class="vxw-sheet-body">
                        <div class="vxw-tiles" style="grid-template-columns:repeat(auto-fill,minmax(220px,1fr))">
                            @forelse($this->inventory as $item)
                                @php $stagedQty = (int) ($this->stagedQuantities[$item->id] ?? 0); $giveawayQty = (int) ($this->stagedGiveaways[$item->id] ?? 0); @endphp
                                <article wire:key="pick-item-{{ $item->id }}" @class(['vxw-tile', 'is-selected' => $stagedQty + $giveawayQty > 0]) style="cursor:default;padding:12px">
                                    <div>
                                        <div class="vxw-tile-title" style="font-size:13.5px">{{ $item->name }}</div>
                                        <div class="vxw-meta mt-0.5">
                                            SKU {{ $item->sku ?? '—' }}
                                            @if(($alreadyInReport[$item->id] ?? 0) > 0)
                                                · <span class="vxw-tone-ok font-medium">{{ $alreadyInReport[$item->id] }} on report</span>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="vxw-tile-foot">
                                        <div>
                                            <div class="vxw-fig-label">On hand</div>
                                            <div class="vxw-fig-value">{{ number_format((float)($item->stock_sum_quantity ?? 0)) }}</div>
                                            <div class="vxw-fig-label mt-1">Avg cost</div>
                                            <div class="vxw-fig-value">{{ $item->costBasis() === null ? 'Unknown' : '$'.number_format($item->costBasis(), 2) }}</div>
                                        </div>
                                        <div class="grid gap-2">
                                            <label class="text-xs font-medium">Sold
                                                <input class="vxw-input w-full" type="number" min="0" inputmode="numeric" value="{{ $stagedQty }}" wire:change="setStagedQuantity({{ $item->id }}, $event.target.value)" aria-label="Sold quantity of {{ $item->name }}" />
                                            </label>
                                            <label class="text-xs font-medium">Giveaway
                                                <input class="vxw-input w-full" type="number" min="0" inputmode="numeric" value="{{ $giveawayQty }}" wire:change="setStagedGiveaway({{ $item->id }}, $event.target.value)" aria-label="Giveaway quantity of {{ $item->name }}" />
                                            </label>
                                        </div>
                                    </div>
                                </article>
                            @empty
                                <div class="vxw-empty col-span-full">
                                    <x-filament::icon icon="heroicon-o-magnifying-glass" />
                                    <div class="vxw-empty-text">{{ $this->pickerStagedOnly ? 'Nothing selected yet.' : 'No inventory matched this search.' }}</div>
                                </div>
                            @endforelse
                        </div>

                        @if($total > $this->inventory->count())
                            <div class="mt-3 text-center">
                                <button type="button" class="vxw-btn" wire:click="showMoreInventory" wire:loading.attr="disabled" wire:target="showMoreInventory">Show 60 more</button>
                            </div>
                        @endif
                    </div>

                    {{-- Running total, always visible while scrolling a long catalog. --}}
                    <div class="vxw-sheet-foot">
                        <div class="vxw-meta">
                            @if($staged['items'] === 0)
                                Nothing selected yet.
                            @else
                                <strong class="text-[var(--vxw-text)]">{{ $staged['items'] }}</strong> {{ \Illuminate\Support\Str::plural('item', $staged['items']) }} ·
                                <strong class="text-[var(--vxw-text)]">{{ number_format($staged['units']) }}</strong> {{ \Illuminate\Support\Str::plural('unit', $staged['units']) }}
                                @if($staged['cost'] > 0) · <strong class="text-[var(--vxw-text)]">${{ number_format($staged['cost'], 2) }}</strong> target total @endif
                            @endif
                        </div>
                        <div class="flex items-center gap-2 max-sm:w-full">
                            @if($staged['items'] > 0)
                                <button type="button" class="vxw-btn vxw-btn--ghost" wire:click="clearStaged">Clear</button>
                            @endif
                            <button type="button" class="vxw-btn vxw-btn--primary max-sm:flex-1" wire:click="addStagedItems" wire:loading.attr="disabled" wire:target="addStagedItems" @disabled($staged['items'] === 0)>
                                <span wire:loading wire:target="addStagedItems" class="vxw-spin" aria-hidden="true"></span>
                                @if($staged['items'] === 0)
                                    Add to report
                                @else
                                    Add {{ number_format($staged['units']) }} {{ \Illuminate\Support\Str::plural('unit', $staged['units']) }} to report
                                @endif
                            </button>
                        </div>
                    </div>
                </section>
            </div>
            @endteleport
        @endif

        <script>
            (() => {
                if (window.__vxEosUnloadGuardInstalled) return;
                window.__vxEosUnloadGuardInstalled = true;

                window.addEventListener('beforeunload', (event) => {
                    const marker = document.querySelector('.vx-eos-unsaved');
                    if (!marker || getComputedStyle(marker).display === 'none') return;
                    event.preventDefault();
                    event.returnValue = '';
                });
            })();
        </script>
    @endif
    @include('filament.pages.partials.end-of-stream-checklist', ['submitAction' => 'submit'])
</x-filament-panels::page>
