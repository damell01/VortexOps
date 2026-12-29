@php
    use App\FileHub\FileTypes;
    $d = $detail['doc'];
    $a = $detail['abilities'];
    $isFav = in_array($d->id, $favoriteDocs, true);
    $archived = $d->archived_at !== null || $detail['folderIsArchived'];
    $infoOpen = $detailTab !== 'preview';
    $tabs = ['details' => 'Details', 'versions' => 'Versions', 'activity' => 'Activity'] + ($detail['canChangeAccess'] ? ['access' => 'Access'] : []);
    $where = $d->folder_id === null ? 'Files' : $visibleFolderName($d->folder_id);
    $activityIcons = ['created' => 'heroicon-o-arrow-up-tray', 'version_uploaded' => 'heroicon-o-arrow-path', 'version_restored' => 'heroicon-o-arrow-uturn-left', 'updated' => 'heroicon-o-pencil', 'renamed' => 'heroicon-o-pencil-square', 'moved' => 'heroicon-o-arrows-right-left', 'copied' => 'heroicon-o-document-duplicate', 'archived' => 'heroicon-o-archive-box', 'restored' => 'heroicon-o-arrow-uturn-left', 'permissions_updated' => 'heroicon-o-lock-closed', 'shared' => 'heroicon-o-share', 'downloaded' => 'heroicon-o-arrow-down-tray'];
