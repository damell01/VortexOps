{{-- "+ New" (Drive style): new folder or file upload in the open place. The server checks both again. --}}
<div class="vxfh-new vxfh-new--{{ $variant }}" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.window="open = false">
    <button type="button" class="vxfh-new-btn" x-on:click="open = !open" :aria-expanded="open" aria-haspopup="menu">
        {!! $icon('heroicon-m-plus') !!}<span>New</span>
    </button>
    <div class="vxfh-menu-pop vxfh-new-pop" role="menu" x-show="open" x-transition.origin.top.left x-cloak x-on:click="open = false">
        @if ($canAddFolderHere)
            <button type="button" role="menuitem" wire:click="startNewFolder">{!! $icon('heroicon-o-folder-plus') !!}New folder</button>
        @endif
        @if ($canUploadHere)
            <button type="button" role="menuitem" x-on:click="$dispatch('vxfh-pick')">{!! $icon('heroicon-o-arrow-up-tray') !!}File upload</button>
        @endif
    </div>
</div>
