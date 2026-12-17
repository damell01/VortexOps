<?php

namespace App\Filament\Pages;

use App\FileHub\FileHubAccess;
use App\FileHub\FileHubException;
use App\FileHub\FileHubPreview;
use App\FileHub\FileHubRoles;
use App\FileHub\FileHubService;
use App\FileHub\FileTypes;
use App\Models\FileHubDocument;
use App\Models\FileHubFavorite;
use App\Models\FileHubFolder;
use App\Models\FileHubShare;
use App\Models\FileHubVersion;
use App\Models\User;
use App\Support\AdminModules;
use App\Support\NavVisibility;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Spatie\Activitylog\Models\Activity;

/**
 * File Hub: company documents in folders. Everything the page shows comes
 * from FileHubAccess, and every change goes through FileHubService, which
 * checks the person's access again on the server. Hiding a button here is
 * only a convenience.
 */
class FileHub extends Page
{
    protected static ?string $title = 'File Hub';
    protected static ?string $slug = 'file-hub';
    protected static bool $shouldRegisterNavigation = false;

    public const SECTIONS = ['all' => 'All files', 'recent' => 'Recent', 'favorites' => 'Favorites', 'shared' => 'Shared with me', 'archived' => 'Archived'];

    #[Url(except: 'all')]
    public string $section = 'all';

    #[Url(except: null)]
    public ?int $folder = null;

    #[Url(except: null)]
    public ?int $doc = null;