@endphp
{{--
    The document viewer: a centered window sized to the screen (full screen on
    phones) with the preview in the middle, and the details, versions, activity
    and access in a side panel that opens from Info. Nothing heavy is made until
    the viewer is open: the image or PDF is only requested here, from the inline
    route, for this exact version.
--}}
<div class="vxfh-viewer-wrap" wire:key="viewer-{{ $d->id }}" x-on:keydown.escape.window="$wire.closeDocument()" x-on:dragenter.stop x-on:dragover.prevent.stop x-on:drop.prevent.stop>
    <div class="vxfh-scrim vxfh-scrim--viewer" wire:click="closeDocument"></div>
    <section @class(['vxfh-viewer', 'has-info' => $infoOpen]) role="dialog" aria-modal="true" aria-labelledby="vxfh-viewer-title"
             x-data="fileHubUploader()" data-url="{{ route('file-hub.replace', ['document' => $d->id]) }}" data-can-upload="{{ $a->upload && ! $archived ? '1' : '0' }}"
             data-max-bytes="{{ (int) config('filehub.max_upload_mb', 50) * 1048576 }}" data-allowed="{{ $d->extension }}">
        <input type="file" class="hidden" x-ref="fileInput" x-on:change="picked($event)" accept=".{{ $d->extension }}">
        <header class="vxfh-viewer-head">
            <span class="vxfh-row-icon vxfh-row-icon--lg vxfh-kind--{{ $detail['kind'] }}">{!! $icon(FileTypes::icon($d->extension)) !!}</span>
            <div class="vxfh-viewer-title">
                <h2 id="vxfh-viewer-title" title="{{ $d->name }}">{{ $d->name }}</h2>
                <p>@if ($where){{ $where }} · @endif{{ FileTypes::label($d->extension) }} · {{ FileTypes::humanSize((int) $d->size) }} · version {{ $d->currentVersion?->version_number ?? 1 }}</p>
            </div>
            <div class="vxfh-viewer-actions">
                @if ($detail['downloadUrl'])
                    <a class="vxfh-btn vxfh-btn--primary vxfh-btn--sm" href="{{ $detail['downloadUrl'] }}" download data-no-spa title="Download">{!! $icon('heroicon-o-arrow-down-tray') !!}<span>Download</span></a>
                @endif
                <button type="button" class="vxfh-btn vxfh-btn--sm vxfh-btn--quiet" wire:click="toggleFavorite('d:{{ $d->id }}')" title="{{ $isFav ? 'Remove from Favorites' : 'Add to Favorites' }}" aria-label="{{ $isFav ? 'Remove from Favorites' : 'Add to Favorites' }}">{!! $icon($isFav ? 'heroicon-s-star' : 'heroicon-o-star', $isFav ? 'is-star' : '') !!}<span>{{ $isFav ? 'Favorited' : 'Favorite' }}</span></button>
                @unless ($archived)
                    <button type="button" class="vxfh-btn vxfh-btn--sm vxfh-btn--quiet" wire:click="startShare('d:{{ $d->id }}')" title="Share">{!! $icon('heroicon-o-share') !!}<span>Share</span></button>
                    @if ($a->upload)
                        <button type="button" class="vxfh-btn vxfh-btn--sm vxfh-btn--quiet" x-on:click="pick()" :disabled="active" title="Upload new version">{!! $icon('heroicon-o-arrow-path') !!}<span x-text="active ? `Uploading ${queue[queue.length-1]?.progress ?? 0}%` : 'New version'">New version</span></button>
                    @endif
                @endunless
                @if ($a->manage)
                    @if ($d->archived_at)
                        <button type="button" class="vxfh-btn vxfh-btn--sm vxfh-btn--quiet" wire:click="restore('d:{{ $d->id }}')">{!! $icon('heroicon-o-arrow-uturn-left') !!}<span>Restore</span></button>
                    @elseif (! $archived)
                        @include('filament.pages.partials.file-hub-menu', ['key' => 'd:'.$d->id, 'item' => $d, 'abilities' => $a, 'isDoc' => true, 'icon' => $icon, 'isFav' => $isFav, 'inline' => true, 'noContext' => true])
                    @endif
                @endif
                <button type="button" @class(['vxfh-btn vxfh-btn--sm vxfh-btn--quiet vxfh-viewer-info-btn', 'is-on' => $infoOpen]) wire:click="setDetailTab('{{ $infoOpen ? 'preview' : 'details' }}')" aria-pressed="{{ $infoOpen ? 'true' : 'false' }}" title="Details, versions, activity{{ $detail['canChangeAccess'] ? ' and access' : '' }}">{!! $icon('heroicon-o-information-circle') !!}<span>Info</span></button>
            </div>
            <button type="button" class="vxfh-icon-btn vxfh-viewer-close" wire:click="closeDocument" aria-label="Close">{!! $icon('heroicon-o-x-mark') !!}</button>
        </header>
        <template x-if="queue.some(f => f.status === 'error')">
            <p class="vxfh-alert" x-text="queue.filter(f => f.status === 'error').map(f => f.message).join(' ')"></p>
        </template>
        @if ($archived)
            <p class="vxfh-alert vxfh-alert--muted">{!! $icon('heroicon-o-archive-box') !!} {{ $d->archived_at ? 'This document is archived.' : 'This document is in an archived folder.' }} It keeps its access settings.</p>
        @endif

        <div class="vxfh-viewer-main">
        <div class="vxfh-viewer-stage" wire:loading.class="is-loading" wire:target="closeDocument">
            @php $p = $detail['preview']; @endphp
                @if (! $p || $p['type'] === 'none')
                    <div class="vxfh-noprev">
                        <span class="vxfh-row-icon vxfh-row-icon--xl vxfh-kind--{{ $detail['kind'] }}">{!! $icon(FileTypes::icon($d->extension)) !!}</span>
                        <p>{{ $p['message'] ?? 'There\'s no preview for this file.' }}</p>
                        @if ($detail['downloadUrl'])<a class="vxfh-btn vxfh-btn--primary" href="{{ $detail['downloadUrl'] }}" download data-no-spa>{!! $icon('heroicon-o-arrow-down-tray') !!}<span>Download</span></a>@endif
                    </div>
                @elseif ($p['type'] === 'pdf')
                    <div class="vxfh-pdf" x-data="fileHubPdf(@js($detail['inlineUrl']))" wire:ignore>
                        <div class="vxfh-pdf-bar">
                            <button type="button" class="vxfh-icon-btn" x-on:click="prev()" :disabled="page <= 1" aria-label="Previous page">{!! $icon('heroicon-m-chevron-left') !!}</button>
                            <span class="vxfh-pdf-page"><input type="number" min="1" :max="pages" :value="page" x-on:change="goTo($event.target.value)" aria-label="Page"> of <span x-text="pages || '…'"></span></span>
                            <button type="button" class="vxfh-icon-btn" x-on:click="next()" :disabled="page >= pages" aria-label="Next page">{!! $icon('heroicon-m-chevron-right') !!}</button>
                            <span class="vxfh-pdf-spacer"></span>
                            <button type="button" class="vxfh-icon-btn" x-on:click="zoomOut()" aria-label="Zoom out">{!! $icon('heroicon-m-minus') !!}</button>
                            <button type="button" class="vxfh-pdf-zoom" x-on:click="fit()" x-text="Math.round(zoom * 100) + '%'" title="Fit to width"></button>
                            <button type="button" class="vxfh-icon-btn" x-on:click="zoomIn()" aria-label="Zoom in">{!! $icon('heroicon-m-plus') !!}</button>
                        </div>
                        <div class="vxfh-pdf-stage">
                            <div class="vxfh-spinner" x-show="loading"></div>
                            <p class="vxfh-noprev-msg" x-show="failed" x-cloak>This PDF couldn't be shown here. Download it to open it.</p>
                            <canvas x-ref="canvas" x-show="!failed"></canvas>
                        </div>
                    </div>
                @elseif ($p['type'] === 'image')
                    <div class="vxfh-image" x-data="{ z: 1, loaded: false }">
                        <div class="vxfh-pdf-bar">
                            <span class="vxfh-pdf-spacer"></span>
                            <button type="button" class="vxfh-icon-btn" x-on:click="z = Math.max(.25, z - .25)" aria-label="Zoom out">{!! $icon('heroicon-m-minus') !!}</button>
                            <button type="button" class="vxfh-pdf-zoom" x-on:click="z = 1" x-text="z === 1 ? 'Fit' : Math.round(z * 100) + '%'" title="Fit to the window">Fit</button>
                            <button type="button" class="vxfh-icon-btn" x-on:click="z = Math.min(5, z + .25)" aria-label="Zoom in">{!! $icon('heroicon-m-plus') !!}</button>
                        </div>
                        <div class="vxfh-image-stage" :class="{ 'is-zoomed': z !== 1 }">
                            <div class="vxfh-spinner" x-show="!loaded"></div>
                            <img src="{{ $detail['inlineUrl'] }}" alt="{{ $d->name }}" loading="lazy" decoding="async" x-init="if ($el.complete) loaded = true" x-on:load="loaded = true" x-on:error="loaded = true" :style="z === 1 ? '' : `width:${z * 100}%`">
                        </div>
                    </div>
                @elseif ($p['type'] === 'table')
                    <div class="vxfh-sheet" x-data="{ s: 0 }">
                        @if (count($p['sheets']) > 1 || ($p['more_sheets'] ?? 0))
                            <div class="vxfh-sheet-tabs" role="tablist">
                                @foreach ($p['sheets'] as $i => $sheet)
                                    <button type="button" role="tab" :class="{ 'is-active': s === {{ $i }} }" x-on:click="s = {{ $i }}">{{ $sheet['name'] }}</button>
                                @endforeach
                                @if ($p['more_sheets'] ?? 0)<span>+{{ $p['more_sheets'] }} more in the file</span>@endif
                            </div>
                        @endif
                        @foreach ($p['sheets'] as $i => $sheet)
                            <div x-show="s === {{ $i }}" @if ($i) x-cloak @endif>
                                @if (! $sheet['rows'])
                                    <p class="vxfh-noprev-msg">This sheet is empty.</p>
                                @else
                                    <div class="vxfh-sheet-scroll">
                                        <table>
                                            <thead><tr><th></th>@foreach ($sheet['rows'][0] as $c => $_)<th>{{ \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1) }}</th>@endforeach</tr></thead>
                                            <tbody>
                                                @foreach ($sheet['rows'] as $r => $row)
                                                    <tr><th>{{ $r + 1 }}</th>@foreach ($row as $cell)<td @class(['is-num' => is_numeric(str_replace([',', '$', '%'], '', $cell)) && $cell !== ''])>{{ $cell }}</td>@endforeach</tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    @if ($sheet['truncated'])<p class="vxfh-note">Showing the first {{ count($sheet['rows']) }} rows. Download the file to see the rest.</p>@endif
                                @endif
                            </div>
                        @endforeach
                        <p class="vxfh-note">Read-only preview. Formulas show the values saved in the file.</p>
                    </div>
                @elseif ($p['type'] === 'document')
                    <article class="vxfh-doc">
                        @php
                            $runs = fn (array $runs) => collect($runs)->map(function ($r) {
                                $t = nl2br(e($r['text']));
                                if ($r['bold']) $t = '<strong>'.$t.'</strong>';
                                if ($r['italic']) $t = '<em>'.$t.'</em>';
                                if ($r['underline']) $t = '<u>'.$t.'</u>';
                                return $t;
                            })->join('');
                        @endphp
                        @foreach ($p['blocks'] as $b)
                            @switch($b['type'])
                                @case('h')
                                    <div class="vxfh-doc-h vxfh-doc-h{{ $b['level'] }}" role="heading" aria-level="{{ $b['level'] + 1 }}">{!! $runs($b['runs']) !!}</div>
                                    @break
                                @case('ul')
                                    <ul>@foreach ($b['items'] as $item)<li>{!! $runs($item) !!}</li>@endforeach</ul>
                                    @break
                                @case('table')
                                    <div class="vxfh-sheet-scroll"><table>@foreach ($b['rows'] as $row)<tr>@foreach ($row as $cell)<td>{!! nl2br(e($cell)) !!}</td>@endforeach</tr>@endforeach</table></div>
                                    @break
                                @case('more')
                                    <p class="vxfh-note">The preview stops here. Download the document to read the rest.</p>
                                    @break
                                @default
                                    <p>{!! $b['runs'] ? $runs($b['runs']) : '&nbsp;' !!}</p>
                            @endswitch
                        @endforeach
                        <p class="vxfh-note">Read-only preview. Images and complex layout are left out.</p>
                    </article>
                @elseif ($p['type'] === 'text')
                    <pre class="vxfh-text">{{ $p['text'] }}</pre>
                    @if ($p['truncated'])<p class="vxfh-note">Showing the start of the file. Download it to see the rest.</p>@endif
                @endif
        </div>

        @if ($infoOpen)
        <aside class="vxfh-viewer-info" aria-label="About this document">
            <nav class="vxfh-tabs" role="tablist">
                @foreach ($tabs as $tab => $label)
                    @continue($tab === 'access' && ! $detail['canChangeAccess'] && ! $a->manage)
                    <button type="button" role="tab" aria-selected="{{ $detailTab === $tab ? 'true' : 'false' }}" @class(['is-active' => $detailTab === $tab]) wire:click="setDetailTab('{{ $tab }}')">{{ $label }}</button>
                @endforeach
                <button type="button" class="vxfh-icon-btn vxfh-viewer-info-close" wire:click="setDetailTab('preview')" aria-label="Close info">{!! $icon('heroicon-o-x-mark') !!}</button>
            </nav>
            <div class="vxfh-viewer-info-body" wire:loading.class="is-loading" wire:target="setDetailTab">
            @if ($detailTab === 'details')
                <dl class="vxfh-facts">
                    @if ($where)<div><dt>Folder</dt><dd>{{ $where }}</dd></div>@endif
                    <div><dt>Type</dt><dd>{{ FileTypes::label($d->extension) }} (.{{ $d->extension }})</dd></div>
                    <div><dt>Size</dt><dd>{{ FileTypes::humanSize((int) $d->size) }}</dd></div>
                    <div><dt>Owner</dt><dd>{{ $d->owner?->name ?? '—' }}</dd></div>
                    <div><dt>Added</dt><dd>{{ $d->created_at?->format('M j, Y g:i A') }}</dd></div>
                    <div><dt>Last updated</dt><dd>{{ $d->updated_at?->format('M j, Y g:i A') }}@if ($d->updater) by {{ $d->updater->name }}@endif</dd></div>
                    <div class="is-wide"><dt>Description</dt><dd>{{ $d->description ?: 'No description yet.' }}</dd></div>
                    <div class="is-wide"><dt>Tags</dt><dd>@forelse ($d->tags ?? [] as $tag)<span class="vxfh-tag">{{ $tag }}</span>@empty No tags.@endforelse</dd></div>
                </dl>
                @if ($a->manage && ! $archived)
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="startDetails('d:{{ $d->id }}')">{!! $icon('heroicon-o-pencil') !!}<span>Edit description and tags</span></button>
                @endif

            @elseif ($detailTab === 'versions')
                <ol class="vxfh-versions">
                    @foreach ($detail['versions'] as $v)
                        <li @class(['is-current' => $v->id === $d->current_version_id])>
                            <span class="vxfh-vnum">v{{ $v->version_number }}</span>
                            <div>
                                <b>{{ $v->original_name }}</b>
                                <small>{{ FileTypes::humanSize((int) $v->size) }} · {{ $v->created_at?->format('M j, Y g:i A') }} · {{ $v->uploader?->name ?? 'Unknown' }}</small>
                                @if ($v->note)<p>{{ $v->note }}</p>@endif
                            </div>
                            <div class="vxfh-vactions">
                                @if ($v->id === $d->current_version_id)
                                    <span class="vxfh-chip">Current</span>
                                @elseif ($a->manage && ! $archived)
                                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="startRestoreVersion({{ $v->id }})">Restore</button>
                                @endif
                                @if ($a->download)
                                    <a class="vxfh-icon-btn" href="{{ route('file-hub.download', ['document' => $d->id, 'version' => $v->id]) }}" download data-no-spa aria-label="Download version {{ $v->version_number }}">{!! $icon('heroicon-o-arrow-down-tray') !!}</a>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>

            @elseif ($detailTab === 'activity')
                <ol class="vxfh-activity">
                    @forelse ($detail['activity'] as $act)
                        @php $props = $act->properties?->toArray() ?? []; @endphp
                        <li>
                            <span class="vxfh-act-icon">{!! $icon($activityIcons[$act->event] ?? 'heroicon-o-information-circle') !!}</span>
                            <div>
                                <b>{{ $act->description }}</b>
                                <small>{{ $act->causer?->name ?? 'Someone' }} · {{ $act->created_at?->format('M j, Y g:i A') }}</small>
                                {{-- Move and copy logs store historic folder names without IDs to recheck access. --}}
                                @if (in_array($act->event, ['moved', 'copied'], true) || (! $a->manage && (isset($props['from']) || isset($props['to']))))
                                @elseif (isset($props['from'], $props['to']))<p>{{ $props['from'] }} → {{ $props['to'] }}</p>
                                @elseif (isset($props['to']))<p>To {{ $props['to'] }}</p>
                                @elseif (isset($props['version']) && $act->event !== 'created')<p>Version {{ $props['version'] }}@if (! empty($props['note'])) · {{ $props['note'] }}@endif</p>
                                @elseif (! empty($props['with']))<p>With {{ implode(', ', (array) $props['with']) }}</p>
                                @elseif (! empty($props['roles']) && is_array($props['roles']))<p>{{ collect($props['roles'])->map(fn ($v, $k) => is_string($k) ? $k.': '.$v : $v)->join(', ') }}</p>
                                @endif
                            </div>
                        </li>
                    @empty
                        <li class="vxfh-noprev-msg">No activity yet.</li>
                    @endforelse
                </ol>

            @elseif ($detailTab === 'access' && $detail['matrix'])
                @php $m = $detail['matrix']; @endphp
                <div class="vxfh-access-summary">
                    @if ($m['inherits'])
                        <p>{!! $icon('heroicon-o-arrow-turn-down-right') !!} Follows the access of <b>{{ $m['source'] ?? 'its folder' }}</b>.</p>
                    @else
                        <p>{!! $icon('heroicon-s-lock-closed') !!} {{ $d->folder_id === null ? 'This file is at the top level and has its own access settings.' : 'This document has its own access settings.' }}</p>
                    @endif
                </div>
                @include('filament.pages.partials.file-hub-access-table', ['rows' => $m['rows'], 'roles' => $detail['roles'], 'people' => $detail['matrixPeople'], 'userRows' => $m['users'] ?? []])
                @if ($detail['canChangeAccess'] && ! $archived)
                    <button type="button" class="vxfh-btn vxfh-btn--sm" wire:click="startAccess('d:{{ $d->id }}')">{!! $icon('heroicon-o-pencil') !!}<span>Change access</span></button>
                @endif
                <p class="vxfh-note">Owners and the business owner always keep full control.</p>
            @endif
            </div>
        </aside>
        @endif
        </div>
    </section>
</div>
