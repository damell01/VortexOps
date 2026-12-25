<?php

namespace App\FileHub;

use App\Filament\Pages\FileHub;
use App\Models\FileHubDocument;
use App\Models\FileHubFolder;
use App\Models\User;
use App\Notifications\VortexAlert;
use App\Services\NotificationRouter;
use App\Services\Notifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Sends File Hub notifications through the app's notification rules and each
 * person's preferences — but only ever to people who can open the item.
 *
 * Notifier::send() is not used on purpose: its rule-level extra email
 * addresses have no login to check, and a rule's audience could include
 * people the folder is hidden from. Here the rule picks who would hear and
 * File Hub's own access check is applied on top, person by person.
 */
final class FileHubNotifier
{
    /**
     * @param  iterable<User>  $involved  people the event is about (only used when the rule includes them)
     * @param  string  $ability  what each recipient must be able to do with the item
     */
    public static function send(string $event, FileHubDocument|FileHubFolder $item, string $title, string $body, iterable $involved = [], ?User $actor = null, string $ability = 'view'): int
    {
        if (Notifier::$muted) return 0;

        $recipients = app(NotificationRouter::class)->recipientsFor($event, $involved)
            ->filter(fn (User $u) => ! $actor || $u->id !== $actor->id)
            ->filter(fn (User $u) => FileHubAccess::for($u)->can($ability, $item));

        $url = $item instanceof FileHubDocument
            ? FileHub::getUrl(['folder' => $item->folder_id, 'doc' => $item->id], panel: 'admin')
            : FileHub::getUrl(['folder' => $item->id], panel: 'admin');

        $sent = 0;
        foreach ($recipients as $user) {
            try {
                $user->notify(new VortexAlert($event, $title, $body, 'info', ['Open in File Hub' => $url], 'heroicon-o-folder-open'));
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('File Hub notification failed', ['event' => $event, 'user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /** @return Collection<int, User> everyone who can open a folder */
    public static function folderViewers(FileHubFolder $folder): Collection
    {
        return User::query()->with('roles')->get()
            ->filter(fn (User $u) => FileHubAccess::for($u)->folder($folder)->view)
            ->values();
    }
}
