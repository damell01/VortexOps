<x-filament-panels::page>
<div class="vxf pk-work">
    <header class="pk-bar">
        <h1>Assignment Schedule</h1>
        <div class="pk-actions">
            <input type="search" wire:model.live.debounce.350ms="queueSearch" aria-label="Search shows or streamers" placeholder="Search shows or streamers">
            @if(\App\Filament\Pages\FulfillmentUsers::canAccess())
                <a class="pk-btn" href="{{ \App\Filament\Pages\FulfillmentUsers::getUrl() }}"><x-heroicon-o-users/> Users</a>
            @endif
            <a class="pk-btn" href="{{ $this::getUrl() }}"><x-heroicon-o-arrow-left/> Show queue</a>
        </div>
    </header>
    @include('filament.pages.partials.fulfillment-show-schedule', ['manager' => $this->isManager()])
</div>
</x-filament-panels::page>
