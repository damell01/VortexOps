@php
    $groupName = $isDoc ? 'Files' : 'Folders';
    $checked = $items->every(fn ($item) => in_array($prefix.':'.$item->id, $selected, true));
@endphp
<section class="vxfh-table-wrap" wire:key="list-{{ $prefix }}" aria-label="{{ $groupName }}">
    @if ($isDoc)<h2 class="vxfh-list-title">Files</h2>@endif
    <table class="vxfh-table">
        <thead><tr>
            <th><input type="checkbox" wire:click="toggleGroup('{{ $prefix }}')" @checked($checked) aria-label="Select all {{ strtolower($groupName) }} on this page"></th>
            <th aria-sort="{{ $section==='recent' ? 'none' : match ($sort) {'name'=>'ascending','name_desc'=>'descending',default=>'none'} }}">
                @if($section==='recent') Name
                @else
                    <button type="button" wire:click="$set('sort', '{{ $sort==='name'?'name_desc':'name' }}')">Name {{ match ($sort) {'name'=>'↑','name_desc'=>'↓',default=>'↕'} }}</button>
                @endif
            </th>
            <th class="vxfh-col-md">Shared with</th>
            <th class="vxfh-col-md">Access</th>
            <th class="vxfh-col-sm">Updated</th>
            <th>Actions</th>
        </tr></thead>
        <tbody>
        @foreach ($items as $item)
            @php
                $key = $prefix.':'.$item->id;
                $abilities = $isDoc ? $access->document($item) : $access->folder($item);
                $isFav = in_array($item->id, $isDoc ? $favoriteDocs : $favoriteFolders, true);
                $isSel = in_array($key, $selected, true);
                $parent = $isDoc ? $item->folder_id : $item->parent_id;
                $inherits = $parent && $item->inherits_permissions;
                $source = $inherits ? $visibleFolderName($access->permissionSourceFolderId($parent)) : null;
                $labels = $sharing[$key] ?? null;
                $canEdit = !$item->archived_at && app(\App\FileHub\FileHubService::class)->canChangeAccess(auth()->user(), $item);
                $level = match (true) {
                    $abilities->manage => 'Manage',
                    $abilities->upload && $abilities->download => 'Upload & download',
                    $abilities->upload => 'View & upload',
                    $abilities->download => 'View & download',
                    default => 'View only',
                };
            @endphp
            <tr wire:key="l{{ $key }}" x-on:contextmenu.prevent="$dispatch('vxfh-menu', '{{ $key }}')" @class(['is-selected'=>$isSel])>
                <td><input type="checkbox" @checked($isSel) wire:click="toggleSelect('{{ $key }}')" aria-label="Select {{ $item->name }}"></td>
                <td>
                    <button type="button" class="vxfh-row-name" title="{{ $item->name }}" wire:click="{{ $isDoc?'openDocument':'openFolder' }}({{ $item->id }})">
                        @if($isDoc)
                            <span class="vxfh-row-icon vxfh-kind--{{ \App\FileHub\FileTypes::kind($item->extension) }}">{!! $icon(\App\FileHub\FileTypes::icon($item->extension)) !!}</span>
                        @else
                            <span class="vxfh-row-icon vxfh-row-icon--folder" style="--fc:var(--vxfh-{{ $item->color ?: 'violet' }})">{!! $icon('heroicon-s-folder') !!}</span>
                        @endif
                        <span>{{ $item->name }}</span>
                        @if ($canEdit && $parent && !$inherits)
                            <span title="Has its own access settings">{!! $icon('heroicon-s-lock-closed', 'is-lock') !!}</span>
                        @endif
                        @if ($isFav){!! $icon('heroicon-s-star', 'is-star') !!}@endif
                    </button>
                    @if($isDoc)
                        <small class="vxfh-meta">{{ \App\FileHub\FileTypes::humanSize((int) $item->size) }}@if($searching || $section!=='all') {{ $visibleFolderName($parent) }}@endif</small>
                    @endif
                </td>
                <td class="vxfh-col-md">
                    @if($labels === null) You
                    @elseif(!$labels) Restricted
                    @else
                        @foreach(array_slice($labels,0,2) as $label)<span class="vxfh-tag">{{ $label }}</span>@endforeach
                        @if(count($labels)>2)<span class="vxfh-tag" title="{{ implode(', ',array_slice($labels,2)) }}">+{{ count($labels)-2 }}</span>@endif
                    @endif
                </td>
                <td class="vxfh-col-md">
                    @if($inherits && $labels !== null)<span class="vxfh-tag">Inherited{{ $source ? ' from '.$source : '' }}</span>
                    @else {{ $level }} @endif
                </td>
                <td class="vxfh-col-sm"><time title="{{ $item->updated_at?->format('M j, Y g:i A') }}">{{ $item->updated_at?->format('M j') }}</time></td>
                <td><div class="vxfh-row-tools">
                    @if ($isDoc && $abilities->download)
                        <a class="vxfh-icon-btn" href="{{ route('file-hub.download',['document'=>$item->id]) }}" download data-no-spa aria-label="Download {{ $item->name }}">{!! $icon('heroicon-o-arrow-down-tray') !!}</a>
                    @endif
                    @if($canEdit)
                        <button type="button" class="vxfh-btn vxfh-access-btn" wire:click="startAccess('{{ $key }}')" aria-label="Manage access for {{ $item->name }}">{!! $icon('heroicon-o-user-group') !!}<span>Manage access</span></button>
                    @endif
                    @include('filament.pages.partials.file-hub-menu', ['inline'=>true, 'rowDownload'=>true])
                </div></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
