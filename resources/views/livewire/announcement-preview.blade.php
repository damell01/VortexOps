<div wire:poll.visible.30s class="vxc-banners">
    @foreach ($banners as $banner)
        <aside class="vxc-banner vxc-tone-{{ $banner->tone }}" wire:key="preview-banner-{{ $banner->id }}" role="status">
            <x-filament::icon icon="heroicon-o-megaphone" />
            <div><small>@if($banner->is_preview) Admin pilot · @endif Ends {{ \App\Support\BusinessTime::local($banner->ends_at)->format('M j, g:i a T') }}</small><strong>{{ $banner->title }}</strong><p>{{ $banner->body }}</p></div>
            <div>@if(\App\Services\TeamCommunications::canAccess(auth()->user()))<small>{{ $banner->acknowledgments_count }} acknowledged</small>@endif @if($banner->acknowledgments->isNotEmpty())<span aria-label="You acknowledged this announcement">✓ Acknowledged</span>@else<button type="button" wire:click="acknowledge({{ $banner->id }}, '{{ $banner->acknowledgmentToken() }}')" wire:loading.attr="disabled">Acknowledge</button>@endif</div>@if(\App\Services\TeamCommunications::canAccess(auth()->user()))<a href="{{ \App\Filament\Pages\Communications::getUrl(['tab' => 'announcements'], panel: 'admin') }}" wire:navigate>Manage</a>@endif
            @if ($banner->dismissible && $banner->acknowledgments->isNotEmpty())<button type="button" wire:click="dismiss({{ $banner->id }})" wire:loading.attr="disabled" aria-label="Dismiss {{ $banner->title }}" class="vxc-dismiss"><x-filament::icon icon="heroicon-o-x-mark" /></button>@endif
        </aside>
    @endforeach
</div>
