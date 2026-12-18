@php
    use App\FileHub\FileTypes;
    $icon = fn (string $name, string $class = '') => svg($name, $class)->toHtml();
    $sectionIcons = ['all' => 'heroicon-o-folder', 'recent' => 'heroicon-o-clock', 'favorites' => 'heroicon-o-star', 'shared' => 'heroicon-o-user-group', 'archived' => 'heroicon-o-archive-box'];
    $selectedCount = count($selected);
    $selectedHasArchived = false;
    $isGrid = $view === 'grid';
    $emptyMessage = match (true) {
        $searching || $type !== '' => ['Nothing matches', 'Try other words, or clear the filters.'],
        $section === 'recent' => ['Nothing opened yet', 'Documents you open or download show up here.'],
        $section === 'favorites' => ['No favorites yet', 'Star a document or folder to keep it here.'],
        $section === 'shared' => ['Nothing shared with you yet', 'When someone shares a document with you, it shows up here.'],
        $section === 'archived' => ['Nothing archived', 'Archived documents and folders stay here until someone restores them.'],
        $currentFolder !== null => ['This folder is empty', $canUploadHere ? 'Drop files here, or use New.' : 'Nothing has been added yet.'],
        default => ['Nothing here yet', $canCreateRoot ? 'Start with the suggested folders, make a folder, or upload files.' : 'Folders and files you can open will show up here.'],
    };
@endphp

