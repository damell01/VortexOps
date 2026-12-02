<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Models\WebPushSubscription;
use App\Notifications\TeamAnnouncementAlert;
use App\Services\WebPushService;
use Illuminate\Support\Str;

class AnnouncementPush
{
    public function __construct(private WebPushService $push) {}

    public function send(User $user, TeamAnnouncementAlert $notification): bool
    {
        $announcement = $notification->announcement;
        $accepted = false;
        foreach (WebPushSubscription::where('user_id', $user->id)->limit(8)->get() as $device) {
            $accepted = $this->push->send($device, [
                'title' => $announcement->title,
                'body' => Str::limit($announcement->body, 180),
                'tag' => 'announcement-'.$announcement->id,
                'url' => '/admin',
            ]) || $accepted;
        }
        return $accepted;
    }
}
