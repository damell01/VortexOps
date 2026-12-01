<?php

namespace App\Notifications;

use App\Models\TeamAnnouncement;
use App\Models\User;
use App\Notifications\Channels\AnnouncementPush;
use App\Services\NotificationRouter;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;

#[DeleteWhenMissingModels]
class TeamAnnouncementAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public TeamAnnouncement $announcement) {}

    public function via(User $user): array
    {
        return array_keys(array_filter([
            'mail' => $this->announcement->email_requested && $user->wantsNotificationChannel('mail') && NotificationRouter::emailIsEnabled(),
            'database' => $this->announcement->in_app_requested && $user->wantsNotificationChannel('database'),
            AnnouncementPush::class => $this->announcement->push_requested && $user->wantsNotificationChannel('database'),
        ]));
    }

    public function shouldSend(User $user, string $channel): bool
    {
        $announcement = $this->announcement;

        return config('chatify-preview.available', false)
            && ! $announcement->is_preview
            && $announcement->status === 'published'
            && $announcement->starts_at->lte(now())
            && $announcement->ends_at->gt(now())
            && $announcement->recipients()->whereKey($user->id)->exists()
            && in_array($channel, $this->via($user), true);
    }

    public function toDatabase(User $user): array
    {
        return FilamentNotification::make()
            ->title(e($this->announcement->title))
            ->body(e($this->announcement->body))
            ->icon('heroicon-o-megaphone')
            ->getDatabaseMessage();
    }

    public function toMail(User $user): MailMessage
    {
        return (new MailMessage)
            ->subject($this->announcement->title)
            ->line($this->announcement->body);
    }
}
