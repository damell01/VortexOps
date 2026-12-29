<label class="vxfh-search">
    {!! $icon('heroicon-o-magnifying-glass') !!}
    <input type="search" wire:model.live.debounce.300ms="q" placeholder="{{ $currentFolder && $section === 'all' ? 'Search in '.$currentFolder->name : 'Search files and folders' }}" aria-label="Search files">
</label>
