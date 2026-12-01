@php
$tab=function(string $label,string $icon,callable $can,callable $url):?array{try{if(!$can())return null;return compact('label','icon')+['url'=>$url()];}catch(\Throwable){return null;}};
// Streamers work from their own show list, so their bar is My Shows / Calendar /
// Log a show. Inventory is never a tab for them; the route stays open because
// show reports create items through it.
$tabs=auth()->user()?->isStreamer()
? array_values(array_filter([
$tab('Dashboard','heroicon-o-home',fn()=>true,fn()=>\App\Filament\Pages\DashboardImproved::getUrl()),
$tab('Calendar','heroicon-o-calendar-days',fn()=>\App\Filament\Pages\Shows::canAccess(),fn()=>\App\Filament\Pages\Shows::getUrl()),
$tab('Log show','heroicon-o-clipboard-document-check',fn()=>\App\Filament\Pages\EndOfStreamForm::canAccess(),fn()=>\App\Filament\Pages\EndOfStreamForm::getUrl()),
]))
: array_values(array_filter([
$tab('Shows','heroicon-o-tv',fn()=>\App\Filament\Resources\ShowResource::canViewAny(),fn()=>\App\Filament\Resources\ShowResource::getUrl('index')),
$tab('Inventory','heroicon-o-cube',fn()=>\App\Filament\Resources\InventoryItemResource::canAccess(),fn()=>\App\Filament\Resources\InventoryItemResource::getUrl('index')),
$tab('Payroll','heroicon-o-wallet',fn()=>\App\Filament\Pages\PayrollOverview::canAccess(),fn()=>\App\Filament\Pages\PayrollOverview::getUrl()),
]));
if(auth()->user()?->isStreamerAssistant()) $tabs=[$tab('Dashboard','heroicon-o-home',fn()=>true,fn()=>\App\Filament\Pages\DashboardImproved::getUrl())];
$currentPath = '/'.trim(request()->path(), '/');
$tabPath = fn ($url) => '/'.trim((string) parse_url($url, PHP_URL_PATH), '/');
$activeTab = collect($tabs)->filter(fn ($t) => $t && ($currentPath === $tabPath($t['url']) || ($tabPath($t['url']) !== '/admin' && $tabPath($t['url']) !== '/' && str_starts_with($currentPath, $tabPath($t['url']).'/'))))->sortByDesc(fn ($t) => strlen($tabPath($t['url'])))->first();
@endphp
<nav class="vx-tabbar" aria-label="Quick navigation">
@foreach($tabs as $t)<a href="{{ $t['url'] }}" class="vx-tabbar-item" wire:navigate @if($activeTab && $t['url'] === $activeTab['url']) aria-current="{{ $currentPath === $tabPath($t['url']) ? 'page' : 'location' }}" @endif><x-filament::icon :icon="$t['icon']"/><span>{{ $t['label'] }}</span></a>@endforeach
<button type="button" class="vx-tabbar-item" x-data x-on:click="window.dispatchEvent(new CustomEvent('vx-open-mobile-menu'))" aria-label="Open full menu" aria-haspopup="menu"><x-filament::icon icon="heroicon-o-bars-3"/><span>More</span></button>
</nav>
