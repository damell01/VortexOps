<?php

namespace Tests\Feature\FileHub;

use App\FileHub\FileHubAccess;
use App\FileHub\FileHubService;
use App\Models\FileHubDocument;
use App\Models\FileHubFolder;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

/** Shared setup for File Hub tests: roles, people and a small folder tree. */
trait FileHubTestHelpers
{
    protected User $owner;

    protected User $admin;

    protected User $streamer;

    protected User $fulfillment;

    protected User $accounting;

    protected FileHubService $hub;

    protected function setUpFileHub(): void
    {
        Storage::fake('file_hub');
        FileHubAccess::flush();

        foreach (['admin', 'super_admin', 'accounting', 'streamer', 'streamer_supervisor', 'streamer_assistant', 'fulfillment', 'fulfillment_admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->owner = $this->person((string) config('app.owner_email'), 'admin');
        $this->admin = $this->person('admin@example.test', 'admin');
        $this->streamer = $this->person('streamer@example.test', 'streamer');
        $this->fulfillment = $this->person('packer@example.test', 'fulfillment');
        $this->accounting = $this->person('books@example.test', 'accounting');
        $this->hub = app(FileHubService::class);
    }

    protected function person(string $email, string $role): User
    {
        $user = User::factory()->create(['email' => $email, 'must_change_password' => false]);
        $user->assignRole($role);

        return $user->fresh();
    }

    protected function roleId(string $name): int
    {
        return (int) Role::where('name', $name)->where('guard_name', 'web')->value('id');
    }

    /** @param array<string, array<string, bool>> $byRole role name => flags */
    protected function grant(FileHubFolder|FileHubDocument $item, array $byRole, bool $inherit = false): void
    {
        $rows = [];
        foreach ($byRole as $role => $flags) $rows[$this->roleId($role)] = $flags;
        $this->hub->setPermissions($this->owner, $item, $inherit, $rows);
        FileHubAccess::flush();
    }

    protected function folder(string $name, ?FileHubFolder $parent = null): FileHubFolder
    {
        $folder = $this->hub->createFolder($this->owner, $parent?->id, $name);
        FileHubAccess::flush();

        return $folder;
    }

    protected function file(FileHubFolder $folder, string $name = 'notes.txt', string $contents = 'hello', ?User $as = null, array $tags = []): FileHubDocument
    {
        $doc = $this->hub->upload($as ?? $this->owner, $folder->id, UploadedFile::fake()->createWithContent($name, $contents), null, $tags);
        FileHubAccess::flush();

        return $doc;
    }

    protected function sees(User $user, FileHubDocument $doc): bool
    {
        FileHubAccess::flush();

        return FileHubAccess::for($user)->documentQuery()->whereKey($doc->id)->exists();
    }
}