<x-filament-panels::page>
<div class="vxfh" data-vx-page="file-hub"
     x-data="fileHubUploader()"
     data-folder="{{ $currentFolder?->id }}"
     data-can-upload="{{ $canUploadHere ? '1' : '0' }}"
     data-ask-access="{{ $canUploadHere && $canChooseAccess ? '1' : '0' }}"
     data-url="{{ route('file-hub.upload') }}"
     data-max-bytes="{{ $maxUploadMb * 1024 * 1024 }}"
     data-allowed="{{ implode(',', $allowedExtensions) }}"
     x-on:dragenter.prevent="enter($event)"
     x-on:dragover.prevent
     x-on:dragleave.prevent="leave()"
     x-on:drop.prevent="drop($event)"
     x-on:vxfh-pick="pick()"
     x-on:file-hub-upload-go.window="go($event.detail?.access ?? null)"
     x-on:file-hub-upload-cancel.window="cancelPending()">

    <input type="file" multiple class="hidden" x-ref="fileInput" x-on:change="picked($event)" accept="{{ collect($allowedExtensions)->map(fn ($e) => '.'.$e)->join(',') }}">

    {{-- ── Sidebar ───────────────────────────────────────────── --}}
    <aside class="vxfh-side" aria-label="File Hub">
        <div class="vxfh-brand">
            <span class="vxfh-brand-mark">{!! $icon('heroicon-s-folder-open') !!}</span>
            <div><b>File Hub</b><small>Company documents</small></div>
        </div>

        @if ($canAddFolderHere || $canUploadHere)
            @include('filament.pages.partials.file-hub-new', ['variant' => 'side'])
        @endif

        <nav class="vxfh-sections">
            @foreach (\App\Filament\Pages\FileHub::SECTIONS as $key => $label)
                <button type="button" wire:click="openSection('{{ $key }}')" @class(['vxfh-nav', 'is-active' => $section === $key && ($key !== 'all' || ! $currentFolder)])>
                    {!! $icon($sectionIcons[$key]) !!}<span>{{ $label }}</span>
                </button>
            @endforeach
        </nav>

        <div class="vxfh-tree-head">Folders</div>
        <div class="vxfh-tree">
            @forelse ($tree as $node)
                @include('filament.pages.partials.file-hub-tree-node', ['node' => $node, 'current' => $currentFolder?->id, 'icon' => $icon])
            @empty
                <p class="vxfh-tree-empty">No folders yet.</p>
            @endforelse
        </div>
    </aside>

    {{-- ── Main ──────────────────────────────────────────────── --}}
    <main class="vxfh-main">
        <header class="vxfh-head">
            <div class="vxfh-head-title">
                @if ($section === 'all' && $currentFolder)
                    <nav class="vxfh-crumbs" aria-label="Breadcrumb">
                        <button type="button" wire:click="openFolder(null)">Files</button>
                        @foreach ($breadcrumbs as $crumb)
                            {!! $icon('heroicon-m-chevron-right') !!}
                            @if ($loop->last)
                                <span aria-current="page">{{ $crumb['name'] }}</span>
                            @else
                                <button type="button" wire:click="openFolder({{ $crumb['id'] }})">{{ $crumb['name'] }}</button>
                            @endif
                        @endforeach
                    </nav>
                @endif
                <h1>{{ $searching ? 'Search results' : $heading }}</h1>
                @if ($currentFolder?->description && $section === 'all' && ! $searching)
                    <p class="vxfh-sub">{{ $currentFolder->description }}</p>
                @elseif ($section === 'archived')
                    <p class="vxfh-sub">Archived items keep their access settings. Restore puts them back where they were.</p>
                @endif
            </div>
            <div class="vxfh-head-actions">
                @if ($currentFolder && $section === 'all')
                    <button type="button" class="vxfh-icon-btn" wire:click="toggleFavorite('f:{{ $currentFolder->id }}')" title="{{ in_array($currentFolder->id, $favoriteFolders, true) ? 'Remove from Favorites' : 'Add to Favorites' }}" aria-label="Favorite folder">
                        {!! $icon(in_array($currentFolder->id, $favoriteFolders, true) ? 'heroicon-s-star' : 'heroicon-o-star', in_array($currentFolder->id, $favoriteFolders, true) ? 'is-star' : '') !!}
                    </button>
                    @if ($canChangeFolderAccess)
                        <button type="button" class="vxfh-btn" wire:click="startAccess('f:{{ $currentFolder->id }}')">{!! $icon('heroicon-o-lock-closed') !!}<span>Access</span></button>
                    @endif
                @endif
                @if ($canAddFolderHere || $canUploadHere)
                    @include('filament.pages.partials.file-hub-new', ['variant' => 'head'])
                @endif
            </div>
        </header>

        <div class="vxfh-toolbar">
            <label class="vxfh-search">
                {!! $icon('heroicon-o-magnifying-glass') !!}
                <input type="search" wire:model.live.debounce.300ms="q" placeholder="{{ $currentFolder && $section === 'all' ? 'Search in '.$currentFolder->name : 'Search names, descriptions, tags and folders' }}" aria-label="Search files">
            </label>
            <select wire:model.live="type" class="vxfh-select" aria-label="File type">
                <option value="">All types</option>
                @foreach ($typeOptions as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            @if ($section !== 'recent')
                <select wire:model.live="sort" class="vxfh-select" aria-label="Sort">
                    <option value="name">Name</option>
                    <option value="updated">Last updated</option>
                    <option value="size">Size</option>
                    <option value="type">Type</option>
                </select>
            @endif
            <div class="vxfh-seg" role="group" aria-label="View">
                <button type="button" wire:click="setView('grid')" @class(['is-active' => $isGrid]) aria-label="Grid view" title="Grid">{!! $icon('heroicon-o-squares-2x2') !!}</button>
                <button type="button" wire:click="setView('list')" @class(['is-active' => ! $isGrid]) aria-label="List view" title="List">{!! $icon('heroicon-o-list-bullet') !!}</button>
            </div>
        </div>

        @if ($selectedCount)
            <div class="vxfh-bulk" role="region" aria-label="Selected items">
                <b>{{ $selectedCount }} selected</b>
                <form method="POST" action="{{ route('file-hub.zip') }}" class="contents" target="_self">
                    @csrf
                    @foreach ($selected as $key)
                        @if (str_starts_with($key, 'd:'))<input type="hidden" name="ids[]" value="{{ substr($key, 2) }}">@endif
                    @endforeach
                    @if (collect($selected)->contains(fn ($k) => str_starts_with($k, 'd:')))
                        <button type="submit" class="vxfh-btn vxfh-btn--sm">{!! $icon('heroicon-o-arrow-down-tray') !!}<span>Download</span></button>
                    @endif
                </form>
                @if ($section === 'archived')
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="restore">{!! $icon('heroicon-o-arrow-uturn-left') !!}<span>Restore</span></button>
                @else
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="startMove">{!! $icon('heroicon-o-arrows-right-left') !!}<span>Move</span></button>
                    @if (collect($selected)->every(fn ($k) => str_starts_with($k, 'd:')))
                        <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="startMove(null, true)">{!! $icon('heroicon-o-document-duplicate') !!}<span>Copy</span></button>
                    @endif
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="startArchive">{!! $icon('heroicon-o-archive-box') !!}<span>Archive</span></button>
                @endif
                <button type="button" class="vxfh-link" wire:click="clearSelection">Clear</button>
            </div>
        @endif

        <div class="vxfh-body" wire:loading.class="is-loading" wire:target="openFolder,openSection,q,type,sort,setView,goToBrowsePage">
            @if ($folders->isEmpty() && $documents->isEmpty())
                <div class="vxfh-empty">
                    <span class="vxfh-empty-art">{!! $icon($section === 'all' && ! $searching ? 'heroicon-o-folder-open' : $sectionIcons[$section] ?? 'heroicon-o-folder') !!}</span>
                    <b>{{ $emptyMessage[0] }}</b>
                    <p>{{ $emptyMessage[1] }}</p>
                    <div class="vxfh-empty-actions">
                        @if ($searching || $type !== '')
                            <button type="button" class="vxfh-btn" wire:click="clearFilters">Clear filters</button>
                        @elseif ($isEmptyHub && $canCreateRoot && $section === 'all')
                            <button type="button" class="vxfh-btn vxfh-btn--primary" wire:click="createSuggestedFolders">{!! $icon('heroicon-o-sparkles') !!}<span>Create suggested folders</span></button>
                            <button type="button" class="vxfh-btn" wire:click="startNewFolder">New folder</button>
                        @elseif ($canUploadHere)
                            <button type="button" class="vxfh-btn vxfh-btn--primary" x-on:click="pick()">{!! $icon('heroicon-o-arrow-up-tray') !!}<span>Upload files</span></button>
                        @endif
                    </div>
                </div>
            @else
                @if ($isGrid)
                    @if ($folders->isNotEmpty())
                        <h2 class="vxfh-group">Folders</h2>
                        <div class="vxfh-grid vxfh-grid--folders">
                            @foreach ($folders as $f)
                                @php $fa = $access->folder($f); $key = 'f:'.$f->id; $isSel = in_array($key, $selected, true); @endphp
                                <div wire:key="g{{ $key }}" x-on:contextmenu.prevent="$dispatch('vxfh-menu', '{{ $key }}')" @class(['vxfh-folder', 'is-selected' => $isSel, 'is-archived' => $f->archived_at]) style="--fc: var(--vxfh-{{ $f->color ?: 'violet' }})">
                                    <button type="button" class="vxfh-hit" wire:click="openFolder({{ $f->id }})" aria-label="Open {{ $f->name }}"></button>
                                    <label class="vxfh-check" title="Select"><input type="checkbox" @checked($isSel) wire:click="toggleSelect('{{ $key }}')" aria-label="Select {{ $f->name }}"></label>
                                    <span class="vxfh-folder-icon">{!! $icon('heroicon-s-folder') !!}@if ($fa->manage && ! $f->inherits_permissions && $f->parent_id !== null)<span class="vxfh-folder-lock" title="Has its own access settings">{!! $icon('heroicon-s-lock-closed') !!}</span>@endif</span>
                                    <div class="vxfh-folder-text">
                                        <b>{{ $f->name }}</b>
                                        <small>{{ $f->doc_count }} {{ \Illuminate\Support\Str::plural('file', $f->doc_count) }}@if ($f->child_count) · {{ $f->child_count }} {{ \Illuminate\Support\Str::plural('folder', $f->child_count) }}@endif</small>
                                    </div>
                                    @if (in_array($f->id, $favoriteFolders, true))<span class="vxfh-fav">{!! $icon('heroicon-s-star') !!}</span>@endif
                                    @include('filament.pages.partials.file-hub-menu', ['key' => $key, 'item' => $f, 'abilities' => $fa, 'isDoc' => false, 'icon' => $icon, 'isFav' => in_array($f->id, $favoriteFolders, true)])
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @if ($documents->isNotEmpty())
                        <h2 class="vxfh-group">Files</h2>
                        <div class="vxfh-grid">
                            @foreach ($documents as $d)
                                @php $da = $access->document($d); $key = 'd:'.$d->id; $isSel = in_array($key, $selected, true); $kind = FileTypes::kind($d->extension); @endphp
                                <div wire:key="g{{ $key }}" x-on:contextmenu.prevent="$dispatch('vxfh-menu', '{{ $key }}')" @class(['vxfh-card', 'is-selected' => $isSel, 'is-archived' => $d->archived_at])>
                                    <button type="button" class="vxfh-hit" wire:click="openDocument({{ $d->id }})" aria-label="Open {{ $d->name }}"></button>
                                    <label class="vxfh-check" title="Select"><input type="checkbox" @checked($isSel) wire:click="toggleSelect('{{ $key }}')" aria-label="Select {{ $d->name }}"></label>
                                    <div class="vxfh-thumb vxfh-kind--{{ $kind }}">
                                        <span class="vxfh-thumb-icon">{!! $icon(FileTypes::icon($d->extension)) !!}</span>
                                        @if (in_array(strtolower((string) $d->extension), FileTypes::INLINE_IMAGES, true))
                                            {{-- A small server-made picture, fetched only when the card scrolls into view; the icon shows if it can't load. --}}
                                            <img src="{{ route('file-hub.thumb', ['document' => $d->id, 'version' => $d->current_version_id]) }}" alt="" loading="lazy" decoding="async" fetchpriority="low" width="{{ \App\FileHub\FileHubThumbnails::SIZE }}" height="{{ (int) (\App\FileHub\FileHubThumbnails::SIZE * 0.6) }}" x-data x-on:error="$el.remove()">
                                        @endif
                                        <span class="vxfh-ext">{{ strtoupper($d->extension ?: 'file') }}</span>
                                    </div>
                                    <div class="vxfh-card-text">
                                        <b title="{{ $d->name }}">{{ $d->name }}</b>
                                        <small>{{ FileTypes::humanSize((int) $d->size) }} · {{ $d->updated_at?->diffForHumans(short: true) }}@if (($section !== 'all' || $searching) && ($where = $visibleFolderName($d->folder_id))) · {{ $where }}@endif</small>
                                    </div>
                                    <div class="vxfh-card-flags">
                                        @if ($da->manage && ! $d->inherits_permissions)<span title="Has its own access settings">{!! $icon('heroicon-s-lock-closed') !!}</span>@endif
                                        @if (in_array($d->id, $favoriteDocs, true))<span class="vxfh-fav">{!! $icon('heroicon-s-star') !!}</span>@endif
                                    </div>
                                    @include('filament.pages.partials.file-hub-menu', ['key' => $key, 'item' => $d, 'abilities' => $da, 'isDoc' => true, 'icon' => $icon, 'isFav' => in_array($d->id, $favoriteDocs, true)])
                                </div>
                            @endforeach
                        </div>
                    @endif
                @else
                    <div class="vxfh-table-wrap">
                        <table class="vxfh-table">
                            <thead><tr>
                                <th class="w-10"><input type="checkbox" wire:click="{{ $selectedCount ? 'clearSelection' : 'selectAll' }}" @checked($selectedCount && $selectedCount === $folders->count() + $documents->count()) aria-label="Select all on this page"></th>
                                <th>Name</th><th class="vxfh-col-md">{{ $section === 'all' && ! $searching ? 'Type' : 'Folder' }}</th><th class="vxfh-col-md">Updated</th><th class="vxfh-col-sm text-right">Size</th><th class="w-10"></th>
                            </tr></thead>
                            <tbody>
                                @foreach ($folders as $f)
                                    @php $fa = $access->folder($f); $key = 'f:'.$f->id; $isSel = in_array($key, $selected, true); @endphp
                                    <tr wire:key="l{{ $key }}" x-on:contextmenu.prevent="$dispatch('vxfh-menu', '{{ $key }}')" @class(['is-selected' => $isSel])>
                                        <td><input type="checkbox" @checked($isSel) wire:click="toggleSelect('{{ $key }}')" aria-label="Select {{ $f->name }}"></td>
                                        <td><button type="button" class="vxfh-row-name" wire:click="openFolder({{ $f->id }})"><span class="vxfh-row-icon vxfh-row-icon--folder" style="--fc: var(--vxfh-{{ $f->color ?: 'violet' }})">{!! $icon('heroicon-s-folder') !!}</span><span>{{ $f->name }}</span>@if (in_array($f->id, $favoriteFolders, true)){!! $icon('heroicon-s-star', 'is-star') !!}@endif</button></td>
                                        <td class="vxfh-col-md">Folder</td>
                                        <td class="vxfh-col-md">{{ $f->updated_at?->format('M j, Y') }}</td>
                                        <td class="vxfh-col-sm text-right">{{ $f->doc_count }} {{ \Illuminate\Support\Str::plural('file', $f->doc_count) }}</td>
                                        <td>@include('filament.pages.partials.file-hub-menu', ['key' => $key, 'item' => $f, 'abilities' => $fa, 'isDoc' => false, 'icon' => $icon, 'isFav' => in_array($f->id, $favoriteFolders, true), 'inline' => true])</td>
                                    </tr>
                                @endforeach
                                @foreach ($documents as $d)
                                    @php $da = $access->document($d); $key = 'd:'.$d->id; $isSel = in_array($key, $selected, true); $kind = FileTypes::kind($d->extension); @endphp
                                    <tr wire:key="l{{ $key }}" x-on:contextmenu.prevent="$dispatch('vxfh-menu', '{{ $key }}')" @class(['is-selected' => $isSel])>
                                        <td><input type="checkbox" @checked($isSel) wire:click="toggleSelect('{{ $key }}')" aria-label="Select {{ $d->name }}"></td>
                                        <td><button type="button" class="vxfh-row-name" wire:click="openDocument({{ $d->id }})"><span class="vxfh-row-icon vxfh-kind--{{ $kind }}">{!! $icon(FileTypes::icon($d->extension)) !!}</span><span>{{ $d->name }}</span>@if ($da->manage && ! $d->inherits_permissions){!! $icon('heroicon-s-lock-closed', 'is-lock') !!}@endif @if (in_array($d->id, $favoriteDocs, true)){!! $icon('heroicon-s-star', 'is-star') !!}@endif</button></td>
                                        <td class="vxfh-col-md">{{ $section === 'all' && ! $searching ? FileTypes::label($d->extension) : ($visibleFolderName($d->folder_id) ?? '') }}</td>
                                        <td class="vxfh-col-md"><span title="{{ $d->updated_at?->format('M j, Y g:i A') }}">{{ $d->updated_at?->format('M j, Y') }}</span>@if ($d->updater)<small> by {{ $d->updater->name }}</small>@endif</td>
                                        <td class="vxfh-col-sm text-right">{{ FileTypes::humanSize((int) $d->size) }}</td>
                                        <td>@include('filament.pages.partials.file-hub-menu', ['key' => $key, 'item' => $d, 'abilities' => $da, 'isDoc' => true, 'icon' => $icon, 'isFav' => in_array($d->id, $favoriteDocs, true), 'inline' => true])</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </div>

        @if ($browseLastPage > 1)
            <nav class="flex flex-wrap items-center justify-between gap-3 px-4 pb-4" aria-label="File pages">
                <span class="text-sm text-gray-500 dark:text-gray-400">Showing {{ $browseOffset + 1 }}–{{ $browseOffset + $folders->count() + $documents->count() }} of {{ $browseTotal }} items</span>
                <div class="flex items-center gap-2">
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="goToBrowsePage({{ $browseCurrentPage - 1 }})" @disabled($browseCurrentPage <= 1) wire:loading.attr="disabled">Previous</button>
                    <span class="text-sm">Page {{ $browseCurrentPage }} of {{ $browseLastPage }}</span>
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="goToBrowsePage({{ $browseCurrentPage + 1 }})" @disabled($browseCurrentPage >= $browseLastPage) wire:loading.attr="disabled">Next</button>
                </div>
            </nav>
        @endif

        {{-- Drop zone --}}
        <div class="vxfh-drop" x-show="dragging" x-transition.opacity x-cloak>
            <div x-show="canDrop()">
                {!! $icon('heroicon-o-cloud-arrow-up') !!}
                <b>Drop to upload to {{ $currentFolder?->name ?? 'Files' }}</b>
                <small>Up to {{ $maxUploadMb }} MB per file</small>
            </div>
            <div x-show="!canDrop()">
                {!! $icon('heroicon-o-no-symbol') !!}
                <b>{{ $currentFolder ? 'You can\'t upload to this folder' : ($section === 'all' ? 'Open a folder to upload' : 'Open Files or a folder to upload') }}</b>
            </div>
        </div>
    </main>

    {{-- Upload progress --}}
    <div class="vxfh-uploads" x-show="queue.length" x-transition x-cloak>
        <div class="vxfh-uploads-head">
            <b x-text="active ? `Uploading ${queue.filter(f => f.status !== 'done' && f.status !== 'error').length}…` : `${doneCount} uploaded`"></b>
            <button type="button" class="vxfh-icon-btn" x-show="!active" x-on:click="clear()" aria-label="Close">{!! $icon('heroicon-o-x-mark') !!}</button>
        </div>
        <ul>
            <template x-for="f in queue" :key="f.id">
                <li :class="'is-' + f.status">
                    <div class="vxfh-up-row"><span class="vxfh-up-name" x-text="f.name"></span><small x-text="f.status === 'error' ? f.message : (f.status === 'done' ? 'Done' : size(f.size))"></small></div>
                    <div class="vxfh-up-bar" x-show="f.status === 'uploading' || f.status === 'queued'"><span :style="`width:${f.progress}%`"></span></div>
                </li>
            </template>
        </ul>
    </div>

    {{-- ── Document viewer ─────────────────────────────────── --}}
    @if ($detail)
        @include('filament.pages.partials.file-hub-detail', ['detail' => $detail, 'icon' => $icon, 'favoriteDocs' => $favoriteDocs])
    @endif

    {{-- ── Dialogs ─────────────────────────────────────────── --}}
    @if ($modal)
        @include('filament.pages.partials.file-hub-modal', ['icon' => $icon])
    @endif
</div>
</x-filament-panels::page>