    #[Url(except: '')]
    public string $q = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: 'name')]
    public string $sort = 'name';

    #[Url(except: 'grid')]
    public string $view = 'grid';

    public string $detailTab = 'preview';

    /** @var list<string> keys like "d:12" or "f:3" */
    public array $selected = [];

    // Modal state
    public ?string $modal = null;
    /** @var list<string> */
    public array $modalTargets = [];
    public string $formName = '';
    public string $formDescription = '';
    public string $formColor = 'violet';
    public string $formTags = '';
    public ?int $moveTarget = null;
    public bool $keepAccess = true;
    public ?int $confirmVersion = null;
    /** @var list<int> */
    public array $shareWith = [];
    public string $shareMessage = '';
    public bool $accessInherit = true;
    /** @var array<int|string, array{view?: bool, download?: bool, upload?: bool, manage?: bool}> */
    public array $accessRows = [];

    public function getHeading(): string { return ''; }

    public function getTitle(): string { return 'File Hub'; }

    public function getView(): string { return 'filament.pages.file-hub'; }

    /** Hidden until the owner turns the module on. The owner always sees it, to try it first. */
    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User) return false;
        if (! AdminModules::isEnabled('files')) return $user->isOwner();

        return ! NavVisibility::isHiddenForUser(static::class, $user);
    }

    public function mount(): void
    {
        if (! array_key_exists($this->section, self::SECTIONS)) $this->section = 'all';
        if (! in_array($this->view, ['grid', 'list'], true)) $this->view = 'grid';
        if ($this->folder && ! $this->safeFolder($this->folder)) $this->folder = null;
        if ($this->doc && ! $this->safeDocument($this->doc)) $this->doc = null;
    }

    // ── Navigation ─────────────────────────────────────────────────────

    public function openSection(string $section): void
    {
        $this->section = array_key_exists($section, self::SECTIONS) ? $section : 'all';
        $this->folder = null;
        $this->resetBrowse();
    }

    public function openFolder(?int $id): void
    {
        $this->section = 'all';
        $this->folder = $id && $this->safeFolder($id) ? $id : null;
        $this->resetBrowse();
    }

    public function openDocument(int $id): void
    {
        $doc = $this->safeDocument($id);
        if (! $doc) { $this->toast('That document doesn\'t exist or you can\'t open it.', 'danger'); return; }
        $this->doc = $doc->id;
        $this->detailTab = FileTypes::previewable($doc->extension) ? 'preview' : 'details';
        $this->services()->recordView($this->user(), $doc);
    }

    public function closeDocument(): void { $this->doc = null; }

    public function setDetailTab(string $tab): void
    {
        $this->detailTab = in_array($tab, ['preview', 'details', 'versions', 'activity', 'access'], true) ? $tab : 'preview';
    }

    public function setView(string $view): void { $this->view = $view === 'list' ? 'list' : 'grid'; }

    public function updatedQ(): void { $this->selected = []; }

    public function updatedType(): void { $this->selected = []; }

    public function clearFilters(): void { $this->q = ''; $this->type = ''; }

    private function resetBrowse(): void
    {
        $this->selected = [];
        $this->doc = null;
        $this->q = '';
    }

    // ── Selection ──────────────────────────────────────────────────────

    public function toggleSelect(string $key): void
    {
        if (! preg_match('/^[df]:\d+$/', $key)) return;
        $this->selected = in_array($key, $this->selected, true)
            ? array_values(array_diff($this->selected, [$key]))
            : [...$this->selected, $key];
    }

    public function selectAll(): void
    {
        $data = $this->browseData();
        $this->selected = [...$data['folders']->map(fn ($f) => 'f:'.$f->id), ...$data['documents']->map(fn ($d) => 'd:'.$d->id)];
    }

    public function clearSelection(): void { $this->selected = []; }

    // ── Folders ────────────────────────────────────────────────────────

    public function startNewFolder(): void
    {
        $this->resetForm();
        $this->modal = 'folder';
    }

    public function createFolder(): void
    {
        $this->attempt(function () {
            $folder = $this->services()->createFolder($this->user(), $this->folder, $this->formName, $this->formDescription ?: null);
            if ($this->formColor !== 'violet') $this->services()->updateFolderDetails($this->user(), $folder, $folder->description, $this->formColor);
            $this->closeModal();
            $this->toast('Folder '.$folder->name.' created.');
        });
    }

    public function createSuggestedFolders(): void
    {
        $this->attempt(function () {
            $made = $this->services()->createSuggestedFolders($this->user());
            $this->toast($made ? "Added {$made} folders. Check who can see each one under Access." : 'Those folders are already here.');
        });
    }

    // ── Item actions (single or bulk) ──────────────────────────────────

    public function startRename(string $key): void
    {
        $item = $this->resolve($key);
        if (! $item) return;
        $this->resetForm();
        $this->modalTargets = [$key];
        $this->formName = $item instanceof FileHubDocument ? pathinfo($item->name, PATHINFO_FILENAME) : $item->name;
        $this->modal = 'rename';
    }

    public function saveRename(): void
    {
        $this->attempt(function () {
            $item = $this->resolve($this->modalTargets[0] ?? '');
            if (! $item) return;
            $this->services()->rename($this->user(), $item, $this->formName);
            $this->closeModal();
            $this->toast('Renamed.');
        });
    }

    public function startDetails(string $key): void
    {
        $item = $this->resolve($key);
        if (! $item) return;
        $this->resetForm();
        $this->modalTargets = [$key];
        $this->formDescription = (string) $item->description;
        if ($item instanceof FileHubDocument) $this->formTags = implode(', ', $item->tags ?? []);
        else $this->formColor = $item->color ?: 'violet';
        $this->modal = 'details';
    }

    public function saveDetails(): void
    {
        $this->attempt(function () {
            $item = $this->resolve($this->modalTargets[0] ?? '');
            if (! $item) return;
            if ($item instanceof FileHubDocument) {
                $tags = collect(explode(',', $this->formTags))->map(fn ($t) => trim($t))->filter()->unique()->take(12)->values()->all();
                $this->services()->updateDetails($this->user(), $item, $this->formDescription ?: null, $tags);
            } else {
                $this->services()->updateFolderDetails($this->user(), $item, $this->formDescription ?: null, $this->formColor);
            }
            $this->closeModal();
            $this->toast('Saved.');
        });
    }

    /** @param list<string>|string|null $keys */
    public function startMove(array|string|null $keys = null, bool $copy = false): void
    {
        $keys = $this->targetsFrom($keys);
        if (! $keys) return;
        $this->resetForm();
        $this->modalTargets = $keys;
        $this->moveTarget = null;
        $this->keepAccess = true;
        $this->modal = $copy ? 'copy' : 'move';
    }

    public function confirmMove(): void
    {
        $this->attempt(function () {
            if (! $this->moveTarget) throw new FileHubException('Pick a folder.');
            $done = 0;
            foreach ($this->modalTargets as $key) {
                $item = $this->resolve($key);
                if (! $item) continue;
                if ($this->modal === 'copy') {
                    if (! $item instanceof FileHubDocument) continue;
                    $this->services()->copy($this->user(), $item, $this->moveTarget);
                } else {
                    $this->services()->move($this->user(), $item, $this->moveTarget, $this->keepAccess);
                }
                $done++;
            }
            $verb = $this->modal === 'copy' ? 'Copied' : 'Moved';
            $this->closeModal();
            $this->selected = [];
            $this->toast($done === 1 ? "{$verb} 1 item." : "{$verb} {$done} items.");
        });
    }

    /** Asks in the page's own dialog before archiving, never with a browser dialog. */
    public function startArchive(array|string|null $keys = null): void
    {
        $keys = $this->targetsFrom($keys);
        if (! $keys) return;
        $this->resetForm();
        $this->modalTargets = $keys;
        $this->modal = 'archive';
    }

    public function confirmArchive(): void
    {
        $keys = $this->modalTargets;
        $this->closeModal();
        $this->archive($keys);
    }

    /** @param list<string>|string|null $keys */
    public function archive(array|string|null $keys = null): void
    {
        $this->attempt(function () use ($keys) {
            $done = 0;
            foreach ($this->targetsFrom($keys) as $key) {
                if ($item = $this->resolve($key)) { $this->services()->archive($this->user(), $item); $done++; }
            }
            $this->selected = [];
            if ($this->doc && in_array('d:'.$this->doc, (array) $keys, true)) $this->doc = null;
            $this->toast($done === 1 ? 'Archived. You can restore it from Archived.' : "Archived {$done} items. You can restore them from Archived.");
        });
    }

    /** @param list<string>|string|null $keys */
    public function restore(array|string|null $keys = null): void
    {
        $this->attempt(function () use ($keys) {
            $done = 0;
            foreach ($this->targetsFrom($keys) as $key) {
                if ($item = $this->resolve($key, true)) { $this->services()->restore($this->user(), $item); $done++; }
            }
            $this->selected = [];
            $this->toast($done === 1 ? 'Restored.' : "Restored {$done} items.");
        });
    }

    public function toggleFavorite(string $key): void
    {
        $this->attempt(function () use ($key) {
            $item = $this->resolve($key, true);
            if (! $item) return;
            $on = $this->services()->toggleFavorite($this->user(), $item);
            $this->toast($on ? 'Added to Favorites.' : 'Removed from Favorites.');
        });
    }

    public function startShare(string $key): void
    {
        $item = $this->resolve($key);
        if (! $item instanceof FileHubDocument) return;
        $this->resetForm();
        $this->modalTargets = [$key];
        $this->modal = 'share';
    }

    public function confirmShare(): void
    {
        $this->attempt(function () {
            $doc = $this->resolve($this->modalTargets[0] ?? '');
            if (! $doc instanceof FileHubDocument) return;
            if (! $this->shareWith) throw new FileHubException('Pick at least one person.');
            $result = $this->services()->share($this->user(), $doc, array_map('intval', $this->shareWith), $this->shareMessage ?: null);
            $this->closeModal();
            $msg = $result['shared'] ? 'Shared with '.implode(', ', $result['shared']).'.' : 'Nobody was added.';
            if ($result['skipped']) $msg .= ' Not shared with '.implode(', ', $result['skipped']).', who can\'t open it.';
            $this->toast($msg, $result['skipped'] ? 'warning' : 'success');
        });
    }

    public function startAccess(string $key): void
    {
        $item = $this->resolve($key);
        if (! $item || ! $this->services()->canChangeAccess($this->user(), $item)) {
            $this->toast('You can\'t change who has access to this.', 'danger');
            return;
        }
        $this->resetForm();
        $matrix = $this->services()->permissionMatrix($this->user(), $item);
        $this->modalTargets = [$key];
        $this->accessInherit = $matrix['inherits'];
        $this->accessRows = [];
        foreach (FileHubRoles::assignable() as $role) {
            $row = $matrix['rows'][$role->id] ?? [];
            $this->accessRows[$role->id] = [
                'view' => (bool) ($row['view'] ?? false), 'download' => (bool) ($row['download'] ?? false),
                'upload' => (bool) ($row['upload'] ?? false), 'manage' => (bool) ($row['manage'] ?? false),
            ];
        }
        $this->modal = 'access';
    }

    /** Keeps the matrix consistent as boxes are ticked: manage implies the rest, and nothing works without view. */
    public function updatedAccessRows(mixed $value, string $key): void
    {
        [$roleId, $flag] = array_pad(explode('.', $key, 2), 2, null);
        if (! isset($this->accessRows[$roleId])) return;
        $row = &$this->accessRows[$roleId];
        if ($value) {
            if ($flag === 'manage') $row = ['view' => true, 'download' => true, 'upload' => true, 'manage' => true];
            elseif (in_array($flag, ['download', 'upload'], true)) $row['view'] = true;
        } elseif ($flag === 'view') {
            $row = ['view' => false, 'download' => false, 'upload' => false, 'manage' => false];
        } elseif (in_array($flag, ['download', 'upload'], true)) {
            $row['manage'] = false;
        }
    }

    public function saveAccess(): void
    {
        $this->attempt(function () {
            $item = $this->resolve($this->modalTargets[0] ?? '');
            if (! $item) return;
            $this->services()->setPermissions($this->user(), $item, $this->accessInherit, $this->accessRows);
            $this->closeModal();
            $this->toast('Access saved.');
        });
    }

    public function startRestoreVersion(int $versionId): void
    {
        if (! $this->doc) return;
        $this->resetForm();
        $this->modalTargets = ['d:'.$this->doc];
        $this->confirmVersion = $versionId;
        $this->modal = 'restore-version';
    }

    public function confirmRestoreVersion(): void
    {
        $versionId = $this->confirmVersion;
        $this->closeModal();
        if ($versionId) $this->restoreVersion($versionId);
    }

    public function restoreVersion(int $versionId): void
    {
        $this->attempt(function () use ($versionId) {
            $doc = $this->doc ? $this->safeDocument($this->doc) : null;
            if (! $doc) return;
            $v = $this->services()->restoreVersion($this->user(), $doc, $versionId);
            $this->toast('Restored as version '.$v->version_number.'.');
        });
    }

    public function closeModal(): void
    {
        $this->modal = null;
        $this->modalTargets = [];
        $this->confirmVersion = null;
        $this->resetErrorBag();
    }

    /** Called by the uploader once its files are in. */
    public function uploadsFinished(int $count, int $failed = 0): void
    {
        if ($count > 0) $this->toast($count === 1 ? 'Uploaded 1 file.' : "Uploaded {$count} files.");
        if ($failed > 0) $this->toast($failed === 1 ? '1 file wasn\'t uploaded.' : "{$failed} files weren't uploaded.", 'warning');
    }

    // ── Data for the view ──────────────────────────────────────────────

    protected function getViewData(): array
    {
        $user = $this->user();
        $access = FileHubAccess::for($user);
        $folder = $this->folder ? $this->safeFolder($this->folder) : null;
        $data = $this->browseData();

        $favorites = FileHubFavorite::where('user_id', $user->id)->get(['document_id', 'folder_id']);
        $folderAbilities = $folder ? $access->folder($folder) : null;

        return [
            ...$data,
            'access' => $access,
            'currentFolder' => $folder,
            'folderAbilities' => $folderAbilities,
            'canUploadHere' => $this->section === 'all' && $folder && ! $access->folderIsArchived($folder->id) && $folderAbilities?->upload,
            'canAddFolderHere' => $this->section === 'all' && ($folder ? (! $access->folderIsArchived($folder->id) && ($folderAbilities->upload || $folderAbilities->manage)) : $access->canCreateRootFolders()),
            'canChangeFolderAccess' => $folder ? $this->services()->canChangeAccess($user, $folder) : false,
            'breadcrumbs' => $folder ? $this->breadcrumbs($folder->id) : [],
            'tree' => $this->tree(),
            'favoriteDocs' => $favorites->pluck('document_id')->filter()->map(fn ($id) => (int) $id)->all(),
            'favoriteFolders' => $favorites->pluck('folder_id')->filter()->map(fn ($id) => (int) $id)->all(),
            'typeOptions' => FileTypes::filterOptions(),
            'detail' => $this->detailData(),
            'modalData' => $this->modalData(),
            'maxUploadMb' => (int) config('filehub.max_upload_mb', 50),
            'allowedExtensions' => config('filehub.allowed_extensions', []),
            'colors' => FileHubService::FOLDER_COLORS,
            'isEmptyHub' => ! FileHubFolder::query()->exists(),
            'canCreateRoot' => $access->canCreateRootFolders(),
            'visibleFolderName' => $this->visibleFolderNameLookup(),
        ];
    }

    /** @return array{folders: Collection, documents: Collection, heading: string, searching: bool} */
    private function browseData(): array
    {
        $user = $this->user();
        $access = FileHubAccess::for($user);
        $term = trim($this->q);
        $searching = $term !== '';
        $archived = $this->section === 'archived';

        $docs = $access->documentQuery($archived)->with(['currentVersion:id,version_number', 'folder:id,name', 'updater:id,name']);
        $folders = collect();

        switch ($this->section) {
            case 'recent':
                $docs->join('file_hub_recent_views as rv', fn ($j) => $j->on('rv.document_id', '=', 'file_hub_documents.id')->where('rv.user_id', $user->id))
                    ->select('file_hub_documents.*', 'rv.viewed_at')->orderByDesc('rv.viewed_at')->limit(60);
                $heading = 'Recent';
                break;
            case 'favorites':
                $favDocs = FileHubFavorite::where('user_id', $user->id)->whereNotNull('document_id')->pluck('document_id');
                $docs->whereIn('file_hub_documents.id', $favDocs->all() ?: [0]);
                $favFolders = FileHubFavorite::where('user_id', $user->id)->whereNotNull('folder_id')->pluck('folder_id')->map(fn ($id) => (int) $id)->all();
                $folders = $this->foldersByIds(array_values(array_intersect($favFolders, $access->viewableFolderIds())));
                $heading = 'Favorites';
                break;
            case 'shared':
                $docs->whereIn('file_hub_documents.id', FileHubShare::where('shared_with', $user->id)->select('document_id'));
                $heading = 'Shared with me';
                break;
            case 'archived':
                $archivedFolderIds = array_keys(array_filter($access->folderTree(), fn ($f) => $access->folderIsArchived($f->id)));
                $docs->where(fn (Builder $w) => $w->whereNotNull('file_hub_documents.archived_at')->orWhereIn('file_hub_documents.folder_id', $archivedFolderIds ?: [0]));
                // Only the top archived folder of each archived branch, and only ones this person can see.
                $visible = array_flip($access->viewableFolderIds(true));
                $folders = $this->foldersByIds(array_values(array_filter(array_keys($access->folderTree()), function ($id) use ($access, $visible) {
                    $f = $access->folderTree()[$id];
                    return $f->archived_at !== null && isset($visible[$id]) && ! ($f->parent_id && $access->folderIsArchived($f->parent_id));
                })));
                $heading = 'Archived';
                break;
            default:
                $heading = $this->folder ? ($access->folderTree()[$this->folder]->name ?? 'All files') : 'All files';
                if ($searching) {
                    // Search reaches the open folder and everything under it, or everywhere.
                    $scope = $this->folder ? [$this->folder, ...$access->descendantIds($this->folder)] : null;
                    if ($scope) $docs->whereIn('file_hub_documents.folder_id', $scope);
                    $visible = $access->viewableFolderIds();
                    $folderIds = array_values(array_filter($visible, fn ($id) => ! $scope || (in_array($id, $scope, true) && $id !== $this->folder)));
                    $folders = $this->foldersByIds($folderIds)->filter(fn ($f) => mb_stripos($f->name, $term) !== false)->values();
                } else {
                    $docs->where('file_hub_documents.folder_id', $this->folder ?? 0);
                    $visible = array_flip($access->viewableFolderIds());
                    $children = array_values(array_filter(array_keys($access->folderTree()), fn ($id) => isset($visible[$id]) && $access->folderTree()[$id]->parent_id === $this->folder));
                    $folders = $this->foldersByIds($children);
                }
        }

        if ($searching) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)).'%';
            $visibleForSearch = array_flip($access->viewableFolderIds($archived));
            $matchingFolders = array_keys(array_filter($access->folderTree(), fn ($f) => isset($visibleForSearch[$f->id]) && mb_stripos($f->name, $term) !== false));
            $docs->where(fn (Builder $w) => $w->whereRaw('lower(file_hub_documents.name) like ?', [$like])
                ->orWhereRaw('lower(coalesce(file_hub_documents.description, \'\')) like ?', [$like])
                ->orWhereRaw($this->tagsText().' like ?', [$like])
                ->orWhereIn('file_hub_documents.folder_id', $matchingFolders ?: [0]));
        }

        if ($this->type !== '' && array_key_exists($this->type, FileTypes::filterOptions())) {
            if ($this->type === 'other') {
                $known = collect(array_keys(FileTypes::filterOptions()))->reject(fn ($k) => $k === 'other')->flatMap(fn ($k) => FileTypes::extensionsFor($k))->all();
                $docs->whereNotIn('file_hub_documents.extension', $known);
            } else {
                $docs->whereIn('file_hub_documents.extension', FileTypes::extensionsFor($this->type));
            }
            if ($this->type !== '') $folders = collect();
        }

        if ($this->section !== 'recent') {
            match ($this->sort) {
                'updated' => $docs->orderByDesc('file_hub_documents.updated_at'),
                'size' => $docs->orderByDesc('file_hub_documents.size'),
                'type' => $docs->orderBy('file_hub_documents.extension')->orderBy('file_hub_documents.name'),
                default => $docs->orderBy('file_hub_documents.name'),
            };
            $docs->limit(500);
        }

        $documents = $docs->get();
        $folders = match ($this->sort) {
            'updated' => $folders->sortByDesc('updated_at')->values(),
            default => $folders->sortBy(fn ($f) => mb_strtolower($f->name))->values(),
        };

        return ['folders' => $folders, 'documents' => $documents, 'heading' => $heading, 'searching' => $searching];
    }

    /** @param list<int> $ids */
    private function foldersByIds(array $ids): Collection
    {
        if (! $ids) return collect();
        $folders = FileHubFolder::query()->whereIn('id', $ids)->get();
        $access = FileHubAccess::for($this->user());
        $docCounts = $access->documentQuery($this->section === 'archived')->whereIn('folder_id', $ids)
            ->selectRaw('folder_id, count(*) as n')->groupBy('folder_id')->pluck('n', 'folder_id');
        $visible = array_flip($access->viewableFolderIds($this->section === 'archived'));
        $childCounts = collect($access->folderTree())->filter(fn ($f) => $f->parent_id && isset($visible[$f->id]))->countBy('parent_id');

        return $folders->each(function (FileHubFolder $f) use ($docCounts, $childCounts) {
            $f->setAttribute('doc_count', (int) ($docCounts[$f->id] ?? 0));
            $f->setAttribute('child_count', (int) ($childCounts[$f->id] ?? 0));
        });
    }

    /** Folder names only for folders this person can open; null for any other. */
    private function visibleFolderNameLookup(): \Closure
    {
        $access = FileHubAccess::for($this->user());
        $visible = array_flip($access->viewableFolderIds(true));
        $tree = $access->folderTree();

        return fn (?int $id) => $id && isset($visible[$id]) ? ($tree[$id]->name ?? null) : null;
    }

    /** @return list<array{id: int, name: string}> */
    private function breadcrumbs(int $folderId): array
    {
        $access = FileHubAccess::for($this->user());
        $tree = $access->folderTree();
        $crumbs = [];
        foreach (array_reverse($access->ancestorIds($folderId)) as $id) {
            // A parent this person cannot open is left out entirely: no name, no placeholder.
            if ($access->folder($id)->view) $crumbs[] = ['id' => $id, 'name' => $tree[$id]->name];
        }

        return $crumbs;
    }

    /** The sidebar tree: visible, unarchived folders, nested. */
    private function tree(): array
    {
        $access = FileHubAccess::for($this->user());
        $visible = array_flip($access->viewableFolderIds());
        $byParent = [];
        foreach ($access->folderTree() as $f) {
            if (! isset($visible[$f->id])) continue;
            // A folder whose parent is hidden from this person shows at the top level.
            $parent = $f->parent_id && isset($visible[$f->parent_id]) ? $f->parent_id : 0;
            $byParent[$parent][] = $f;
        }
        $open = $this->folder ? array_flip($access->ancestorIds($this->folder)) : [];
        $build = function (int $parent, int $depth) use (&$build, $byParent, $open) {
            return collect($byParent[$parent] ?? [])->sortBy(fn ($f) => mb_strtolower($f->name))->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'color' => $f->color, 'depth' => $depth,
                'open' => isset($open[$f->id]), 'children' => $depth < 6 ? $build($f->id, $depth + 1) : [],
            ])->values()->all();
        };

        return $build(0, 0);
    }

    private function detailData(): ?array
    {
        if (! $this->doc) return null;
        $doc = $this->safeDocument($this->doc, true);
        if (! $doc) return null;
        $user = $this->user();
        $abilities = FileHubAccess::for($user)->document($doc);
        $doc->loadMissing(['currentVersion.uploader:id,name', 'folder:id,name', 'owner:id,name', 'updater:id,name']);
        $version = $doc->currentVersion;

        return [
            'doc' => $doc,
            'abilities' => $abilities,
            'kind' => FileTypes::kind($doc->extension),
            'preview' => $version && $this->detailTab === 'preview' ? app(FileHubPreview::class)->for($version) : null,
            'inlineUrl' => route('file-hub.inline', ['document' => $doc->id]),
            'downloadUrl' => $abilities->download ? route('file-hub.download', ['document' => $doc->id]) : null,
            'versions' => $this->detailTab === 'versions' ? FileHubVersion::where('document_id', $doc->id)->with('uploader:id,name')->orderByDesc('version_number')->get() : collect(),
            'activity' => $this->detailTab === 'activity' ? $this->activityFor($doc) : collect(),
            'matrix' => $this->detailTab === 'access' && ($canChange = $this->services()->canChangeAccess($user, $doc)) ? $this->services()->permissionMatrix($user, $doc) : null,
            'canChangeAccess' => $canChange ?? $this->services()->canChangeAccess($user, $doc),
            'folderIsArchived' => FileHubAccess::for($user)->folderIsArchived((int) $doc->folder_id),
            'roles' => FileHubRoles::assignable(),
        ];
    }

    private function activityFor(FileHubDocument $doc): Collection
    {
        return Activity::query()->where('log_name', FileHubService::LOG)
            ->where('subject_type', $doc->getMorphClass())->where('subject_id', $doc->id)
            ->with('causer')->latest('id')->limit(100)->get();
    }

    private function modalData(): array
    {
        if (! $this->modal) return [];
        $user = $this->user();
        $access = FileHubAccess::for($user);
        $items = collect($this->modalTargets)->map(fn ($k) => $this->resolve($k, true))->filter()->values();

        $data = ['items' => $items];

        if (in_array($this->modal, ['move', 'copy'], true)) {
            // Folders this person can put things into, excluding the moved folders and what sits inside them.
            $excluded = [];
            foreach ($items as $item) {
                if ($item instanceof FileHubFolder) $excluded = [...$excluded, $item->id, ...$access->descendantIds($item->id)];
            }
            $excluded = array_flip($excluded);
            $tree = $access->folderTree();
            $targets = collect($access->viewableFolderIds())
                ->reject(fn ($id) => isset($excluded[$id]))
                ->filter(fn ($id) => ($a = $access->folder($id)) && ($a->upload || ($this->modal === 'move' && $a->manage)))
                ->map(fn ($id) => ['id' => $id, 'path' => collect(array_reverse($access->ancestorIds($id)))->filter(fn ($a) => $access->folder($a)->view)->map(fn ($a) => $tree[$a]->name)->join(' / ')])
                ->sortBy(fn ($r) => mb_strtolower($r['path']))->values();
            $data['targets'] = $targets;
            if ($this->modal === 'move' && $this->moveTarget) {
                $data['impact'] = $items->map(fn ($item) => ['name' => $item->name, ...$this->services()->moveImpact($user, $item, $this->moveTarget)])
                    ->filter(fn ($i) => $i['gained'] || $i['lost'])->values();
            }
        }

        if ($this->modal === 'share' && ($doc = $items->first()) instanceof FileHubDocument) {
            $data['people'] = FileHubAccess::usersWhoCanView($doc)->reject(fn (User $u) => $u->id === $user->id)
                ->sortBy(fn (User $u) => mb_strtolower($u->name))->values();
        }

        if ($this->modal === 'access' && ($item = $items->first())) {
            $data['roles'] = FileHubRoles::assignable();
            $data['isRoot'] = $item instanceof FileHubFolder && $item->parent_id === null;
            $data['parentSource'] = null;
            $parentFolderId = $item instanceof FileHubDocument ? (int) $item->folder_id : $item->parent_id;
            if ($parentFolderId) {
                $sourceId = $access->permissionSourceFolderId($parentFolderId);
                $data['parentSource'] = $sourceId ? $access->folderTree()[$sourceId]->name : null;
                $data['parentRows'] = $sourceId ? $this->services()->permissionMatrix($user, FileHubFolder::find($sourceId))['rows'] : [];
            }
        }

        return $data;
    }

    // ── Helpers ────────────────────────────────────────────────────────

    /** The tags column as lowercase text, for search (it is JSON on MySQL). */
    private function tagsText(): string
    {
        return \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'mysql'
            ? "lower(coalesce(cast(file_hub_documents.tags as char), ''))"
            : "lower(coalesce(file_hub_documents.tags, ''))";
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    private function services(): FileHubService
    {
        return app(FileHubService::class);
    }

    private function safeFolder(int $id): ?FileHubFolder
    {
        try { return $this->services()->findFolder($this->user(), $id); } catch (FileHubException) { return null; }
    }

    private function safeDocument(int $id, bool $includeArchived = true): ?FileHubDocument
    {
        try { return $this->services()->findDocument($this->user(), $id); } catch (FileHubException) { return null; }
    }

    private function resolve(string $key, bool $includeArchived = true): FileHubDocument|FileHubFolder|null
    {
        if (! preg_match('/^([df]):(\d+)$/', $key, $m)) return null;

        return $m[1] === 'd' ? $this->safeDocument((int) $m[2], $includeArchived) : $this->safeFolder((int) $m[2]);
    }

    /** @param list<string>|string|null $keys @return list<string> */
    private function targetsFrom(array|string|null $keys): array
    {
        $keys = $keys === null ? $this->selected : (array) $keys;

        return array_values(array_filter($keys, fn ($k) => is_string($k) && preg_match('/^[df]:\d+$/', $k)));
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->formName = '';
        $this->formDescription = '';
        $this->formColor = 'violet';
        $this->formTags = '';
        $this->shareWith = [];
        $this->shareMessage = '';
    }

    private function attempt(callable $fn): void
    {
        try {
            $fn();
        } catch (FileHubException $e) {
            $this->toast($e->getMessage(), 'danger');
        }
    }

    private function toast(string $message, string $status = 'success'): void
    {
        Notification::make()->title($message)->status($status)->send();
    }
}
