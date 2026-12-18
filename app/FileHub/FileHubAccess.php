<?php

namespace App\FileHub;

use App\Models\FileHubDocument;
use App\Models\FileHubDocumentPermission;
use App\Models\FileHubDocumentUserPermission;
use App\Models\FileHubFolder;
use App\Models\FileHubFolderPermission;
use App\Models\FileHubFolderUserPermission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single place File Hub decides who may do what.
 *
 * Every controller, page action and query goes through here, so hiding a
 * button is never the only thing standing between someone and a file.
 *
 * Rules:
 *  - The app owner and super admins can do everything (so nobody can lock the
 *    company out of its own files).
 *  - Whoever owns a folder or document — or any folder above it — manages it.
 *  - Otherwise the person's roles, and any rows naming them personally,
 *    decide. A folder uses its own rows when it has them
 *    (inherits_permissions = false); one that inherits uses the nearest folder
 *    above it that has its own. Top-level folders always have their own, so
 *    with no rows only owners and super users get in.
 *  - A document follows its folder unless it has its own rows, which then
 *    replace (not add to) the folder's. A document at the top level (no
 *    folder) always uses its own rows.
 *  - Archiving changes visibility in lists, never who may open something.
 */
final class FileHubAccess
{
    /** @var array<int, self> */
    private static array $memo = [];

    private bool $superUser;

    /** @var list<int> */
    private array $roleIds;

    /** @var array<int, object{id:int,parent_id:?int,inherits_permissions:bool,owner_id:?int,archived_at:mixed,name:string}>|null */
    private ?array $folders = null;

    /** @var array<int, array<int, array{0:bool,1:bool,2:bool,3:bool}>>|null folder_id => role_id => flags */
    private ?array $folderRows = null;

    /** @var array<int, array{0:bool,1:bool,2:bool,3:bool}>|null folder_id => this person's own row */
    private ?array $folderUserRows = null;

    /** @var array<int, Abilities> */
    private array $folderCache = [];

    /** Permission rows batched for rendered documents, scoped to this access instance. */
    private array $documentCache = [];

    private array $visibleFolderCache = [];

    private function __construct(private readonly User $user)
    {
        $this->superUser = $user->isOwner() || $user->hasRole('super_admin');
        $this->roleIds = $user->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all();
    }

    public static function for(User $user): self
    {
        return self::$memo[$user->id] ??= new self($user);
    }

    /** Call after changing folders, documents or permissions within one request. */
    public static function flush(): void
    {
        self::$memo = [];
    }

    public function user(): User { return $this->user; }

    public function isSuperUser(): bool { return $this->superUser; }

    // ── Folders ────────────────────────────────────────────────────────

    /** @return array<int, object> every folder, keyed by id (one query per request) */
    public function folderTree(): array
    {
        if ($this->folders !== null) return $this->folders;

        $this->folders = [];
        foreach (FileHubFolder::query()->orderBy('name')->get(['id', 'parent_id', 'inherits_permissions', 'owner_id', 'archived_at', 'name', 'color']) as $f) {
            $this->folders[$f->id] = (object) [
                'id' => (int) $f->id,
                'parent_id' => $f->parent_id ? (int) $f->parent_id : null,
                'inherits_permissions' => (bool) $f->inherits_permissions,
                'owner_id' => $f->owner_id ? (int) $f->owner_id : null,
                'archived_at' => $f->archived_at,
                'name' => (string) $f->name,
                'color' => $f->color ?: 'violet',
            ];
        }

        return $this->folders;
    }

    /** @return list<int> the folder and every folder above it, nearest first */
    public function ancestorIds(int $folderId): array
    {
        $tree = $this->folderTree();
        $chain = [];
        $seen = [];
        $id = $folderId;
        while ($id !== null && isset($tree[$id]) && ! isset($seen[$id])) {
            $seen[$id] = true;
            $chain[] = $id;
            $id = $tree[$id]->parent_id;
        }

        return $chain;
    }

