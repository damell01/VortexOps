@php
    $user = auth()->user();
    // Dev uses Filament's registered, permission-filtered navigation. Production
    // supplies the same groups used by its desktop navigation.
    if (! isset($groups)) {
        $groups = [];
        foreach (filament()->getNavigation() as $group) {
            $links = [];
            foreach ($group->getItems() as $item) {
                if ($item->getUrl()) $links[] = [$item->getLabel(), $item->getUrl()];
                foreach ($item->getChildItems() as $child) {
                    if ($child->getUrl()) $links[] = [$child->getLabel(), $child->getUrl()];
                }
            }
            if ($links) $groups[$group->getLabel() ?: 'Navigation'] = $links;
        }
    }
    // Streamers only need the inventory list itself under Inventory.
    if ($user?->isStreamer() && ! $user?->isAdmin() && ! $user?->isOwner() && ! $user?->isStreamerAssistant() && isset($groups['Inventory'])) {
        $inventoryList = \App\Filament\Resources\InventoryItemResource::getUrl('index');
        $groups['Inventory'] = array_values(array_filter($groups['Inventory'], fn ($link) => strtok($link[1], '?') === $inventoryList));
        if ($groups['Inventory'] === []) unset($groups['Inventory']);
    }
    if (! ($fulfillmentOnly ?? false) && \App\Filament\Resources\ShowResource\Pages\ReviewShowStreamers::canAccess()
        && ! collect($groups['Shows'] ?? [])->contains(fn ($link) => $link[0] === 'Stream Review')) {
        $groups['Shows'][] = ['Stream Review', \App\Filament\Resources\ShowResource::getUrl('stream-review')];
    }
    // Hide the Fulfillment navigation section for now without changing route permissions.
    if (! ($fulfillmentOnly ?? false)) {
        unset($groups['Fulfillment']);
    }
    if (\App\Filament\Pages\AccountingReports::canAccess() && !$user?->isAccounting()) {
        $financialLinks = [
            'Accounting Reports'=>\App\Filament\Pages\AccountingReports::getUrl(['report'=>'profit'],panel:'admin'),
            'Monthly Operating Expenses'=>\App\Filament\Pages\AccountingExpenses::canAccess()
                ? \App\Filament\Pages\AccountingExpenses::getUrl(panel:'admin')
                : \App\Filament\Pages\AccountingReports::getUrl(['report'=>'profit','worksheet'=>'expenses'],panel:'admin'),
        ];
        foreach ($financialLinks as $label=>$url) {
            if (!collect($groups)->flatten(1)->contains(fn ($link) => is_array($link) && ($link[0] ?? null) === $label)) {
                $groups['Reports'][] = [$label,$url];
            }
        }
    }
    $navLogo = $navLogo ?? null;
    $homeUrl = $homeUrl ?? \App\Filament\Pages\DashboardImproved::getUrl(panel: 'admin');
    $homeLabel = $homeLabel ?? 'Dashboard';
    if ($user?->isAccounting()) {
        $homeUrl=\App\Filament\Pages\AccountingReports::getUrl(panel:'admin');
        $homeLabel='Accounting';
        $groups=['Reports'=>[['Accounting Reports',$homeUrl]]];
    }
    $icons = ['Shows' => 'heroicon-o-tv', 'Streamer Directory' => 'heroicon-o-identification', 'Inventory' => 'heroicon-o-cube', 'Fulfillment' => 'heroicon-o-truck', 'Finance' => 'heroicon-o-wallet', 'Payroll' => 'heroicon-o-wallet', 'Reports' => 'heroicon-o-chart-bar', 'Admin' => 'heroicon-o-cog-6-tooth', 'Settings' => 'heroicon-o-cog-6-tooth'];
    // The section holding the page you are on opens by itself, with that page marked.
    $here = rtrim(url()->current(), '/');
    $isHere = fn (string $url) => $url !== '#' && rtrim(strtok($url, '?'), '/') === $here;
    $openIndex = null;
    foreach (array_values($groups) as $i => $links) {
        foreach ($links as [, $url]) if ($isHere($url)) { $openIndex = $i; break 2; }
    }
    $role = $user?->isOwner() ? 'Owner' : ($user?->isAdmin() ? 'Admin' : ucwords(str_replace('_', ' ', (string) ($user?->getRoleNames()->first() ?? 'Member'))));
    $initial = mb_strtoupper(mb_substr((string) ($user?->name ?? '?'), 0, 1));
