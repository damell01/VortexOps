{{-- Actions for one item. Each one is checked again on the server. Right-clicking the item's card or row opens it too (vxfh-menu).
     Download links carry `download` and `data-no-spa`: without them spa-links.js sends the click through Livewire.navigate, which fetches the whole file as text and swaps it in as the page (the freeze). --}}
@php $archived = $item->archived_at !== null; @endphp
<div class="vxfh-menu {{ ($inline ?? false) ? 'vxfh-menu--inline' : '' }}" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.window="open = false" @unless ($noContext ?? false) x-on:vxfh-menu.window="open = $event.detail === '{{ $key }}'" @endunless>
    <button type="button" class="vxfh-menu-btn" x-on:click.stop="open = !open" :aria-expanded="open" aria-label="Actions for {{ $item->name }}">{!! $icon('heroicon-m-ellipsis-horizontal') !!}</button>
    <div class="vxfh-menu-pop" x-show="open" x-transition.origin.top.right x-cloak x-on:click="open = false">
        <button type="button" class="vxfh-mobile-select" wire:click="toggleSelect('{{ $key }}')">
            {!! $icon('heroicon-o-check-circle') !!}{{ in_array($key, $selected, true) ? 'Deselect' : 'Select' }}
        </button>
        @if ($isDoc)
            <button type="button" wire:click="openDocument({{ $item->id }})">{!! $icon('heroicon-o-eye') !!}Open</button>
            @if ($abilities->download && !($rowDownload ?? false))
                <a href="{{ route('file-hub.download', ['document' => $item->id]) }}" download data-no-spa>{!! $icon('heroicon-o-arrow-down-tray') !!}Download</a>
            @endif
        @else
            <button type="button" wire:click="openFolder({{ $item->id }})">{!! $icon('heroicon-o-folder-open') !!}Open</button>
        @endif
        <button type="button" wire:click="toggleFavorite('{{ $key }}')">{!! $icon($isFav ? 'heroicon-s-star' : 'heroicon-o-star') !!}{{ $isFav ? 'Remove from Favorites' : 'Add to Favorites' }}</button>
        @if ($isDoc && ! $archived)
            <button type="button" wire:click="startShare('{{ $key }}')">{!! $icon('heroicon-o-share') !!}Share</button>
        @endif
        @if (! $archived && $abilities->manage)
            <hr>
            <button type="button" wire:click="startRename('{{ $key }}')">{!! $icon('heroicon-o-pencil-square') !!}Rename</button>
            <button type="button" wire:click="startDetails('{{ $key }}')">{!! $icon('heroicon-o-tag') !!}{{ $isDoc ? 'Description and tags' : 'Description and color' }}</button>
            <button type="button" wire:click="startMove('{{ $key }}')">{!! $icon('heroicon-o-arrows-right-left') !!}Move</button>
        @endif
        @if ($isDoc && ! $archived && $abilities->download)
            <button type="button" wire:click="startMove('{{ $key }}', true)">{!! $icon('heroicon-o-document-duplicate') !!}Make a copy</button>
        @endif
        @if (! $archived && app(\App\FileHub\FileHubService::class)->canChangeAccess(auth()->user(), $item))
            <button type="button" wire:click="startAccess('{{ $key }}')">{!! $icon('heroicon-o-lock-closed') !!}Access</button>
        @endif
        @if ($abilities->manage)
            <hr>
            @if ($archived)
                <button type="button" wire:click="restore('{{ $key }}')">{!! $icon('heroicon-o-arrow-uturn-left') !!}Restore</button>
            @else
                <button type="button" class="is-danger" wire:click="startArchive('{{ $key }}')">{!! $icon('heroicon-o-archive-box') !!}Archive</button>
            @endif
        @endif
    </div>
</div>
