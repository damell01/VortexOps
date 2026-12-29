@php
    $overview = $dashboardOverview;
    $stockTotal = max(0, (int) ($inventoryHealth['in'] ?? 0) + (int) ($inventoryHealth['out'] ?? 0));
    $low = min((int) ($inventoryHealth['low'] ?? 0), (int) ($inventoryHealth['in'] ?? 0));
    $healthy = max(0, (int) ($inventoryHealth['in'] ?? 0) - $low);
    $green = $stockTotal ? $healthy / $stockTotal * 100 : 0;
    $amber = $stockTotal ? $low / $stockTotal * 100 : 0;
    $shortcuts = collect(\App\Support\DashboardShortcuts::forCurrentUser());
    $destinations = [
        [\App\Filament\Pages\Shows::class, 'View shows', 'heroicon-o-play'],
        [\App\Filament\Pages\FulfillmentHome::class, 'Fulfillment queue', 'heroicon-o-cube'],
        [\App\Filament\Pages\ShipmentOverview::class, 'Shipment tracking', 'heroicon-o-truck'],
    ];
@endphp
<div class="vx-dashboard-reference space-y-4" data-vx-page="admin-dashboard">
    <style>
        .vx-dashboard-reference .fi-wi-stats-overview-stat{border-radius:1rem;box-shadow:0 3px 12px rgba(30,41,59,.04);min-width:0}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-value{font-size:clamp(1rem,1.3vw,1.2rem)!important;line-height:1.25;white-space:normal!important;overflow:visible!important;text-overflow:clip!important;overflow-wrap:anywhere}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-label{font-size:.75rem}
        .vx-dashboard-reference .fi-section{border-radius:1rem}
        .vx-dashboard-reference .fi-wi{min-width:0}

        .vx-dashboard-reference .vx-donut{background:conic-gradient(#7441df 0 var(--green),#f59e0b var(--green) var(--amber),#fb7185 var(--amber) 100%)}
        .vx-dashboard-reference .vx-middle .fi-wi,.vx-dashboard-reference .vx-middle .fi-section{height:100%}
        /* The widget wrapper carries a navy background in dark mode and is
           stretched to the row's height, so it showed around the card. Let
           the card fill the row instead, matching its neighbours. */
        .vx-dashboard-reference .vx-middle .fi-wi{background:transparent!important}
        .vx-dashboard-reference .vx-middle .fi-wi-widget,.vx-dashboard-reference .vx-middle .fi-wi-widget>section{height:100%}
        @media(max-width:640px){.vx-dashboard-reference .fi-wi-stats-overview-stat-value{font-size:1.25rem}.vx-dashboard-reference .fi-wi-stats-overview-stat{padding:.8rem}.vx-dashboard-reference .vx-hero-art{display:none}}
    .vx-dashboard-reference{display:grid;gap:10px;grid-template-columns:minmax(0,1fr)}
        .vx-dashboard-reference>*{margin-block:0!important;min-width:0}
        .vx-dashboard-reference>.grid{gap:10px}
        .vx-dashboard-reference :is(.vx-middle,.ops-performance) section,.vx-dashboard-reference .vx-today{padding:10px 12px;border-radius:9px}
        .vx-dashboard-reference .vx-dashboard-hero{min-height:132px;padding:14px 20px;border-radius:9px;box-shadow:none;background-position:center}
        .ops-links{display:flex;flex-wrap:wrap;gap:7px;margin-top:12px}
        .ops-links a{display:flex;align-items:center;gap:6px;background:#463473cc;border:1px solid #ffffff36;border-radius:6px;padding:7px 10px;font-size:12px;font-weight:600}
        .ops-links a:hover{background:#6634c3}
        .ops-links svg{width:16px;height:16px}
        .ops-tools{font-size:13px;padding:5px 12px}
        .ops-tools summary{cursor:pointer;font-weight:600}
        .ops-tools a{display:inline-block;padding:8px 16px 0 0;text-decoration:underline}
        .vx-dashboard-reference .vx-today a{min-height:24px;font-size:12px}
        .vx-today a strong{order:1;font-size:13px;width:auto}
        .vx-today a svg,.vx-today>div:first-child>span,.vx-middle h2+p,.ops-performance h2+p{display:none}
        .vx-today>div:first-child>div{display:flex;align-items:center;justify-content:space-between;flex:1}
        .vx-today>div:nth-child(2){margin-top:4px}
        .vx-dashboard-reference .vx-donut{width:118px;height:118px}
        .vx-dashboard-reference .vx-donut>div{width:84px;height:84px}
        .vx-dashboard-reference .vx-middle :is(.py-3,.py-4),.ops-performance :is(.py-3,.py-4){padding-block:4px}
        .vx-middle .divide-y>div>span:first-child{width:20px;height:20px}
        .vx-middle .divide-y>div>div.flex-1{display:flex;align-items:center;flex-direction:row-reverse;gap:4px;justify-content:space-between}
        .vx-middle .divide-y>div>div.flex-1 span{flex:none}
        .fi-page .vx-dashboard-reference .fi-wi-stats-overview-stat{padding:8px 10px!important;border-radius:8px!important;min-height:0!important}
        .vx-dashboard-reference .fi-wi-stats-overview-stat::after{display:none}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-content{gap:1px!important}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-value{margin-top:0}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-label-ctn{gap:5px}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-label-ctn>.fi-icon{padding:2px}
        .vx-dashboard-reference .fi-wi-stats-overview .fi-grid{gap:6px}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-description{display:none}
        .vx-dashboard-reference .fi-wi-stats-overview-stat-chart{display:none}

        .ops-performance section>div.items-baseline{margin-top:4px;padding-bottom:3px}
        .ops-performance section>div.items-baseline span{font-size:13px}
        .ops-performance ul{margin-top:6px}
        .ops-performance li{margin-block:4px!important}
        @media(min-width:1100px){
            .ops-performance li{display:grid;grid-template-columns:30% 1fr auto;align-items:center;gap:10px}
            .ops-performance li>div:first-child{display:contents}
            .ops-performance li>div:first-child>span:last-child{grid-column:3;grid-row:1;font-size:12px}
            .ops-performance li>div:nth-child(2){grid-column:2;grid-row:1;margin:0}
        }
    </style>
    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_280px]">
    <section class="vx-dashboard-hero relative flex min-h-[200px] items-center overflow-hidden rounded-2xl p-5 text-white shadow-lg sm:px-7" style="background-image:linear-gradient(90deg,rgba(23,12,58,.94) 0%,rgba(46,16,101,.78) 45%,rgba(76,29,149,.25) 100%),url('{{ asset('images/dashboard-banner.webp') }}');background-size:cover;background-position:center right;">
        <div class="relative min-w-0 max-w-xl">
            <h2 class="text-xl font-bold">Operations overview</h2>
            <p class="text-sm text-indigo-100">{{ $overview['period'] }} · <span data-vx-dashboard-context>{{ $this->getDashboardContextLabel() }}</span>@unless(\App\Support\ChannelContext::currentId()) · All channels@endunless</p>
            <div class="ops-links">
                @foreach($destinations as [$page, $label, $icon])
                    @if($page::canAccess())
                        <a href="{{ $page::getUrl() }}"><x-filament::icon :icon="$icon" />{{ $label }}</a>
                    @endif
                @endforeach
            </div>
        </div>
    </section>
    <aside class="vx-today rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900" aria-label="Today at a glance">
                <div class="flex items-center gap-3"><span class="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-primary-50 text-primary-600 dark:bg-primary-950/40 dark:text-primary-300"><x-heroicon-o-calendar-days class="h-5 w-5" /></span><div><div class="text-xs font-medium text-gray-500 dark:text-gray-400">Today at a glance</div><div class="text-base font-bold text-gray-950 dark:text-white">{{ $overview['date'] }}</div></div></div>
                <div class="mt-3 space-y-0.5">
                    @foreach($overview['today'] as $row)
                    <a href="{{ $row['url'] }}" class="flex min-h-8 items-center gap-3 rounded-lg px-1.5 text-sm text-gray-700 hover:bg-primary-50 dark:text-gray-200 dark:hover:bg-white/5"><strong class="w-7 text-right text-base tabular-nums text-gray-950 dark:text-white">{{ number_format($row['count']) }}</strong><span class="flex-1">@if($row['live'] ?? false)<span class="vx-live-dot" aria-hidden="true"></span> @endif{{ $row['label'] }}</span><x-heroicon-o-chevron-right class="h-3.5 w-3.5 text-gray-400" /></a>
                    @endforeach
                </div>
    </aside>
    </div>

    <x-filament-widgets::widgets :widgets="[\App\Filament\Widgets\DashboardShowsKpiWidget::class]" :columns="1" />

    <div class="vx-middle grid gap-4 lg:grid-cols-3">
        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="flex items-start justify-between gap-2"><div><h2 class="text-base font-bold text-gray-950 dark:text-white">Inventory Health</h2><p class="mt-1 text-xs text-gray-500">Current stock status at a glance.</p></div>@if(\App\Filament\Resources\InventoryItemResource::canAccess())<a href="{{ \App\Filament\Resources\InventoryItemResource::getUrl() }}" class="text-xs font-semibold text-primary-600">View inventory →</a>@endif</div>
            <div class="mt-3 flex flex-wrap items-center justify-center gap-3">
                <div class="vx-donut relative flex h-36 w-36 shrink-0 items-center justify-center rounded-full" style="--green:{{ $green }}%;--amber:{{ $green + $amber }}%" role="img" aria-label="{{ $healthy }} in stock above reorder level, {{ $low }} low stock, {{ $inventoryHealth['out'] ?? 0 }} out of stock">
                    <div class="flex h-24 w-24 flex-col items-center justify-center rounded-full bg-white dark:bg-gray-900"><strong class="text-2xl font-bold text-gray-950 dark:text-white">{{ number_format($stockTotal) }}</strong><span class="mt-1 text-[10px] text-gray-500">Total items</span></div>
                </div>
                <div class="min-w-[130px] flex-1 space-y-3 text-xs">
                    @foreach([['In stock', $healthy, '#7441df'], ['Low stock', $low, '#f59e0b'], ['Out of stock', $inventoryHealth['out'] ?? 0, '#fb7185']] as [$label,$count,$color])
                    <div class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded" style="background:{{ $color }}"></span><span class="flex-1 text-gray-600 dark:text-gray-300">{{ $label }}</span><strong class="tabular-nums text-gray-950 dark:text-white">{{ number_format($count) }}</strong><span class="w-8 text-right text-gray-500">{{ $stockTotal ? round($count/$stockTotal*100) : 0 }}%</span></div>
                    @endforeach
                </div>
            </div>
            @if(!$stockTotal)<p class="mt-4 text-xs text-gray-500">No active inventory items yet.</p>@endif
        </section>
        <section class="min-w-0 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="flex items-start justify-between gap-2"><div><h2 class="text-base font-bold text-gray-950 dark:text-white">Recent Inventory Activity</h2><p class="mt-1 text-xs text-gray-500">Latest stock changes.</p></div>@if(\App\Filament\Resources\InventoryMovementResource::canAccess())<a href="{{ \App\Filament\Resources\InventoryMovementResource::getUrl() }}" class="shrink-0 text-xs font-semibold text-primary-600">View all →</a>@endif</div>
            <div class="mt-3 divide-y divide-gray-100 dark:divide-gray-800">
                @forelse(($recentInventoryActivity ?? []) as $activity)
                <div class="flex items-center gap-3 py-3"><span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-violet-50 text-violet-600 dark:bg-violet-950"><x-heroicon-o-cube class="h-5 w-5" /></span><div class="min-w-0 flex-1"><span class="text-[10px] text-gray-500">{{ $activity['time'] }}</span><div class="truncate text-xs font-semibold text-gray-900 dark:text-white">{{ $activity['name'] }}</div></div>@php $moved = $activity['transfer'] ?? false; $q = (float) $activity['qty']; @endphp<span class="shrink-0 rounded-lg px-2 py-1 text-xs font-bold {{ $moved || $q == 0 ? 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300' : ($q > 0 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-rose-50 text-rose-700 dark:bg-rose-950 dark:text-rose-300') }}">{{ $moved ? 'Moved ' : ($q > 0 ? '+' : ($q < 0 ? '−' : '')) }}{{ rtrim(rtrim(number_format(abs($q), 2), '0'), '.') }}</span><span class="hidden max-w-16 text-[10px] text-gray-500 xl:block">{{ $activity['type'] }}</span></div>
                @empty<p class="py-5 text-center text-xs text-gray-500">No recent inventory activity.</p>@endforelse
            </div>
        </section>
        <div class="min-w-0"><x-filament-widgets::widgets :widgets="[\App\Filament\Widgets\DashboardNeedsAttentionWidget::class]" :columns="1" /></div>
    </div>

    <div class="ops-performance grid items-start gap-4 lg:grid-cols-[.9fr_1.1fr]">
        <div class="min-w-0"><x-filament-widgets::widgets :widgets="[\App\Filament\Widgets\UpcomingShowsWidget::make(['limit'=>8, 'compact'=>true])]" :columns="1" /></div>
        @include('filament.components.dashboard-channel-performance')
    </div>
    <details class="ops-tools"><summary>Inventory and report shortcuts</summary>
        @foreach($shortcuts as $link)<a href="{{ $link['url'] }}">{{ $link['label'] }}</a>@endforeach
    </details>
    <details class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900"><summary class="cursor-pointer text-sm font-semibold text-gray-900 dark:text-white">Recent shows</summary><div class="mt-4"><x-filament-widgets::widgets :widgets="[\App\Filament\Widgets\RecentShowsWidget::class]" :columns="1" /></div></details>
    @if (\App\Livewire\StreamerLeaderboard::canView())@vite('resources/js/colosseum.js')<livewire:streamer-leaderboard :arena-compact="true" :key="'admin-dashboard-leaderboard'" />@endif

</div>