@endphp
<div class="vx-mobile-menu" x-data="{open:false,section:@js($openIndex),query:'',matches(text){return text.toLowerCase().includes(this.query.trim().toLowerCase())}}" x-effect="if(!open) query=''" x-on:vx-open-mobile-menu.window="open=true" x-on:livewire:navigating.document="open=false" @keydown.escape.window="if(open && $event.isTrusted){open=false;$nextTick(() => $refs.trigger.focus())}" x-cloak>
<button type="button" class="vx-mobile-menu-trigger" x-ref="trigger" @click="open=true" :aria-expanded="open" aria-controls="vx-mobile-navigation" aria-label="Open navigation"><x-filament::icon icon="heroicon-o-bars-3"/></button>
<template x-teleport="body"><div x-show="open" x-cloak class="vx-mobile-menu-overlay"><div class="vx-mobile-menu-backdrop" x-show="open" x-transition.opacity @click="open=false"></div>
<aside x-trap.inert.noscroll.noreturn="open" tabindex="-1" role="dialog" aria-modal="true" aria-label="Main navigation" id="vx-mobile-navigation" class="vx-mobile-menu-sheet" x-show="open" x-transition:enter="transition ease-out duration-200" x-transition:enter-start="-translate-x-full" x-transition:enter-end="translate-x-0">
<div class="vx-mobile-menu-head">@if($navLogo && str_ends_with($navLogo, 'images/vb-logo-sidebar.svg'))<span class="vx-mm-brand"><img class="vx-logo-on-light" src="{{ asset('images/vx-nav-logo-light.svg') }}" alt="Vortex Ops" style="height:32px;width:auto"><img class="vx-logo-on-dark" src="{{ asset('images/vx-nav-logo-dark.svg') }}" alt="" aria-hidden="true" style="height:32px;width:auto"></span>@elseif($navLogo)<img src="{{ $navLogo }}" alt="Vortex Ops">@else<span>VortexOps</span>@endif<button type="button" @click="open=false;$nextTick(() => $refs.trigger.focus())" aria-label="Close navigation"><x-filament::icon icon="heroicon-o-x-mark"/></button></div>
@if($user)
<div class="vx-mm-user"><span class="vx-mm-avatar">{{ $initial }}</span><span class="min-w-0"><span class="vx-mm-name">{{ $user->name }}</span><span class="vx-mm-role">{{ $role }}</span></span></div>
@endif
<a class="vx-mobile-menu-home @if($isHere($homeUrl)) is-here @endif" href="{{ $homeUrl }}" wire:navigate @click="open=false"><x-filament::icon icon="heroicon-o-home"/><span>{{ $homeLabel }}</span></a>
@if(!$user?->isAccounting() && config('chatify-preview.available',false) && (\App\Services\TeamCommunications::canAccess($user) || (config('chatify-preview.team_enabled',false) && $user)))
    @php $nativeMessages = config('chatify-preview.enabled',false) || config('chatify-preview.team_enabled',false); @endphp
    <a class="vx-mobile-menu-home" href="{{ $nativeMessages ? \App\Filament\Pages\Messages::getUrl(panel:'admin') : \App\Filament\Pages\Communications::getUrl(['tab'=>'messages'],panel:'admin') }}" @click="open=false">
        <x-filament::icon icon="heroicon-o-chat-bubble-left-right"/><span>Messages</span><span class="vx-nav-message-unread" data-vx-unread-messages hidden></span>
    </a>
@endif
@if(!$user?->isAccounting() && \App\Filament\Pages\FileHub::canAccess())
    <a class="vx-mobile-menu-home" href="{{ \App\Filament\Pages\FileHub::getUrl(panel:'admin') }}" wire:navigate @click="open=false"><x-filament::icon icon="heroicon-o-folder"/><span>Files</span></a>
