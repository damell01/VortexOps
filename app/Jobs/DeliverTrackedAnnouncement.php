<?php

namespace App\Jobs;

use App\Models\TeamAnnouncement;
use App\Models\User;
use App\Notifications\TeamAnnouncementAlert;
use App\Notifications\Channels\AnnouncementPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class DeliverTrackedAnnouncement implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $backoff = 60;
    public int $timeout = 90;

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $delivery = DB::table('team_announcement_deliveries')->find($this->deliveryId);
        if (! $delivery || $delivery->status !== 'pending') return;

        $announcement = TeamAnnouncement::find($delivery->announcement_id);
        $user = User::find($delivery->user_id);
        if (! $announcement || ! $user || $announcement->is_preview || ! $announcement->tracked_delivery) return;
        if (! config('chatify-preview.available', false)) return;
        if ($announcement->status === 'paused') return; // resume queues pending deliveries
        if ($announcement->status !== 'published' || $announcement->ends_at->lte(now())) return;
        if ($announcement->starts_at->isFuture()) {
            // The recovery scheduler will enqueue this row when its revised start time arrives.
            return;
        }

        $channel = $delivery->channel === 'push' ? AnnouncementPush::class : $delivery->channel;
        $notification = new TeamAnnouncementAlert($announcement);
        if (! $notification->shouldSend($user, $channel)) {
            DB::table('team_announcement_deliveries')->where('id', $this->deliveryId)->where('status', 'pending')
                ->update(['status' => 'skipped', 'updated_at' => now()]);
            return;
        }

        // Claim before contacting an external provider. An uncertain delivery
        // must not be blindly repeated (the provider may have accepted it).
        $claimed = DB::table('team_announcement_deliveries')->where('id', $this->deliveryId)->where('status', 'pending')
            ->update(['status' => 'sending', 'updated_at' => now()]);
        if (! $claimed) return;

        try {
            $announcement->refresh();
            $user->refresh();
            if ($announcement->status === 'paused' || $announcement->starts_at->isFuture()) {
                DB::table('team_announcement_deliveries')->where('id', $this->deliveryId)->update(['status' => 'pending', 'updated_at' => now()]);
                // A resume may have happened before the pending state was restored.
                if ($announcement->fresh()?->status === 'published') self::dispatch($this->deliveryId)->delay($announcement->starts_at->isFuture() ? $announcement->starts_at : now()->addSeconds(5));
                return;
            }
            if (! $notification->shouldSend($user, $channel)) {
                DB::table('team_announcement_deliveries')->where('id', $this->deliveryId)->update(['status' => 'skipped', 'updated_at' => now()]);
                return;
            }
            if ($channel === AnnouncementPush::class) {
                $accepted = app(AnnouncementPush::class)->send($user, $notification);
            } else {
                Notification::sendNow($user, $notification, [$channel]);
                $accepted = true;
            }
            DB::table('team_announcement_deliveries')->where('id', $this->deliveryId)->where('status', 'sending')
                ->update(['status' => $accepted ? 'sent' : 'skipped', 'sent_at' => $accepted ? now() : null, 'updated_at' => now()]);
        } catch (\Throwable $e) {
            DB::table('team_announcement_deliveries')->where('id', $this->deliveryId)->where('status', 'sending')
                ->update(['status' => 'uncertain', 'updated_at' => now()]);
            report($e);
        }
    }
}