    /** @return list<int> every folder below this one (not itself) */
    public function descendantIds(int $folderId): array
    {
        $children = [];
        foreach ($this->folderTree() as $f) {
            if ($f->parent_id !== null) $children[$f->parent_id][] = $f->id;
        }
        $out = [];
        $stack = $children[$folderId] ?? [];
        while ($stack) {
            $id = array_pop($stack);
            if (in_array($id, $out, true)) continue;
            $out[] = $id;
            foreach ($children[$id] ?? [] as $c) $stack[] = $c;
        }

        return $out;
    }

    /** Is this folder, or any folder above it, archived? */
    public function folderIsArchived(int $folderId): bool
    {
        $tree = $this->folderTree();
        foreach ($this->ancestorIds($folderId) as $id) {
            if ($tree[$id]->archived_at !== null) return true;
        }

        return false;
    }

    /** The folder whose role rows decide this folder's access. */
    public function permissionSourceFolderId(int $folderId): ?int
    {
        $tree = $this->folderTree();
        foreach ($this->ancestorIds($folderId) as $id) {
            if (! $tree[$id]->inherits_permissions || $tree[$id]->parent_id === null) return $id;
        }

        return null;
    }

    public function ownsFolderOrAncestor(int $folderId): bool
    {
        $tree = $this->folderTree();
        foreach ($this->ancestorIds($folderId) as $id) {
            if ($tree[$id]->owner_id === $this->user->id) return true;
        }

        return false;
    }

    public function folder(FileHubFolder|int $folder): Abilities
    {
        $id = $folder instanceof FileHubFolder ? (int) $folder->id : (int) $folder;
        if (isset($this->folderCache[$id])) return $this->folderCache[$id];

        if (! isset($this->folderTree()[$id])) return $this->folderCache[$id] = Abilities::none();
        if ($this->superUser || $this->ownsFolderOrAncestor($id)) return $this->folderCache[$id] = Abilities::full();

        $source = $this->permissionSourceFolderId($id);

        return $this->folderCache[$id] = $source === null ? Abilities::none() : $this->combine($this->folderRows()[$source] ?? [], $this->folderUserRows()[$source] ?? null);
    }

    /** May this person create top-level folders? */
    public function canCreateRootFolders(): bool
    {
        return $this->superUser || $this->user->isAdmin();
    }

    /** May this person put documents at the top level, outside any folder? Same people as top-level folders. */
    public function canAddAtRoot(): bool
    {
        return $this->canCreateRootFolders();
    }

    // ── Documents ──────────────────────────────────────────────────────

    public function document(FileHubDocument $document): Abilities
    {
        if ($this->superUser) return Abilities::full();
        if ($document->owner_id && (int) $document->owner_id === $this->user->id) return Abilities::full();
        $atRoot = $document->folder_id === null;
        if (! $atRoot && $this->ownsFolderOrAncestor((int) $document->folder_id)) return Abilities::full();

        // A top-level document has no folder to follow, so it always uses its own rows.
        if ($document->inherits_permissions && ! $atRoot) return $this->folder((int) $document->folder_id);

        if (isset($this->documentCache[$document->id])) return $this->documentCache[$document->id];

        $rows = FileHubDocumentPermission::query()
            ->where('document_id', $document->id)
            ->whereIn('role_id', $this->roleIds ?: [0])
            ->get();
        $flags = [];
        foreach ($rows as $r) $flags[(int) $r->role_id] = [(bool) $r->can_view, (bool) $r->can_download, (bool) $r->can_upload, (bool) $r->can_manage];

        $mine = FileHubDocumentUserPermission::query()->where('document_id', $document->id)->where('user_id', $this->user->id)->first();

        return $this->combine($flags, $mine ? [(bool) $mine->can_view, (bool) $mine->can_download, (bool) $mine->can_upload, (bool) $mine->can_manage] : null);
    }

