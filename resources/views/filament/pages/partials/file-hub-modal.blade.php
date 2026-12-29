@php
    $items = $modalData['items'] ?? collect();
    $first = $items->first();
    $names = $items->count() === 1 ? $first?->name : $items->count().' items';
    $titles = ['folder' => 'New folder', 'upload' => $pendingUploads === 1 ? 'Upload 1 file' : 'Upload '.$pendingUploads.' files', 'rename' => 'Rename', 'details' => $first instanceof \App\Models\FileHubDocument ? 'Description and tags' : 'Description and color', 'move' => 'Move '.$names, 'copy' => 'Copy '.$names, 'share' => 'Share '.$names, 'access' => 'Who can access '.$names, 'archive' => 'Archive '.$names.'?', 'restore-version' => 'Restore an older version?'];
@endphp
<div class="vxfh-modal-wrap" data-dialog="{{ $modal }}" x-data x-on:keydown.escape.window="$wire.closeModal()" x-on:dragenter.stop x-on:drop.prevent.stop>
    <div class="vxfh-scrim" wire:click="closeModal"></div>
    <div @class(['vxfh-modal', 'vxfh-modal--wide' => $modal === 'access' || ($modal === 'upload') || ($modal === 'folder' && ($modalData['canPick'] ?? false)), 'vxfh-modal--confirm' => in_array($modal, ['archive', 'restore-version'], true)]) role="dialog" aria-modal="true" aria-labelledby="vxfh-modal-title">
        <header>
            <h2 id="vxfh-modal-title" @if ($modal === "upload") x-text="pending.length === 1 ? 'Upload 1 file' : 'Upload ' + pending.length + ' files'" @endif>{{ $titles[$modal] ?? '' }}</h2>
            <button type="button" class="vxfh-icon-btn" wire:click="closeModal" aria-label="Close">{!! $icon('heroicon-o-x-mark') !!}</button>
        </header>

        @switch($modal)
            @case('folder')
                <form wire:submit="createFolder" class="vxfh-form">
                    <label><span>Name</span><input type="text" wire:model="formName" maxlength="150" required autofocus placeholder="e.g. Policies"></label>
                    <label><span>Description <small>optional</small></span><textarea wire:model="formDescription" rows="2" maxlength="1000"></textarea></label>
                    <fieldset><legend>Color</legend><div class="vxfh-colors">@foreach ($colors as $c)<label style="--fc: var(--vxfh-{{ $c }})"><input type="radio" wire:model="formColor" value="{{ $c }}"><span aria-label="{{ $c }}"></span></label>@endforeach</div></fieldset>
                    @if ($modalData['canPick'] ?? false)
                        @include('filament.pages.partials.file-hub-picker')
                    @else
                        <p class="vxfh-note">It follows the access of {{ $currentFolder?->name ?? 'its folder' }}.</p>
                    @endif
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary">Create folder</button></footer>
                </form>
                @break

            @case('rename')
                <form wire:submit="saveRename" class="vxfh-form">
                    <label><span>Name</span>
                        <div class="vxfh-input-suffix"><input type="text" wire:model="formName" maxlength="150" required autofocus>@if ($first instanceof \App\Models\FileHubDocument && $first->extension)<span>.{{ $first->extension }}</span>@endif</div>
                    </label>
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary">Rename</button></footer>
                </form>
                @break

            @case('details')
                <form wire:submit="saveDetails" class="vxfh-form">
                    <label><span>Description</span><textarea wire:model="formDescription" rows="3" maxlength="1000"></textarea></label>
                    @if ($first instanceof \App\Models\FileHubDocument)
                        <label><span>Tags <small>separated by commas</small></span><input type="text" wire:model="formTags" placeholder="e.g. policy, 2026, onboarding"></label>
                    @else
                        <fieldset><legend>Color</legend><div class="vxfh-colors">@foreach ($colors as $c)<label style="--fc: var(--vxfh-{{ $c }})"><input type="radio" wire:model="formColor" value="{{ $c }}"><span aria-label="{{ $c }}"></span></label>@endforeach</div></fieldset>
                    @endif
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary">Save</button></footer>
                </form>
                @break

            @case('move')
            @case('copy')
                <form wire:submit="confirmMove" class="vxfh-form">
                    <label><span>{{ $modal === 'copy' ? 'Copy to' : 'Move to' }}</span>
                        <select wire:model.live="moveTarget" required>
                            <option value="">Pick a folder…</option>
                            @foreach ($modalData['targets'] as $t)<option value="{{ $t['id'] }}">{{ $t['path'] }}</option>@endforeach
                        </select>
                    </label>
                    @if ($modal === 'move' && ($modalData['impact'] ?? collect())->isNotEmpty())
                        <div class="vxfh-impact">
                            <b>{!! $icon('heroicon-o-exclamation-triangle') !!} This changes who can see {{ $items->count() === 1 ? 'it' : 'some of these' }}</b>
                            <ul>
                                @foreach ($modalData['impact'] as $imp)
                                    <li><b>{{ $imp['name'] }}</b>@if ($imp['gained']) · would open to {{ implode(', ', $imp['gained']) }}@endif @if ($imp['lost']) · would close to {{ implode(', ', $imp['lost']) }}@endif</li>
                                @endforeach
                            </ul>
                            <label class="vxfh-switch"><input type="checkbox" wire:model.live="keepAccess"><span>Keep today's access, so nobody new can see {{ $items->count() === 1 ? 'it' : 'them' }}</span></label>
                        </div>
                    @endif
                    @if ($modal === 'move' && $moveTarget === \App\Filament\Pages\FileHub::MOVE_TO_TOP)<p class="vxfh-note">At the top level {{ $items->count() === 1 ? 'it keeps' : 'they keep' }} exactly the access {{ $items->count() === 1 ? 'it has' : 'they have' }} now.</p>@endif
                    @if ($modal === 'copy')<p class="vxfh-note">The copy follows the access of the folder you pick.</p>@endif
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary" @disabled(! $moveTarget)>{{ $modal === 'copy' ? 'Copy' : 'Move' }}</button></footer>
                </form>
                @break

            @case('share')
                <form wire:submit="confirmShare" class="vxfh-form">
                    <p class="vxfh-note">Sharing points people to this document and adds it to their Shared with me. It doesn't change access, so only people who can already open it are listed.</p>
                    <div class="vxfh-people">
                        @forelse ($modalData['people'] ?? [] as $person)
                            <label wire:key="p-{{ $person->id }}"><input type="checkbox" wire:model="shareWith" value="{{ $person->id }}"><span class="vxfh-avatar">{{ \Illuminate\Support\Str::of($person->name)->explode(' ')->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->join('') }}</span><span>{{ $person->name }}</span></label>
                        @empty
                            <p class="vxfh-noprev-msg">Nobody else can open this document yet.</p>
                        @endforelse
                    </div>
                    <label><span>Message <small>optional</small></span><textarea wire:model="shareMessage" rows="2" maxlength="500"></textarea></label>
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary">Share</button></footer>
                </form>
                @break

            @case('upload')
                <form wire:submit="confirmUpload" class="vxfh-form">
                    <div class="vxfh-pending">
                        <template x-for="item in pending" :key="item.id">
                            <div>
                                {!! $icon('heroicon-o-document-text') !!}
                                <span><b x-text="item.name"></b><small x-text="item.size >= 1048576 ? (item.size / 1048576).toFixed(1) + ' MB' : Math.ceil(item.size / 1024) + ' KB'"></small></span>
                                <button type="button" class="vxfh-icon-btn" :aria-label="'Remove ' + item.name" x-on:click="pending = pending.filter(f => f.id !== item.id); if (!pending.length) $wire.closeModal()">{!! $icon('heroicon-o-x-mark') !!}</button>
                            </div>
                        </template>
                    </div>
                    <div class="vxfh-destination">Destination <b>{!! $icon('heroicon-o-folder') !!} {{ $currentFolder?->name ?? 'Files' }}</b></div>
                    @include('filament.pages.partials.file-hub-picker')
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary" wire:loading.attr="disabled">{!! $icon('heroicon-o-arrow-up-tray') !!}<span>Upload</span></button></footer>
                </form>
                @break

            @case('access')
                <form wire:submit="saveAccess" class="vxfh-form">
                    @if ($modalData['atTop'] ?? false)
                        <p class="vxfh-note">{{ $first instanceof \App\Models\FileHubFolder ? 'A top-level folder sets the access its subfolders and files follow, unless they get their own.' : 'This file is at the top level, so it has its own access.' }}</p>
                    @endif
                    @include('filament.pages.partials.file-hub-picker')
                    <ul class="vxfh-legend">
                        @foreach (\App\FileHub\FileHubService::LEVELS as $level => $label)<li><b>{{ $label }}</b>{{ ['view' => 'see it and its preview', 'download' => 'also save a copy', 'upload' => 'also add files and new versions', 'manage' => 'also rename, move, archive and change access'][$level] }}</li>@endforeach
                    </ul>
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="submit" class="vxfh-btn vxfh-btn--primary">Save access</button></footer>
                </form>
                @break
            @case('archive')
                <div class="vxfh-form">
                    <div class="vxfh-confirm">
                        <span class="vxfh-confirm-icon">{!! $icon('heroicon-o-archive-box') !!}</span>
                        <p>{{ $items->count() === 1 ? 'It moves to Archived and keeps its access settings.' : 'They move to Archived and keep their access settings.' }} Anyone who manages {{ $items->count() === 1 ? 'it' : 'them' }} can restore {{ $items->count() === 1 ? 'it' : 'them' }} later.</p>
                    </div>
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="button" class="vxfh-btn vxfh-btn--danger" wire:click="confirmArchive" wire:loading.attr="disabled" autofocus>Archive</button></footer>
                </div>
                @break

            @case('restore-version')
                @php $restoring = $first instanceof \App\Models\FileHubDocument ? $first->versions()->whereKey($confirmVersion)->first() : null; @endphp
                <div class="vxfh-form">
                    <div class="vxfh-confirm">
                        <span class="vxfh-confirm-icon">{!! $icon('heroicon-o-arrow-uturn-left') !!}</span>
                        <p>Version {{ $restoring?->version_number }} of {{ $first?->name }} becomes the current version. The current one stays in the history, so nothing is lost.</p>
                    </div>
                    <footer><button type="button" class="vxfh-btn" wire:click="closeModal">Cancel</button><button type="button" class="vxfh-btn vxfh-btn--primary" wire:click="confirmRestoreVersion" wire:loading.attr="disabled" autofocus>Restore version {{ $restoring?->version_number }}</button></footer>
                </div>
                @break
        @endswitch
    </div>
</div>