@endif
<div class="vx-mm-search"><label for="vx-mm-search-input" class="sr-only">Find a page</label><input id="vx-mm-search-input" type="search" x-model="query" placeholder="Find a page…" autocomplete="off" /></div>
@foreach($groups as $label=>$links)
<div class="vx-mobile-menu-group" x-show="!query.trim() || matches(@js($label)) || @js(array_column($links, 0)).some(text => matches(text))"><button type="button" :aria-expanded="section==={{ $loop->index }}" @click="section=section==={{ $loop->index }}?null:{{ $loop->index }}" :class="section==={{ $loop->index }} && 'is-open'"><span class="vx-mm-gl"><x-filament::icon :icon="$icons[$label] ?? 'heroicon-o-squares-2x2'"/>{{ $label }}</span><x-filament::icon icon="heroicon-m-chevron-down" x-bind:class="section==={{ $loop->index }}&&'rotate-180'"/></button>
<div class="vx-mobile-submenu" x-show="query.trim() || section==={{ $loop->index }}" x-collapse>@foreach($links as $link)@php [$text, $url] = $link; $linkIcon = \App\Support\NavIcons::for($link); @endphp<a href="{{ $url }}" x-show="!query.trim() || matches(@js($label)) || matches(@js($text))" wire:navigate @click="open=false" @class(['is-here' => $isHere($url)]) @if($isHere($url)) aria-current="page" @endif><span class="vx-mm-link">@if($linkIcon)<x-filament::icon :icon="$linkIcon" class="vx-mm-link-icon"/>@endif<span>{{ $text }}</span></span><x-filament::icon icon="heroicon-m-chevron-right"/></a>@endforeach
@if($label==='Admin' && !empty($ownerLinks))<details class="vx-owner-tools"><summary>Owner tools</summary><div>@foreach($ownerLinks as $link)<a href="{{ $link[1] }}" wire:navigate @click="open=false"><span class="vx-mm-link">@if($linkIcon = \App\Support\NavIcons::for($link))<x-filament::icon :icon="$linkIcon" class="vx-mm-link-icon"/>@endif<span>{{ $link[0] }}</span></span></a>@endforeach</div></details>@endif
</div></div>
@endforeach
@unless($user?->isStreamerAssistant())
<a class="vx-mobile-menu-home" href="{{ \App\Filament\Pages\MyNotifications::getUrl(panel:'admin') }}" wire:navigate @click="open=false"><x-filament::icon icon="heroicon-o-bell"/><span>My notifications</span></a>
<a class="vx-mobile-menu-home" href="{{ \App\Filament\Pages\HelpCenter::getUrl(panel:'admin') }}" wire:navigate @click="open=false"><x-filament::icon icon="heroicon-o-question-mark-circle"/><span>Help & Guides</span></a>
@endunless
@if($user?->canSwitchChannels())@if(\App\Support\BusinessContext::appliesToCurrentPage() && \App\Support\BusinessContext::available()->isNotEmpty())<div class="vx-mobile-channel">@livewire('business-switcher')</div>@endif<div class="vx-mobile-channel">@livewire('channel-switcher')</div>@endif
</aside></div></template></div>
<style>
.vx-mm-user{display:flex;align-items:center;gap:10px;margin:2px 0 12px;padding:10px 12px;border-radius:14px;background:#f5f3ff}
.dark .vx-mm-user{background:#1e1b3a}
.vx-mm-avatar{display:grid;place-items:center;width:38px;height:38px;border-radius:999px;background:var(--primary-600,#7c3aed);color:#fff;font-weight:800;flex:none}
.vx-mm-name{display:block;font-size:.92rem;font-weight:800;line-height:1.2;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vx-mm-role{display:inline-block;margin-top:3px;padding:1px 8px;border-radius:999px;background:#ede9fe;color:#6d28d9;font-size:.66rem;font-weight:800}
.vx-mm-gl{display:inline-flex;align-items:center;gap:10px}
.vx-mm-gl svg{width:18px;height:18px}
.vx-mobile-menu-group>button.is-open{color:var(--primary-600,#7c3aed)}
.vx-mobile-submenu a.is-here{background:#f5f3ff;color:#6d28d9;font-weight:800;border-radius:10px}
.dark .vx-mobile-submenu a.is-here{background:#24183f;color:#ddd6fe}
.vx-mobile-menu-home.is-here{color:#6d28d9}

@media(max-width:1023px){
    .vx-mobile-menu-trigger,.vx-mobile-menu-head button{min-width:44px;min-height:44px;flex-shrink:0}
    .vx-mobile-menu-sheet{box-sizing:border-box;max-height:var(--vx-visible-height,100dvh);padding-top:max(14px,env(safe-area-inset-top));padding-bottom:max(20px,env(safe-area-inset-bottom));padding-left:max(14px,env(safe-area-inset-left));overscroll-behavior-y:contain}
    .vx-mobile-menu-head{position:sticky;top:0;z-index:2;background:#fff;gap:8px}
    .dark .vx-mobile-menu-head{background:#0f172a}
    .vx-mobile-menu-head img{max-width:min(170px,48vw)}
    .vx-mobile-menu-group>button,.vx-mobile-submenu a,.vx-mobile-menu-home{min-height:44px;white-space:normal;overflow-wrap:anywhere}
    .vx-mm-link,.vx-mm-gl{min-width:0}
    .vx-mm-link svg,.vx-mm-gl svg{flex-shrink:0}
    .dark .vx-mobile-menu-home{background:#24183f;color:#ddd6fe}
    .dark .vx-mobile-menu-group>button.is-open{color:#c4b5fd}
    .vx-mobile-menu-sheet :is(button,a,summary):focus-visible{outline:2px solid #8b5cf6;outline-offset:2px}
}
 .vx-mm-search{margin:12px 0}
.vx-mm-search input{width:100%;min-width:0;min-height:44px;font-size:16px;border:1px solid #cbd5e1;border-radius:10px;padding:8px 12px;background:#fff;color:#182033}
.dark .vx-mm-search input{background:#1e293b;color:#f8fafc;border-color:#475569}
.vx-mm-search input:focus-visible{outline:2px solid #8b5cf6;outline-offset:2px}
</style>