    /** Load only the current viewer's custom permission rows in two queries instead of two per card. */
    public function primeDocumentAbilities(iterable $documents): void
    {
        if ($this->superUser) return;
        $ids = [];
        foreach ($documents as $document) {
            if ($document->owner_id && (int) $document->owner_id === $this->user->id) continue;
            if ($document->folder_id && $this->ownsFolderOrAncestor((int) $document->folder_id)) continue;
            if ($document->inherits_permissions && $document->folder_id !== null) continue;
            if (! isset($this->documentCache[$document->id])) $ids[] = $document->id;
        }
        if (! $ids) return;

        $roles = FileHubDocumentPermission::query()->whereIn('document_id', $ids)
            ->whereIn('role_id', $this->roleIds ?: [0])->get()->groupBy('document_id');
        $people = FileHubDocumentUserPermission::query()->whereIn('document_id', $ids)
            ->where('user_id', $this->user->id)->get()->keyBy('document_id');
        foreach ($ids as $id) {
            $flags = [];
            foreach ($roles->get($id, []) as $row) {
                $flags[(int) $row->role_id] = [(bool) $row->can_view, (bool) $row->can_download, (bool) $row->can_upload, (bool) $row->can_manage];
            }
            $mine = $people->get($id);
            $this->documentCache[$id] = $this->combine($flags, $mine ? [(bool) $mine->can_view, (bool) $mine->can_download, (bool) $mine->can_upload, (bool) $mine->can_manage] : null);
        }
    }

    public function can(string $ability, FileHubDocument|FileHubFolder $item): bool
    {
        return ($item instanceof FileHubDocument ? $this->document($item) : $this->folder($item))->can($ability);
    }

    // ── Queries ────────────────────────────────────────────────────────

    /**
     * Folders this person may see.
     *
     * @param  bool  $includeArchived  also folders that are archived or sit inside an archived folder
     * @return list<int>
     */
    public function viewableFolderIds(bool $includeArchived = false): array
    {
        $key = (int) $includeArchived;
        if (isset($this->visibleFolderCache[$key])) return $this->visibleFolderCache[$key];
        $ids = [];
        foreach ($this->folderTree() as $f) {
            if (! $includeArchived && $this->folderIsArchived($f->id)) continue;
            if ($this->folder($f->id)->view) $ids[] = $f->id;
        }

        return $this->visibleFolderCache[$key] = $ids;
    }

    /**
     * Documents this person may see. Search, favorites, recent, shared and
     * every list start here, so a restricted document cannot surface in any of them.
     *
     * @param  bool  $includeArchived  include archived documents and those inside archived folders
     */
    public function documentQuery(bool $includeArchived = false): Builder
    {
        $q = FileHubDocument::query();

        if (! $includeArchived) {
            $q->whereNull('file_hub_documents.archived_at');
            $archivedFolders = array_values(array_filter(array_keys($this->folderTree()), fn (int $id) => $this->folderIsArchived($id)));
            // Top-level documents (no folder) are never inside an archived folder.
            if ($archivedFolders) $q->where(fn (Builder $w) => $w->whereNull('file_hub_documents.folder_id')->orWhereNotIn('file_hub_documents.folder_id', $archivedFolders));
        }

        if ($this->superUser) return $q;

        // Folder access counts even for folders inside archived ones here; the
        // archived filter above already decided whether those show.
        $viewableFolders = $this->viewableFolderIds(true) ?: [0];
        $ownedFolders = array_values(array_filter(array_keys($this->folderTree()), fn (int $id) => $this->ownsFolderOrAncestor($id))) ?: [0];
        $roleIds = $this->roleIds ?: [0];
        $userId = $this->user->id;

        return $q->where(function (Builder $w) use ($viewableFolders, $ownedFolders, $roleIds, $userId) {
            $w->where('file_hub_documents.owner_id', $userId)
                ->orWhereIn('file_hub_documents.folder_id', $ownedFolders)
                ->orWhere(fn (Builder $i) => $i->where('file_hub_documents.inherits_permissions', true)->whereIn('file_hub_documents.folder_id', $viewableFolders))
                ->orWhere(fn (Builder $c) => $c
                    // Own rows: documents that don't follow a folder, and every top-level document.
                    ->where(fn (Builder $o) => $o->where('file_hub_documents.inherits_permissions', false)->orWhereNull('file_hub_documents.folder_id'))
                    ->where(fn (Builder $any) => $any
                        ->whereExists(function ($e) use ($roleIds) {
                            $e->selectRaw('1')->from('file_hub_document_permissions as p')
                                ->whereColumn('p.document_id', 'file_hub_documents.id')
                                ->whereIn('p.role_id', $roleIds)
                                ->where(fn ($f) => $f->where('p.can_view', true)->orWhere('p.can_download', true)->orWhere('p.can_upload', true)->orWhere('p.can_manage', true));
                        })
                        ->orWhereExists(function ($e) use ($userId) {
                            $e->selectRaw('1')->from('file_hub_document_user_permissions as up')
                                ->whereColumn('up.document_id', 'file_hub_documents.id')
                                ->where('up.user_id', $userId)
                                ->where(fn ($f) => $f->where('up.can_view', true)->orWhere('up.can_download', true)->orWhere('up.can_upload', true)->orWhere('up.can_manage', true));
                        })));
        });
    }

