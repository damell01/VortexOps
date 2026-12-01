<div wire:poll.visible.30s class="vxc-banners">
    @foreach ($banners as $banner)
        <aside class="vxc-banner vxc-tone-{{ $banner->tone }}" wire:key="announcement-banner-{{ $banner->id }}" role="status">
            <x-filament::icon icon="heroicon-o-megaphone" />
            <div>
                @if ($banner->is_preview)
                    <small>Admin preview</small>
                @endif
                <strong>{{ $banner->title }}</strong>
                <p>{{ $banner->body }}</p>
            </div>
            @if (\App\Services\TeamCommunications::canAccess(auth()->user()))
                <a href="{{ \App\Filament\Pages\Communications::getUrl(['tab' => 'announcements'], panel: 'admin') }}" wire:navigate>Manage</a>
            @endif
        </aside>
    @endforeach
</div>
