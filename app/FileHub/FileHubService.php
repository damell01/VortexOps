<?php

namespace App\FileHub;

use App\Models\FileHubDocument;
use App\Models\FileHubDocumentPermission;
use App\Models\FileHubFavorite;
use App\Models\FileHubFolder;
use App\Models\FileHubFolderPermission;
use App\Models\FileHubRecentView;
use App\Models\FileHubShare;
use App\Models\FileHubVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Everything that changes File Hub goes through here. Each method checks the
 * acting person's access first (FileHubAccess), writes the change, records
 * it in the activity log under "file_hub", and sends any notification.
 */
final class FileHubService
{
    public const LOG = 'file_hub';

    // ── Folders ────────────────────────────────────────────────────────

    public function createFolder(User $user, ?int $parentId, string $name, ?string $description = null): FileHubFolder
    {
        $access = FileHubAccess::for($user);
        $name = $this->cleanName($name);

        if ($parentId === null) {
            if (! $access->canCreateRootFolders()) throw new FileHubException('Only admins can add top-level folders.');
        } else {
            $parent = $this->findFolder($user, $parentId);
            $abilities = $access->folder($parent);
            if (! ($abilities->upload || $abilities->manage)) throw new FileHubException('You can\'t add folders here.');
            if ($access->folderIsArchived($parent->id)) throw new FileHubException('Restore this folder before adding to it.');
        }

        $this->assertUniqueFolderName($parentId, $name);

        // A folder made by someone who manages the place it goes is theirs to
        // manage. Someone who can only upload gets a plain subfolder that
        // follows the parent's access, so they cannot widen who sees it.
        $managesParent = $parentId === null ? $access->canCreateRootFolders() : $access->folder($parentId)->manage;

        $folder = FileHubFolder::create([
            'parent_id' => $parentId,
            'name' => $name,
            'description' => $this->cleanText($description),
            'inherits_permissions' => $parentId !== null,
            'owner_id' => $managesParent ? $user->id : null,
            'created_by' => $user->id,
        ]);

        FileHubAccess::flush();
        $this->log($user, $folder, 'created', 'Folder created', ['name' => $name]);

        return $folder;
    }

    // ── Documents ──────────────────────────────────────────────────────