    /**
     * Users who may view a document — for notifications. Checked person by
     * person with the same rules, so a notification can never reach someone
     * the document is hidden from.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function usersWhoCanView(FileHubDocument $document): \Illuminate\Support\Collection
    {
        return User::query()->with('roles')->get()
            ->filter(fn (User $u) => self::for($u)->document($document)->view)
            ->values();
    }

    // ── Internals ──────────────────────────────────────────────────────

    /** @return array<int, array<int, array{0:bool,1:bool,2:bool,3:bool}>> */
    private function folderRows(): array
    {
        if ($this->folderRows !== null) return $this->folderRows;

        $this->folderRows = [];
        if ($this->roleIds === []) return $this->folderRows;

        foreach (FileHubFolderPermission::query()->whereIn('role_id', $this->roleIds)->get() as $r) {
            $this->folderRows[(int) $r->folder_id][(int) $r->role_id] = [(bool) $r->can_view, (bool) $r->can_download, (bool) $r->can_upload, (bool) $r->can_manage];
        }

        return $this->folderRows;
    }

    /** @return array<int, array{0:bool,1:bool,2:bool,3:bool}> folder_id => the row naming this person */
    private function folderUserRows(): array
    {
        if ($this->folderUserRows !== null) return $this->folderUserRows;

        $this->folderUserRows = [];
        foreach (FileHubFolderUserPermission::query()->where('user_id', $this->user->id)->get() as $r) {
            $this->folderUserRows[(int) $r->folder_id] = [(bool) $r->can_view, (bool) $r->can_download, (bool) $r->can_upload, (bool) $r->can_manage];
        }

        return $this->folderUserRows;
    }

    /**
     * @param  array<int, array{0:bool,1:bool,2:bool,3:bool}>  $rowsByRole
     * @param  array{0:bool,1:bool,2:bool,3:bool}|null  $personal  a row naming this person, added to their roles' rows
     */
    private function combine(array $rowsByRole, ?array $personal = null): Abilities
    {
        $v = $d = $u = $m = false;
        foreach ($rowsByRole as $roleId => [$cv, $cd, $cu, $cm]) {
            if (! in_array($roleId, $this->roleIds, true)) continue;
            $v = $v || $cv; $d = $d || $cd; $u = $u || $cu; $m = $m || $cm;
        }
        if ($personal) {
            [$cv, $cd, $cu, $cm] = $personal;
            $v = $v || $cv; $d = $d || $cd; $u = $u || $cu; $m = $m || $cm;
        }

        return Abilities::fromFlags($v, $d, $u, $m);
    }
}
