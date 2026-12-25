<div class="vxfh-node" x-data="{ open: @js($node['open'] || $node['id'] === $current) }" wire:key="tree-{{ $node['id'] }}">
    <div @class(['vxfh-node-row', 'is-active' => $node['id'] === $current]) style="--depth: {{ $node['depth'] }}; --fc: var(--vxfh-{{ $node['color'] }})">
        @if ($node['children'])
            <button type="button" class="vxfh-node-toggle" x-on:click="open = !open" :aria-expanded="open" aria-label="Show subfolders of {{ $node['name'] }}">{!! $icon('heroicon-m-chevron-right') !!}</button>
        @else
            <span class="vxfh-node-toggle" aria-hidden="true"></span>
        @endif
        <button type="button" class="vxfh-node-name" wire:click="openFolder({{ $node['id'] }})">
            <span class="vxfh-node-icon">{!! $icon($node['id'] === $current ? 'heroicon-s-folder-open' : 'heroicon-s-folder') !!}</span>
            <span>{{ $node['name'] }}</span>
        </button>
    </div>
    @if ($node['children'])
        <div x-show="open" x-cloak>
            @foreach ($node['children'] as $child)
                @include('filament.pages.partials.file-hub-tree-node', ['node' => $child, 'current' => $current, 'icon' => $icon])
            @endforeach
        </div>
    @endif
</div>