    public function upload(User $user, int $folderId, UploadedFile $file, ?string $description = null, array $tags = []): FileHubDocument
    {
        $folder = $this->findFolder($user, $folderId);
        $access = FileHubAccess::for($user);
        if (! $access->folder($folder)->upload) throw new FileHubException('You can\'t upload to this folder.');
        if ($access->folderIsArchived($folder->id)) throw new FileHubException('Restore this folder before uploading to it.');

        [$extension, $originalName] = FileHubUploadValidator::validate($file);

        $document = DB::transaction(function () use ($user, $folder, $file, $extension, $originalName, $description, $tags) {
            $document = FileHubDocument::create([
                'folder_id' => $folder->id,
                'name' => $this->uniqueDocumentName($folder->id, $originalName),
                'description' => $this->cleanText($description),
                'tags' => $this->cleanTags($tags),
                'extension' => $extension,
                'mime_type' => FileTypes::serveMime($extension),
                'size' => (int) $file->getSize(),
                'inherits_permissions' => true,
                'owner_id' => $user->id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $version = $this->storeVersion($document, $file, $originalName, $extension, $user, 1, null);
            $document->forceFill(['current_version_id' => $version->id])->save();

            return $document;
        });

        $this->log($user, $document, 'created', 'Document created', ['name' => $document->name, 'folder' => $folder->name, 'size' => $document->size]);

        FileHubNotifier::send(
            'file_hub_uploaded', $document,
            'New document: '.$document->name,
            "{$user->name} added {$document->name} to {$folder->name}.",
            actor: $user,
        );

        return $document;
    }

    public function replaceVersion(User $user, FileHubDocument $document, UploadedFile $file, ?string $note = null): FileHubVersion
    {
        $this->authorize($user, 'upload', $document, 'You can\'t upload a new version of this document.');
        if ($document->isArchived()) throw new FileHubException('Restore this document before replacing it.');

        [$extension, $originalName] = FileHubUploadValidator::validate($file);

        $version = DB::transaction(function () use ($user, $document, $file, $extension, $originalName, $note) {
            $next = (int) FileHubVersion::where('document_id', $document->id)->max('version_number') + 1;
            $version = $this->storeVersion($document, $file, $originalName, $extension, $user, $next, $this->cleanText($note, 500));

            // Keep the document's name, but follow the new file's type.
            $name = $document->name;
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $extension) {
                $name = pathinfo($name, PATHINFO_FILENAME).'.'.$extension;
            }

            $document->forceFill([
                'current_version_id' => $version->id,
                'name' => $name,
                'extension' => $extension,
                'mime_type' => FileTypes::serveMime($extension),
                'size' => (int) $file->getSize(),
                'updated_by' => $user->id,
            ])->save();

            return $version;
        });

        $this->log($user, $document, 'version_uploaded', 'New version uploaded', ['version' => $version->version_number, 'file' => $originalName, 'note' => $version->note]);

        FileHubNotifier::send(
            'file_hub_updated', $document,
            'Updated: '.$document->name,
            "{$user->name} uploaded version {$version->version_number} of {$document->name}.",
            actor: $user,
        );

        return $version;
    }

    /** Make an earlier version current again (as a new version, so history stays in order). */
    public function restoreVersion(User $user, FileHubDocument $document, int $versionId): FileHubVersion
    {
        $this->authorize($user, 'manage', $document, 'You can\'t restore versions of this document.');
        $old = FileHubVersion::where('document_id', $document->id)->findOrFail($versionId);

        $version = DB::transaction(function () use ($user, $document, $old) {
            $next = (int) FileHubVersion::where('document_id', $document->id)->max('version_number') + 1;
            $version = FileHubVersion::create([
                'document_id' => $document->id,
                'version_number' => $next,
                'disk' => $old->disk,
                'path' => $old->path, // stored files are never changed or removed, so sharing one is safe
                'original_name' => $old->original_name,
                'extension' => $old->extension,
                'mime_type' => $old->mime_type,
                'size' => $old->size,
                'checksum' => $old->checksum,
                'note' => 'Restored from version '.$old->version_number,
                'uploaded_by' => $user->id,
            ]);
            $document->forceFill([
                'current_version_id' => $version->id,
                'extension' => $old->extension,
                'mime_type' => $old->mime_type,
                'size' => $old->size,
                'updated_by' => $user->id,
            ])->save();

            return $version;
        });

        $this->log($user, $document, 'version_restored', 'Earlier version restored', ['from_version' => $old->version_number, 'version' => $version->version_number]);

        return $version;
    }

    public function updateDetails(User $user, FileHubDocument $document, ?string $description, array $tags): void
    {
        $this->authorize($user, 'manage', $document, 'You can\'t edit this document.');
        $document->forceFill(['description' => $this->cleanText($description), 'tags' => $this->cleanTags($tags), 'updated_by' => $user->id])->save();
        $this->log($user, $document, 'updated', 'Details updated', ['tags' => $document->tags]);
    }

    public function updateFolderDetails(User $user, FileHubFolder $folder, ?string $description, ?string $color): void
    {
        $this->authorize($user, 'manage', $folder, 'You can\'t edit this folder.');
        $color = in_array($color, self::FOLDER_COLORS, true) ? $color : null;
        $folder->forceFill(['description' => $this->cleanText($description), 'color' => $color])->save();
        $this->log($user, $folder, 'updated', 'Folder details updated');
    }

    public const FOLDER_COLORS = ['violet', 'blue', 'teal', 'green', 'amber', 'orange', 'rose', 'slate'];

    // ── Rename, move, copy ─────────────────────────────────────────────

    public function rename(User $user, FileHubDocument|FileHubFolder $item, string $name): void
    {
        $this->authorize($user, 'manage', $item, 'You can\'t rename this.');
        $name = $this->cleanName($name);
        $old = $item->name;

        if ($item instanceof FileHubDocument) {
            // The type stays the type of the stored file.
            if ($item->extension && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $item->extension) {
                $name .= '.'.$item->extension;
            }
            if ($this->documentNameTaken($item->folder_id, $name, $item->id)) throw new FileHubException('There is already a document with that name in this folder.');
        } else {
            $this->assertUniqueFolderName($item->parent_id, $name, $item->id);
        }

        if ($old === $name) return;
        $item->forceFill(['name' => $name])->save();
        FileHubAccess::flush();
        $this->log($user, $item, 'renamed', 'Renamed', ['from' => $old, 'to' => $name]);
    }

    /**
     * What moving would do to who can see the item.
     *
     * @return array{broadens: bool, gained: list<string>, lost: list<string>}  role labels
     */
    public function moveImpact(User $user, FileHubDocument|FileHubFolder $item, int $targetFolderId): array
    {
        $access = FileHubAccess::for($user);
        if (! $item->inherits_permissions) return ['broadens' => false, 'gained' => [], 'lost' => []];

        $fromFolder = $item instanceof FileHubDocument ? (int) $item->folder_id : (int) ($item->parent_id ?? $item->id);
        $before = $this->viewingRoleIds($access->permissionSourceFolderId($fromFolder));
        $after = $this->viewingRoleIds($access->permissionSourceFolderId($targetFolderId));

        $labels = fn (array $ids) => \Spatie\Permission\Models\Role::whereIn('id', $ids ?: [0])->pluck('name')->map(fn ($n) => FileHubRoles::label($n))->values()->all();
        $gained = array_values(array_diff($after, $before));

        return ['broadens' => $gained !== [], 'gained' => $labels($gained), 'lost' => $labels(array_values(array_diff($before, $after)))];
    }

    /**
     * @param  bool  $keepAccess  when the item follows its folder's access, pin
     *                            its current access first so the move cannot show it to more people
     */
    public function move(User $user, FileHubDocument|FileHubFolder $item, int $targetFolderId, bool $keepAccess = true): void
    {
        $access = FileHubAccess::for($user);
        $this->authorize($user, 'manage', $item, 'You can\'t move this.');
        $target = $this->findFolder($user, $targetFolderId);
        $targetAbilities = $access->folder($target);
        if (! ($targetAbilities->upload || $targetAbilities->manage)) throw new FileHubException('You can\'t move things into that folder.');

        if ($item instanceof FileHubFolder) {
            if ($target->id === $item->id || in_array($target->id, $access->descendantIds($item->id), true)) {
                throw new FileHubException('A folder can\'t be moved inside itself.');
            }
            if ($item->parent_id === $target->id) return;
            $this->assertUniqueFolderName($target->id, $item->name, $item->id);
            $fromName = $item->parent_id ? (string) FileHubFolder::whereKey($item->parent_id)->value('name') : 'Top level';
        } else {
            if ((int) $item->folder_id === $target->id) return;
            $fromName = (string) FileHubFolder::whereKey($item->folder_id)->value('name');
        }

        DB::transaction(function () use ($user, $item, $target, $keepAccess) {
            if ($keepAccess && $item->inherits_permissions && $this->moveImpact($user, $item, $target->id)['broadens']) {
                $this->pinCurrentAccess($user, $item);
            }
            if ($item instanceof FileHubFolder) {
                // A top-level folder always had its own rows; it now sits under a parent.
                $item->forceFill(['parent_id' => $target->id])->save();
            } else {
                $item->forceFill(['folder_id' => $target->id, 'name' => $this->uniqueDocumentName($target->id, $item->name, $item->id), 'updated_by' => $user->id])->save();
            }
        });

        FileHubAccess::flush();
        $this->log($user, $item, 'moved', 'Moved', ['from' => $fromName, 'to' => $target->name, 'kept_access' => $keepAccess]);
    }

    public function copy(User $user, FileHubDocument $document, int $targetFolderId): FileHubDocument
    {
        $this->authorize($user, 'download', $document, 'You can\'t copy this document.');
        $target = $this->findFolder($user, $targetFolderId);
        if (! FileHubAccess::for($user)->folder($target)->upload) throw new FileHubException('You can\'t add documents to that folder.');

        $source = $document->currentVersion()->firstOrFail();
        $disk = Storage::disk(config('filehub.disk'));
        $newPath = $this->newStoragePath();
        $disk->writeStream($newPath, Storage::disk($source->disk)->readStream($source->path));

        $copy = DB::transaction(function () use ($user, $document, $target, $source, $newPath) {
            $copy = FileHubDocument::create([
                'folder_id' => $target->id,
                'name' => $this->uniqueDocumentName($target->id, $document->name),
                'description' => $document->description,
                'tags' => $document->tags,
                'extension' => $document->extension,
                'mime_type' => $document->mime_type,
                'size' => $document->size,
                'inherits_permissions' => true, // a copy takes the access of where it lands
                'owner_id' => $user->id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $version = FileHubVersion::create([
                'document_id' => $copy->id, 'version_number' => 1, 'disk' => config('filehub.disk'), 'path' => $newPath,
                'original_name' => $source->original_name, 'extension' => $source->extension, 'mime_type' => $source->mime_type,
                'size' => $source->size, 'checksum' => $source->checksum, 'note' => 'Copied from '.$document->name, 'uploaded_by' => $user->id,
            ]);
            $copy->forceFill(['current_version_id' => $version->id])->save();

            return $copy;
        });

        $this->log($user, $copy, 'created', 'Document created as a copy', ['copied_from' => $document->id, 'folder' => $target->name]);
        $this->log($user, $document, 'copied', 'Copied', ['to' => $target->name]);

        return $copy;
    }

    // ── Archive ────────────────────────────────────────────────────────

    public function archive(User $user, FileHubDocument|FileHubFolder $item): void
    {
        $this->authorize($user, 'manage', $item, 'You can\'t archive this.');
        if ($item->isArchived()) return;
        $item->forceFill(['archived_at' => now(), 'archived_by' => $user->id])->save();
        FileHubAccess::flush();
        $this->log($user, $item, 'archived', 'Archived');

        $kind = $item instanceof FileHubDocument ? 'document' : 'folder';
        FileHubNotifier::send('file_hub_archived', $item, 'Archived: '.$item->name, "{$user->name} archived the {$kind} {$item->name}. It can be restored from Archived.", actor: $user, ability: 'manage');
    }

    public function restore(User $user, FileHubDocument|FileHubFolder $item): void
    {
        $this->authorize($user, 'manage', $item, 'You can\'t restore this.');
        if (! $item->isArchived()) return;
        if ($item instanceof FileHubDocument && FileHubAccess::for($user)->folderIsArchived((int) $item->folder_id)) {
            throw new FileHubException('Its folder is archived. Restore the folder first.');
        }
        $item->forceFill(['archived_at' => null, 'archived_by' => null])->save();
        FileHubAccess::flush();
        $this->log($user, $item, 'restored', 'Restored from archive');
    }

    // ── Permissions ────────────────────────────────────────────────────

    /**
     * Who may change an item's access. Owning a document is not enough: that
     * takes managing its folder through a role, so an uploader cannot widen
     * who sees what they put somewhere.
     */
    public function canChangeAccess(User $user, FileHubDocument|FileHubFolder $item): bool
    {
        $access = FileHubAccess::for($user);
        if ($access->isSuperUser()) return true;
        if ($item instanceof FileHubFolder) return $access->folder($item)->manage;

        return $access->folder((int) $item->folder_id)->manage;
    }

    /**
     * @param  array<int|string, array{view?: bool, download?: bool, upload?: bool, manage?: bool}>  $rows  role_id => flags
     */
    public function setPermissions(User $user, FileHubDocument|FileHubFolder $item, bool $inherit, array $rows): void
    {
        if (! $this->canChangeAccess($user, $item)) throw new FileHubException('You can\'t change who has access to this.');
        if ($item instanceof FileHubFolder && $item->parent_id === null) $inherit = false;

        $validRoles = FileHubRoles::assignable()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $isDoc = $item instanceof FileHubDocument;
        $before = $this->viewersOf($item);

        DB::transaction(function () use ($item, $inherit, $rows, $validRoles, $isDoc) {
            $permissionModel = $isDoc ? FileHubDocumentPermission::class : FileHubFolderPermission::class;
            $key = $isDoc ? 'document_id' : 'folder_id';

            $permissionModel::where($key, $item->id)->delete();
            $item->forceFill(['inherits_permissions' => $inherit])->save();
            if ($inherit) return;

            foreach ($rows as $roleId => $flags) {
                $roleId = (int) $roleId;
                if (! in_array($roleId, $validRoles, true)) continue;
                $a = Abilities::fromFlags((bool) ($flags['view'] ?? false), (bool) ($flags['download'] ?? false), (bool) ($flags['upload'] ?? false), (bool) ($flags['manage'] ?? false));
                if (! $a->view) continue;
                $permissionModel::create([$key => $item->id, 'role_id' => $roleId, 'can_view' => true, 'can_download' => $a->download, 'can_upload' => $a->upload, 'can_manage' => $a->manage]);
            }
        });

        FileHubAccess::flush();
        $this->log($user, $item, 'permissions_updated', 'Permissions updated', ['inherits' => $inherit, 'roles' => $this->describeRows($item)]);

        $after = $this->viewersOf($item);
        $newcomers = $after->reject(fn (User $u) => $before->contains('id', $u->id))->values();
        if ($newcomers->isNotEmpty()) {
            $what = $isDoc ? 'the document '.$item->name : 'the folder '.$item->name;
            FileHubNotifier::send('file_hub_access_granted', $item, 'You now have access to '.$item->name, "{$user->name} gave you access to {$what} in File Hub.", $newcomers, $user);
        }
    }

    /**
     * The role rows that decide an item's access right now, for the access editor.
     *
     * @return array{inherits: bool, source: ?string, rows: array<int, array{view: bool, download: bool, upload: bool, manage: bool}>}
     */
    public function permissionMatrix(User $user, FileHubDocument|FileHubFolder $item): array
    {
        $access = FileHubAccess::for($user);
        if ($item instanceof FileHubDocument && ! $item->inherits_permissions) {
            return ['inherits' => false, 'source' => null, 'rows' => $this->rowsFor(FileHubDocumentPermission::where('document_id', $item->id)->get())];
        }

        $folderId = $item instanceof FileHubDocument ? (int) $item->folder_id : (int) $item->id;
        $sourceId = $access->permissionSourceFolderId($folderId);
        $inherits = $item instanceof FileHubDocument ? true : ($item->inherits_permissions && $item->parent_id !== null);
        $source = $sourceId ? ($access->folderTree()[$sourceId]->name ?? null) : null;

        return [
            'inherits' => $inherits,
            'source' => $inherits ? $source : null,
            'rows' => $sourceId ? $this->rowsFor(FileHubFolderPermission::where('folder_id', $sourceId)->get()) : [],
        ];
    }

    // ── Sharing, favorites, recent ─────────────────────────────────────

    /**
     * Point people at a document. Sharing never grants access: people who
     * cannot already open it are skipped and listed back.
     *
     * @param  list<int>  $userIds
     * @return array{shared: list<string>, skipped: list<string>}
     */
    public function share(User $user, FileHubDocument $document, array $userIds, ?string $message = null): array
    {
        $this->authorize($user, 'view', $document, 'You can\'t share this document.');
        $shared = $skipped = [];
        $recipients = [];

        foreach (User::query()->with('roles')->whereIn('id', $userIds)->where('id', '!=', $user->id)->get() as $person) {
            if (! FileHubAccess::for($person)->document($document)->view) {
                $skipped[] = $person->name;
                continue;
            }
            FileHubShare::updateOrCreate(
                ['document_id' => $document->id, 'shared_with' => $person->id],
                ['shared_by' => $user->id, 'message' => $this->cleanText($message, 500)],
            );
            $shared[] = $person->name;
            $recipients[] = $person;
        }

        if ($recipients) {
            $this->log($user, $document, 'shared', 'Shared', ['with' => $shared]);
            $note = $this->cleanText($message, 500);
            FileHubNotifier::send('file_hub_shared', $document, $user->name.' shared '.$document->name, trim("{$user->name} shared {$document->name} with you.".($note ? "\n\n\"{$note}\"" : '')), $recipients, $user);
        }

        return ['shared' => $shared, 'skipped' => $skipped];
    }

    public function toggleFavorite(User $user, FileHubDocument|FileHubFolder $item): bool
    {
        $this->authorize($user, 'view', $item, 'Not found.');
        $key = $item instanceof FileHubDocument ? 'document_id' : 'folder_id';
        $existing = FileHubFavorite::where('user_id', $user->id)->where($key, $item->id)->first();
        if ($existing) {
            $existing->delete();
            return false;
        }
        FileHubFavorite::create(['user_id' => $user->id, $key => $item->id]);

        return true;
    }

    public function recordView(User $user, FileHubDocument $document): void
    {
        FileHubRecentView::updateOrCreate(['user_id' => $user->id, 'document_id' => $document->id], ['viewed_at' => now()]);
    }

    public function recordDownload(User $user, FileHubDocument $document, FileHubVersion $version, string $how = 'download'): void
    {
        $this->recordView($user, $document);
        $this->log($user, $document, 'downloaded', $how === 'bulk' ? 'Downloaded (in a zip)' : 'Downloaded', ['version' => $version->version_number]);
    }

    // ── Lookups that respect access ────────────────────────────────────

    /** A folder this person may see, or a not-found error (never "forbidden", so ids reveal nothing). */
    public function findFolder(User $user, int $id): FileHubFolder
    {
        $folder = FileHubFolder::find($id);
        if (! $folder || ! FileHubAccess::for($user)->folder($folder)->view) throw new FileHubException('That folder doesn\'t exist or you can\'t open it.');

        return $folder;
    }

    public function findDocument(User $user, int $id): FileHubDocument
    {
        $document = FileHubDocument::find($id);
        if (! $document || ! FileHubAccess::for($user)->document($document)->view) throw new FileHubException('That document doesn\'t exist or you can\'t open it.');

        return $document;
    }

    // ── Suggested folders ──────────────────────────────────────────────

    /**
     * The starting folders from the plan, with sensible role access. Sensitive
     * folders (Accounting) are closed to everyone else by default.
     */
    public function createSuggestedFolders(User $user): int
    {
        if (! FileHubAccess::for($user)->canCreateRootFolders()) throw new FileHubException('Only admins can add top-level folders.');

        $roles = \Spatie\Permission\Models\Role::where('guard_name', 'web')->pluck('id', 'name');
        $r = fn (string $name) => $roles[$name] ?? null;
        $read = ['view' => true, 'download' => true];
        $upload = ['view' => true, 'download' => true, 'upload' => true];
        $manage = ['manage' => true];
        $everyone = fn (array $flags) => collect(['admin', User::ACCOUNTING_ROLE, User::SHOW_SUPERVISOR_ROLE, 'streamer', 'streamer_assistant', 'fulfillment_admin', 'fulfillment'])->mapWithKeys(fn ($n) => [$n => $flags])->all();

        $plan = [
            ['Company', 'Handbook, policies and company-wide documents.', 'violet', array_merge($everyone($read), ['admin' => $manage])],
            ['Accounting', 'Payroll, tax and financial records. Admin and Accounting only.', 'green', ['admin' => $manage, User::ACCOUNTING_ROLE => $upload]],
            ['Fulfillment', 'Packing procedures, shipping guides and station checklists.', 'orange', ['admin' => $manage, 'fulfillment_admin' => $upload, 'fulfillment' => $read]],
            ['Streamers', 'Show prep, scripts and streamer resources.', 'rose', ['admin' => $manage, User::SHOW_SUPERVISOR_ROLE => $upload, 'streamer' => $read]],
            ['Training', 'Training material and SOPs for every team.', 'blue', array_merge($everyone($read), ['admin' => $manage, 'fulfillment_admin' => $upload, User::SHOW_SUPERVISOR_ROLE => $upload])],
            ['Inventory', 'Inventory guidelines, vendor documents and receiving.', 'amber', ['admin' => $manage, User::SHOW_SUPERVISOR_ROLE => $upload, 'fulfillment_admin' => $upload, 'fulfillment' => $read]],
        ];

        $made = 0;
        foreach ($plan as [$name, $description, $color, $grants]) {
            if (FileHubFolder::whereNull('parent_id')->where('name', $name)->exists()) continue;
            $folder = FileHubFolder::create(['name' => $name, 'description' => $description, 'color' => $color, 'inherits_permissions' => false, 'owner_id' => null, 'created_by' => $user->id]);
            foreach ($grants as $roleName => $flags) {
                if (! $id = $r($roleName)) continue;
                $a = Abilities::fromFlags($flags['view'] ?? false, $flags['download'] ?? false, $flags['upload'] ?? false, $flags['manage'] ?? false);
                FileHubFolderPermission::create(['folder_id' => $folder->id, 'role_id' => $id, 'can_view' => $a->view, 'can_download' => $a->download, 'can_upload' => $a->upload, 'can_manage' => $a->manage]);
            }
            $this->log($user, $folder, 'created', 'Folder created', ['name' => $name, 'suggested' => true]);
            $made++;
        }
        FileHubAccess::flush();

        return $made;
    }

    // ── Internals ──────────────────────────────────────────────────────

    private function authorize(User $user, string $ability, FileHubDocument|FileHubFolder $item, string $message): void
    {
        $abilities = $item instanceof FileHubDocument ? FileHubAccess::for($user)->document($item) : FileHubAccess::for($user)->folder($item);
        if (! $abilities->view) throw new FileHubException('That item doesn\'t exist or you can\'t open it.');
        if (! $abilities->can($ability)) throw new FileHubException($message);
    }

    private function storeVersion(FileHubDocument $document, UploadedFile $file, string $originalName, string $extension, User $user, int $number, ?string $note): FileHubVersion
    {
        $diskName = config('filehub.disk');
        $path = $this->newStoragePath();
        $stream = fopen($file->getRealPath(), 'rb');
        try {
            Storage::disk($diskName)->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) fclose($stream);
        }

        return FileHubVersion::create([
            'document_id' => $document->id,
            'version_number' => $number,
            'disk' => $diskName,
            'path' => $path,
            'original_name' => $originalName,
            'extension' => $extension,
            'mime_type' => FileTypes::serveMime($extension),
            'size' => (int) $file->getSize(),
            'checksum' => hash_file('sha256', $file->getRealPath()) ?: null,
            'note' => $note,
            'uploaded_by' => $user->id,
        ]);
    }

    /** Random, extension-less, never derived from the upload's name. */
    private function newStoragePath(): string
    {
        return 'objects/'.now()->format('Y/m').'/'.Str::uuid()->toString();
    }

    /** Write an item's current effective access as its own rows, so moving it changes nothing. */
    private function pinCurrentAccess(User $user, FileHubDocument|FileHubFolder $item): void
    {
        $folderId = $item instanceof FileHubDocument ? (int) $item->folder_id : (int) ($item->parent_id ?? $item->id);
        $access = FileHubAccess::for($user);
        $sourceId = $access->permissionSourceFolderId($folderId);
        $rows = $sourceId ? FileHubFolderPermission::where('folder_id', $sourceId)->get() : collect();

        $permissionModel = $item instanceof FileHubDocument ? FileHubDocumentPermission::class : FileHubFolderPermission::class;
        $key = $item instanceof FileHubDocument ? 'document_id' : 'folder_id';
        $permissionModel::where($key, $item->id)->delete();
        foreach ($rows as $row) {
            $permissionModel::create([$key => $item->id, 'role_id' => $row->role_id, 'can_view' => $row->can_view, 'can_download' => $row->can_download, 'can_upload' => $row->can_upload, 'can_manage' => $row->can_manage]);
        }
        $item->forceFill(['inherits_permissions' => false])->save();
    }

    /** @return list<int> */
    private function viewingRoleIds(?int $sourceFolderId): array
    {
        if (! $sourceFolderId) return [];

        return FileHubFolderPermission::where('folder_id', $sourceFolderId)
            ->where(fn ($q) => $q->where('can_view', true)->orWhere('can_download', true)->orWhere('can_upload', true)->orWhere('can_manage', true))
            ->pluck('role_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private function viewersOf(FileHubDocument|FileHubFolder $item): \Illuminate\Support\Collection
    {
        FileHubAccess::flush();

        return $item instanceof FileHubDocument
            ? FileHubAccess::usersWhoCanView($item->fresh())
            : FileHubNotifier::folderViewers($item->fresh());
    }

    /** @return array<int, array{view: bool, download: bool, upload: bool, manage: bool}> */
    private function rowsFor(\Illuminate\Support\Collection $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->role_id] = Abilities::fromFlags((bool) $r->can_view, (bool) $r->can_download, (bool) $r->can_upload, (bool) $r->can_manage)->toArray();
        }

        return $out;
    }

    /** @return array<string, list<string>> role label => abilities, for the history */
    private function describeRows(FileHubDocument|FileHubFolder $item): array
    {
        $model = $item instanceof FileHubDocument ? FileHubDocumentPermission::class : FileHubFolderPermission::class;
        $key = $item instanceof FileHubDocument ? 'document_id' : 'folder_id';
        $out = [];
        foreach ($model::with('role')->where($key, $item->id)->get() as $row) {
            $out[FileHubRoles::label((string) $row->role?->name)] = array_keys(array_filter(['view' => $row->can_view, 'download' => $row->can_download, 'upload' => $row->can_upload, 'manage' => $row->can_manage]));
        }

        return $out;
    }

    private function log(User $user, Model $subject, string $event, string $description, array $properties = []): void
    {
        activity(self::LOG)->performedOn($subject)->causedBy($user)->event($event)->withProperties($properties)->log($description);
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '');
        $name = str_replace(['/', '\\'], '-', $name);
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        if ($name === '' || $name === '.' || $name === '..') throw new FileHubException('Enter a name.');
        if (mb_strlen($name) > 150) throw new FileHubException('Names can be at most 150 characters.');

        return $name;
    }

    private function cleanText(?string $text, int $max = 2000): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @return list<string>|null */
    private function cleanTags(array $tags): ?array
    {
        $clean = collect($tags)->map(fn ($t) => mb_substr(trim((string) $t), 0, 40))->filter()->unique(fn ($t) => mb_strtolower($t))->take(12)->values()->all();

        return $clean ?: null;
    }

    private function assertUniqueFolderName(?int $parentId, string $name, ?int $exceptId = null): void
    {
        $exists = FileHubFolder::query()
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
        if ($exists) throw new FileHubException('There is already a folder called "'.$name.'" here.');
    }

    private function documentNameTaken(int $folderId, string $name, ?int $exceptId = null): bool
    {
        return FileHubDocument::where('folder_id', $folderId)->whereNull('archived_at')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    /** "Report.pdf" → "Report (2).pdf" when the folder already has one. */
    private function uniqueDocumentName(int $folderId, string $name, ?int $exceptId = null): string
    {
        if (! $this->documentNameTaken($folderId, $name, $exceptId)) return $name;
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        for ($i = 2; $i < 500; $i++) {
            $candidate = $base.' ('.$i.')'.($ext !== '' ? '.'.$ext : '');
            if (! $this->documentNameTaken($folderId, $candidate, $exceptId)) return $candidate;
        }

        return $base.' ('.Str::random(4).')'.($ext !== '' ? '.'.$ext : '');
    }
}
