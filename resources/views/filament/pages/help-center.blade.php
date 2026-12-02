<x-filament-panels::page>
    <div class="space-y-5" x-data="{ query: '', matches(value) { return this.query.toLowerCase().trim().split(/\s+/).every(word => value.toLowerCase().includes(word)) }, fragments(value) { const words = this.query.trim().toLowerCase().split(/\s+/).filter(Boolean); const lower = value.toLowerCase(); if (!words.length) return [{ text: value, hit: false }]; const result = []; let cursor = 0; while (cursor < value.length) { let start = -1; let length = 0; for (const word of words) { const at = lower.indexOf(word, cursor); if (at !== -1 && (start === -1 || at < start || (at === start && word.length > length))) { start = at; length = word.length; } } if (start === -1) { result.push({ text: value.slice(cursor), hit: false }); break; } if (start > cursor) result.push({ text: value.slice(cursor, start), hit: false }); result.push({ text: value.slice(start, start + length), hit: true }); cursor = start + length; } return result; } }">
        <section class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
            <h2 class="text-xl font-bold">{{ auth()->user()?->isAdmin() || auth()->user()?->isOwner() ? 'Administrator manual' : 'Streamer manual' }}</h2>
            <p class="mt-2 text-sm text-gray-500">Search instructions, open a walkthrough, or read and download a PDF. The guides below follow your account's access.</p>
            <div class="mt-4">
                <label for="vx-help-search" class="block text-sm font-semibold">Search help guides</label>
                <input id="vx-help-search" type="search" x-model="query" placeholder="Search receiving, inventory, shows…" class="mt-2 w-full rounded-lg border-gray-300 bg-white text-sm dark:border-gray-600 dark:bg-gray-800" />
            </div>
        </section>
        @php
            $isAdmin = auth()->user()?->isAdmin() || auth()->user()?->isOwner();
            $setupGuides = collect($isAdmin ? ['guide.payroll', 'guide.estill', 'guide.inventory', 'guide.streamer', 'guide.shows'] : ['guide.shows'])
                ->mapWithKeys(fn ($key) => [$key => \App\Support\HelpTopics::get($key)])->filter();
        @endphp
        @php
            $articles = $setupGuides->all();
            $workspaceLinks = [];
            if ($isAdmin) {
                $articles += \App\Support\HelpContent::pages() + \App\Support\HelpTopics::fields();
                unset($articles['page.roles']);
            }
            if (!$isAdmin && (auth()->user()?->isStreamer() || auth()->user()?->streamer)) {
                $articles += array_intersect_key(\App\Support\HelpContent::pages(), array_flip(['page.my-dashboard','page.my-reports','page.end-of-stream','page.profile']));
            }
            foreach (\App\Support\HelpContent::pageMap() as $class => $topic) {
                $topic = is_array($topic) ? ($topic[$isAdmin ? 'admin' : 'streamer'] ?? null) : $topic;
                if (!$topic || isset($workspaceLinks[$topic]) || !isset($articles[$topic])) continue;
                try {
                    if (!is_subclass_of($class, \Filament\Pages\Page::class) && !is_subclass_of($class, \Filament\Resources\Resource::class)) continue;
                    if (!$class::canAccess() || \App\Support\NavVisibility::isHiddenForUser($class, auth()->user())) continue;
                    $workspaceLinks[$topic] = is_subclass_of($class, \Filament\Resources\Resource::class) ? $class::getUrl('index') : $class::getUrl(panel: 'admin');
                } catch (\Throwable) {
                    // Record-specific pages may require a record; do not generate broken links.
                }
            }
            if ($isAdmin) {
                $articles['troubleshoot.stock'] = ['title' => 'Stock quantity or average cost looks wrong', 'intro' => 'Investigate inventory discrepancies without changing purchase history.', 'steps' => ['Check the product and location, then compare physical stock with the recorded balance.', 'Review receiving history, movements and cost history before making an adjustment.', 'Escalate an unexplained difference rather than repeating receipts or transfers.'], 'related' => ['page.item','page.receiving','page.count','page.cost-history']];
                $articles['troubleshoot.sync'] = ['title' => 'Whatnot import failed or data is missing', 'intro' => 'Identify the affected channel and missing date range before retrying.', 'steps' => ['Check the import log and last successful synchronization.', 'Compare the same channel and dates in Whatnot and VortexOps.', 'Record the exact error and ask the administrator to resolve expired sessions or repeated failures.'], 'related' => ['page.scraper','page.ingestion-log','page.channels','page.ledger']];
                $articles['troubleshoot.report'] = ['title' => 'A show report needs corrections', 'intro' => 'Review missing or incorrect report information without altering finalized payroll.', 'steps' => ['Open the correct show report in the inbox.', 'Identify missing quantities, hours or notes and request changes with a reason.', 'Escalate corrections affecting finalized pay runs rather than resetting a report to force recalculation.'], 'related' => ['page.inbox','page.report','page.pay-runs']];
            }
            foreach (\App\Support\GuidedHelp::tours() as $id => $tour) {
                if (!$isAdmin && !in_array($id, ['my-shows', 'show-report'], true)) continue;
                $key = 'tour.'.$id;
                $articles[$key] = ['title' => $tour['title'], 'intro' => $tour['description'], 'sections' => array_map(fn ($step) => ['heading' => $step['title'], 'items' => [$step['body']]], $tour['steps'])];
                $workspaceLinks[$key] = $tour['url'];
            }
            $manualImages = [
                'page.my-dashboard' => ['streamer-home'],
                'tour.my-shows' => ['streamer-home'],
                'guide.inventory' => ['inventory-hub', 'items-list', 'pallets-list'],
                'page.inventory' => ['items-list', 'items-filters', 'item-actions'],
                'page.item' => ['item-view', 'item-stock', 'cost-adjustments'],
                'page.locations' => ['locations', 'location-create'],
                'page.receiving' => ['pallets-list', 'pallet-create', 'pallet-add-lines', 'pallet-receive'],
                'page.transfer' => ['transfer'],
                'page.scanner' => ['scanner-lookup', 'scanner-receive', 'scanner-addstock'],
                'page.import-sheet' => ['import-sheet', 'import-sheet-2', 'import-sheet-3'],
                'page.inventory-report' => ['inventory-report'],
                'page.receiving-history' => ['receiving-history'],
                'page.receiving-sessions' => ['receiving-sessions'],
                'page.receiving-analytics' => ['receiving-analytics'],
                'page.payroll' => ['ops-payroll-command-center'],
                'page.pay-runs' => ['ops-pay-run-workspace'],
                'page.new-pay-run' => ['pay-run-new'],
                'page.rates' => ['pay-team-rates', 'pay-run-types'],
                'page.shows' => ['ops-shows-command-center'],
                'page.show' => ['ops-show-workspace'],
                'page.inbox' => ['report-inbox'],
                'page.fulfillment' => ['ops-fulfillment-center', 'ops-packing-workstation'],
                'page.ledger' => ['rep-ledger'],
                'page.profit-loss' => ['rep-profit'],
                'page.reports' => ['rep-overview'],
                'page.show-shipments' => ['shipments'],
                'page.inventory-search' => ['inventory-search'],
                'page.inventory-health' => ['product-health'],
                'page.cost-history' => ['cost-adjustments'],
                'page.pallet-tracking' => ['pallet-status'],
                'page.stock-levels' => ['stock-levels'],
                'page.vendors' => ['vendors', 'vendor-create'],
                'page.barcodes' => ['barcode-printer'],
                'page.product-codes' => ['product-identities'],
                'page.quick-add' => ['quick-add-stock'],
                'page.reconciliation' => ['reconciliation'],
                'page.duplicates' => ['duplicate-detector'],
                'page.inventory-age' => ['inventory-age'],
                'page.inventory-analytics' => ['inventory-analytics'],
                'page.value-dashboard' => ['value-dashboard'],
                'page.product-insights' => ['product-insights'],
            ];
            $groups = [
                'Getting started' => ['page.admin-dashboard','page.my-dashboard','page.profile','guide.streamer','guide.shows'],
                'Inventory & receiving' => ['guide.inventory','page.inventory','page.item','page.locations','page.receiving','page.transfer','page.count','page.import-sheet','page.scanner','page.vendors','page.inventory-overview','page.inventory-catalog','page.inventory-search','page.inventory-activity','page.movements','page.stock-levels','page.inventory-health','page.inventory-age','page.inventory-report','page.inventory-analytics','page.stock-status','page.velocity','page.value-dashboard','page.product-insights','page.reconciliation','page.duplicates','page.barcodes','page.product-codes','page.quick-add','page.container-scan','page.importer','page.receiving-history','page.pallet-tracking','page.receiving-sessions','page.archived-pallets','page.cost-history','page.receiving-analytics','tour.inventory'],
                'Shows & Whatnot' => ['page.shows','page.show','page.inbox','page.my-reports','page.report','page.end-of-stream','page.shows-overview','page.show-pipeline','page.show-shipments','page.show-audit','page.show-formats','page.no-shows','page.sheet-check','page.scraper','page.ingestion-log','page.channels','tour.my-shows','tour.show-report'],
                'Payroll & timekeeping' => ['guide.payroll','guide.estill','page.payroll','page.pay-runs','page.pay-run','page.new-pay-run','page.rates','page.simulator','page.time','page.timekeeping','page.payouts','page.loans','page.surcharges','page.backfill','page.deductions','tour.payroll'],
                'Fulfillment' => ['page.fulfillment','page.missing-items','tour.fulfillment'],
                'Reports & finance' => ['page.profit-loss','page.reports','page.whatnot-losses','page.whatnot-performance','page.streamer-analytics','page.statement','page.packet','page.ledger'],
                'Troubleshooting' => ['troubleshoot.stock','troubleshoot.sync','troubleshoot.report'],
                'Field & action reference' => array_keys(\App\Support\HelpTopics::fields()),
                'Administration' => ['page.businesses','page.streamers','page.users','page.notifications','page.settings','page.navigation','page.my-notifications','page.activity-log','page.email-log','page.feedback','page.system-health','page.flags','tour.users'],
            ];
            if (!$isAdmin) {
                $groups = [
                    'Getting started' => ['page.my-dashboard','page.profile','tour.my-shows'],
                    'Show reports' => ['page.my-reports','page.end-of-stream','tour.show-report','guide.shows'],
                ];
            }
            $groups['Other topics'] = array_diff(array_keys($articles), array_merge(...array_values($groups)));
            $groups = array_filter(array_map(fn ($keys) => array_values(array_intersect($keys, array_keys($articles))), $groups));
            $ordered = array_merge(...array_values($groups));
            $initial = request()->query('article');
            $articleUnavailable = $initial !== null && (!is_string($initial) || !isset($articles[$initial]));
            $selected = !$articleUnavailable && is_string($initial) ? $initial : ($ordered[0] ?? null);
        @endphp
        @if($articleUnavailable)
            <p role="status" class="rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">That article is not available in your manual. Choose a topic from the contents below.</p>
        @endif
        <style>
            @@media (min-width: 768px) {
                #vx-manual-contents { resize: horizontal; min-width: 12rem; max-width: 65%; }
            }
            @@media print {
                body * { visibility: hidden !important; }
                #vx-manual article[data-print-active="yes"], #vx-manual article[data-print-active="yes"] * { visibility: visible !important; }
                #vx-manual article[data-print-active="yes"] { position: absolute; inset: 0 auto auto 0; width: 100%; max-width: none; color: #111; background: white; }
                #vx-manual [x-ref="reader"], #vx-manual { overflow: visible !important; max-height: none !important; }
                #vx-manual figure { break-inside: avoid; }
            }
        </style>
        <section wire:ignore id="vx-manual" aria-label="VortexOps manual" @popstate.window="const key = new URL(window.location.href).searchParams.get('article'); active = order.includes(key) ? key : order[0]; $refs.reader.scrollTop = 0" x-data="{ active: @js($selected), order: @js($ordered), sidebar: true, printArticle() { window.print(); }, choose(key) { if (!this.order.includes(key) || this.active === key) return; this.active = key; const url = new URL(window.location.href); url.searchParams.set('article', key); history.pushState(history.state, '', url); this.$nextTick(() => { this.$refs.reader.scrollTop = 0; this.$refs.reader.focus(); }); } }" class="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 p-3 dark:border-gray-700">
                <button type="button" @click="sidebar = !sidebar" :aria-expanded="sidebar.toString()" aria-controls="vx-manual-contents" class="rounded-lg border px-3 py-2 text-sm font-semibold">Contents</button>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="printArticle()" class="rounded-lg border px-3 py-2 text-sm">Print article</button>
                    <button type="button" @click="query = ''; $nextTick(() => document.getElementById('vx-help-search').focus())" class="rounded-lg border px-3 py-2 text-sm">Search</button>
                    <button type="button" @click="choose(order[order.indexOf(active)-1])" :disabled="order.indexOf(active) <= 0" class="rounded-lg border px-3 py-2 text-sm disabled:opacity-40">Previous</button>
                    <button type="button" @click="choose(order[order.indexOf(active)+1])" :disabled="order.indexOf(active) >= order.length-1" class="rounded-lg border px-3 py-2 text-sm disabled:opacity-40">Next</button>
                </div>
            </div>
            <div class="flex flex-col md:flex-row">
                <nav x-ref="contents" id="vx-manual-contents" x-show="sidebar" aria-label="Manual contents" class="max-h-72 overflow-y-auto border-b border-gray-200 p-3 dark:border-gray-700 md:max-h-none md:w-72 md:shrink-0 md:border-b-0 md:border-r" style="max-height:75vh">
                    <p class="px-2 pb-2 text-xs font-semibold uppercase tracking-wide text-gray-500" x-text="query.trim() ? 'Search results' : 'Table of contents'"></p>
                    <p role="status" x-show="query.trim() && !Array.from($refs.contents.querySelectorAll('button[data-search]')).some(el => matches(el.dataset.search))" x-cloak class="px-2 py-3 text-sm text-gray-500">No matching articles. Try another search term.</p>
                    @foreach($groups as $group => $keys)
                        <details open x-effect="if (query.trim()) $el.open = true" x-show="Array.from($el.querySelectorAll('[data-search]')).some(el => matches(el.dataset.search))" class="mb-2">
                            <summary class="cursor-pointer rounded-md px-2 py-2 text-sm font-bold">{{ $group }}</summary>
                            @foreach($keys as $key)
                                <button type="button" x-show="matches($el.dataset.search)" data-search="{{ json_encode($articles[$key]) }}" @click="choose(@js($key))" :aria-current="active === @js($key) ? 'page' : null" :class="active === @js($key) ? 'bg-primary-50 text-primary-700 dark:bg-primary-900 dark:text-primary-200 font-semibold' : 'hover:bg-gray-100 dark:hover:bg-gray-800'" class="block w-full rounded-md px-3 py-2 text-left text-sm"><span class="sr-only">{{ $articles[$key]['title'] }}</span><span aria-hidden="true"><template x-for="(part, index) in fragments(@js($articles[$key]['title']))" :key="index"><span x-text="part.text" :class="part.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></span></button>
                            @endforeach
                        </details>
                    @endforeach
                </nav>
                <div x-ref="reader" tabindex="-1" class="min-w-0 flex-1 overflow-y-auto p-5 sm:p-8" style="min-height:28rem;max-height:75vh">
                    @foreach($groups as $group => $keys)
                        @foreach($keys as $key)
                            @php($article = $articles[$key])
                            <article :data-print-active="active === @js($key) ? 'yes' : 'no'" x-show="active === @js($key)" x-cloak class="mx-auto max-w-4xl space-y-5">
                                <p class="text-xs font-semibold text-gray-500">Manual / {{ $group }}</p>
                                <h2 class="text-2xl font-bold sm:text-3xl"><span class="sr-only">{{ $article['title'] }}</span><span aria-hidden="true"><template x-for="(part, index) in fragments(@js($article['title']))" :key="index"><span x-text="part.text" :class="part.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></span></h2>
                                <p class="text-base leading-relaxed"><template x-for="(part, index) in fragments(@js($article['intro'] ?? ''))" :key="index"><span x-text="part.text" :class="part.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></p>
                                @if(isset($workspaceLinks[$key]))
                                    <a href="{{ $workspaceLinks[$key] }}" class="inline-block rounded-lg border border-primary-500 px-4 py-2 text-sm font-semibold text-primary-600 dark:text-primary-300">Open workspace</a>
                                @endif
                                @if(!empty($article['steps']))
                                    <section><h3 class="mb-3 text-lg font-bold">How to use it</h3><ol class="list-decimal space-y-3 pl-6">@foreach($article['steps'] as $step)<li><template x-for="(fragment, index) in fragments(@js($step))" :key="index"><span x-text="fragment.text" :class="fragment.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></li>@endforeach</ol></section>
                                @endif
                                @foreach($article['sections'] ?? [] as $part)
                                    <section><h3 class="mb-3 text-lg font-bold">{{ $part['heading'] }}</h3><ul class="list-disc space-y-2 pl-6">@foreach($part['items'] as $item)<li><template x-for="(fragment, index) in fragments(@js($item))" :key="index"><span x-text="fragment.text" :class="fragment.hit ? 'bg-amber-200 text-gray-900 rounded-sm' : ''"></span></template></li>@endforeach</ul></section>
                                @endforeach
                                @if(($isAdmin || in_array($key, ['page.my-dashboard', 'tour.my-shows'], true)) && !empty($manualImages[$key]))
                                    <section>
                                        <h3 class="mb-3 text-lg font-bold">Screen reference</h3>
                                        <p class="mb-3 text-sm text-gray-500">Existing VortexOps guide screenshots. Controls may look slightly different after updates. Select an image to open it at full size.</p>
                                        @foreach($manualImages[$key] as $image)
                                            @if(is_file(public_path('guide/manual/'.$image.'.png')))
                                                <figure class="mb-5 overflow-hidden rounded-xl border border-gray-200 dark:border-gray-700">
                                                    <a href="{{ asset('guide/manual/'.$image.'.png') }}" target="_blank" rel="noopener">
                                                        <img loading="lazy" class="h-auto w-full" src="{{ asset('guide/manual/'.$image.'.png') }}" alt="{{ ucfirst(str_replace('-', ' ', $image)) }} — VortexOps screen reference">
                                                    </a>
                                                    <figcaption class="border-t px-3 py-2 text-sm text-gray-500">{{ ucfirst(str_replace('-', ' ', $image)) }} (reference {{ $loop->iteration }})</figcaption>
                                                </figure>
                                            @endif
                                        @endforeach
                                    </section>
                                @endif
                                @if(!empty($article['tips']))
                                    <section class="rounded-xl border border-gray-200 p-4 dark:border-gray-700"><h3 class="mb-2 font-bold">Things to know</h3><ul class="list-disc space-y-2 pl-6">@foreach($article['tips'] as $tip)<li>{{ $tip }}</li>@endforeach</ul></section>
                                @endif
                                @if(!empty($article['related']))
                                    <section><h3 class="mb-2 font-bold">Related topics</h3><div class="flex flex-wrap gap-2">@foreach($article['related'] as $related) @if(isset($articles[$related]))<button type="button" @click="choose(@js($related))" class="rounded-lg border px-3 py-2 text-sm text-primary-600 underline">{{ $articles[$related]['title'] }}</button>@endif @endforeach</div></section>
                                @endif
                            </article>
                        @endforeach
                    @endforeach
                </div>
            </div>
        </section>
        <section aria-labelledby="pdf-guides-heading">
            <h2 id="pdf-guides-heading" class="mb-3 text-lg font-bold">PDF guides</h2>
            <div class="grid gap-4 md:grid-cols-3">
                @forelse($documents as $id => $doc)
                    <article x-show="matches($el.dataset.search)" data-search="{{ $doc['title'] }} {{ $doc['description'] }}" class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
                        <div class="flex items-center gap-3"><x-heroicon-o-document-text class="h-6 w-6 shrink-0 text-primary-500"/><h3 class="font-bold">{{ $doc['title'] }}</h3></div>
                        <p class="mt-3 text-sm text-gray-500">{{ $doc['description'] }}</p>
                        <div class="mt-4 flex flex-wrap gap-2">
                            <x-filament::button type="button" wire:click="selectGuide('{{ $id }}')" wire:loading.attr="disabled" wire:target="selectGuide" icon="heroicon-o-book-open">Read here</x-filament::button>
                            <x-filament::button color="gray" tag="a" :href="route('admin.guides.show', ['guide'=>$id,'download'=>1])">Download</x-filament::button>
                        </div>
                    </article>
                @empty
                    <p class="text-sm text-gray-500">A dedicated PDF for your role has not been added yet. Ask an admin for the guide you need.</p>
                @endforelse
            </div>
        </section>
        @if($selectedDocument)
        <div wire:key="guide-reader-{{ $selectedGuide }}" x-data="{ view: 'flip' }" x-trap.noscroll="true" x-on:keydown.escape="$wire.closeReader()"
            class="vx-guide-overlay fixed inset-0 flex flex-col" style="z-index:100;background:radial-gradient(ellipse at top,#2a1b4d 0%,#120c26 70%)" role="dialog" aria-modal="true" aria-label="{{ $selectedDocument['title'] }}">
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-white sm:px-6">
                <div class="min-w-0">
                    <h2 class="truncate text-base font-bold">{{ $selectedDocument['title'] }}</h2>
                    <p class="mt-0.5 hidden text-xs text-violet-200 sm:block" x-text="view === 'flip' ? 'Drag a page corner, use the arrows, or press ← → to turn pages. + / − zooms. Esc closes.' : 'Use the PDF toolbar to change pages or zoom. Esc closes.'"></p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm font-semibold">
                    <div class="inline-flex rounded-lg border border-white/25 p-0.5" role="group" aria-label="Reader view">
                        <button type="button" class="min-h-9 rounded-md px-3" :class="view === 'flip' ? 'bg-white text-violet-800' : 'text-white'" :aria-pressed="(view === 'flip').toString()" @click="view = 'flip'">Flip book</button>
                        <button type="button" class="min-h-9 rounded-md px-3" :class="view === 'pdf' ? 'bg-white text-violet-800' : 'text-white'" :aria-pressed="(view === 'pdf').toString()" @click="view = 'pdf'">Plain PDF</button>
                    </div>
                    <a href="{{ route('admin.guides.show',$selectedGuide) }}" target="_blank" rel="noopener" class="vx-guide-open inline-flex min-h-10 items-center rounded-lg px-3 hover:bg-white/10">Open in browser</a>
                    <a href="{{ route('admin.guides.show',['guide'=>$selectedGuide,'download'=>1]) }}" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg px-3 hover:bg-white/10"><x-heroicon-o-arrow-down-tray class="h-4 w-4"/>Download</a>
                    <button type="button" wire:click="closeReader" class="inline-flex min-h-10 min-w-10 items-center justify-center rounded-lg bg-white/10 hover:bg-white/20" aria-label="Close guide"><x-heroicon-o-x-mark class="h-5 w-5"/></button>
                </div>
            </div>
            <div x-show="view === 'flip'" wire:ignore class="flex min-h-0 flex-1 flex-col">
                <div data-vx-flipbook data-src="{{ route('admin.guides.show',$selectedGuide) }}" data-title="{{ $selectedDocument['title'] }}" class="vx-flipbook flex-1" tabindex="0" aria-label="{{ $selectedDocument['title'] }} flip book">
                    <p class="vx-flipbook-status" data-status role="status">Opening guide…</p>
                    {{-- Pages scroll here; the controls below stay put instead of covering them. --}}
                    <div class="vx-flipbook-scroll" data-scroll><div class="vx-flipbook-stage"><div data-book></div></div></div>
                    <div class="vx-flipbook-controls" data-controls hidden>
                        <button type="button" data-prev aria-label="Previous page">‹ Prev</button>
                        <span data-page aria-live="polite"></span>
                        <button type="button" data-next aria-label="Next page">Next ›</button>
                        <span class="vx-flipbook-zoom" role="group" aria-label="Zoom">
                            <button type="button" data-zoom-out aria-label="Zoom out" title="Zoom out (−)">−</button>
                            <span data-zoom aria-live="polite">Fit width</span>
                            <button type="button" data-zoom-in aria-label="Zoom in" title="Zoom in (+)">+</button>
                        </span>
                        <button type="button" data-fullscreen>Full screen</button>
                    </div>
                </div>
            </div>
            <template x-if="view === 'pdf'">
                <iframe src="{{ route('admin.guides.show',$selectedGuide) }}" title="{{ $selectedDocument['title'] }} PDF" class="min-h-0 w-full flex-1 border-0 bg-white dark:bg-gray-900"></iframe>
            </template>
        </div>
        @endif
        <section x-data="{ ios: /iphone|ipad|ipod/i.test(navigator.userAgent), installed: window.vxIsInstalled ? window.vxIsInstalled() : navigator.standalone === true, canPrompt: !!document.documentElement.dataset.vxInstallable }"
                 x-on:beforeinstallprompt.window="canPrompt = true"
                 class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900" aria-labelledby="install-heading">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 id="install-heading" class="font-bold">Use VortexOps as an app</h2>
                    <p class="mt-1 text-sm text-gray-500">
                        <span x-show="installed">You're using the installed app. It updates itself — there's nothing to reinstall.</span>
                        <span x-show="!installed && ios">On iPhone: tap Share, then <strong>Add to Home Screen</strong>. It opens full screen and updates itself.</span>
                        <span x-show="!installed && !ios">Install it on this device to open it full screen from your home screen or taskbar. It updates itself — there's nothing to reinstall.</span>
                    </p>
                </div>
                <x-filament::button x-show="!installed" x-cloak icon="heroicon-o-arrow-down-tray" x-on:click="window.vxInstallApp()">Install app</x-filament::button>
            </div>
        </section>
        <div class="rounded-2xl border border-gray-200 p-5 dark:border-gray-700">
            <h2 class="font-bold">More reference help</h2>
            <div class="mt-3 flex flex-wrap gap-4 text-sm font-semibold text-primary-600">
                @if(\App\Filament\Pages\InventoryGuide::canAccess())<a href="{{ \App\Filament\Pages\InventoryGuide::getUrl(['tab'=>'tasks']) }}">Inventory workflows in the app</a>@endif
                @if(\App\Filament\Pages\HowItWorks::canAccess())<a href="{{ \App\Filament\Pages\HowItWorks::getUrl(panel:'admin') }}">Your role & workflow</a>@endif
                @if(\App\Filament\Pages\Handbook::canAccess() && ! \App\Support\NavVisibility::isHiddenForUser(\App\Filament\Pages\Handbook::class, auth()->user()))<a href="{{ \App\Filament\Pages\Handbook::getUrl(panel:'admin') }}?module={{ auth()->user()?->isFulfillment() ? 'fulfillment' : 'inventory' }}">Operations handbook</a>@endif
            </div>
        </div>
    </div>
</x-filament-panels::page>
