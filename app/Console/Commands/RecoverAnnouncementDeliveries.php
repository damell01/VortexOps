<?php

namespace App\Console\Commands;

use App\Jobs\DeliverTrackedAnnouncement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecoverAnnouncementDeliveries extends Command
{
    protected $signature = 'communications:recover-deliveries';
    protected $description = 'Recover pending announcement jobs and flag interrupted delivery attempts';

    public function handle(): int
    {
        if (! Schema::hasTable('team_announcement_deliveries')) return self::SUCCESS;

        // A worker may have died after an external provider accepted delivery.
        // Never blindly resend an interrupted claim.
        $uncertain = DB::table('team_announcement_deliveries')->where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => 'uncertain', 'updated_at' => now()]);

        $expired = DB::table('team_announcement_deliveries')->where('status', 'pending')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('team_announcements as a')
                ->whereColumn('a.id', 'team_announcement_deliveries.announcement_id')
                ->where(fn ($q) => $q->where('a.ends_at', '<=', now())->orWhere('a.status', 'archived')))
            ->update(['status' => 'skipped', 'updated_at' => now()]);

        if (! config('chatify-preview.available', false)) return self::SUCCESS;

        $ids = DB::table('team_announcement_deliveries')->where('status', 'pending')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('team_announcements as a')
                ->whereColumn('a.id', 'team_announcement_deliveries.announcement_id')
                ->where('a.tracked_delivery', true)->where('a.is_preview', false)
                ->where('a.status', 'published')->where('a.starts_at', '<=', now())->where('a.ends_at', '>', now()))
            ->orderBy('updated_at')->orderBy('id')->limit(250)->pluck('id');
        $queued = 0;
        foreach ($ids as $id) {
            // Throttle repeat recovery while a slow queue is catching up.
            if (! DB::table('team_announcement_deliveries')->where('id', $id)->where('status', 'pending')
                ->where('updated_at', '<=', now()->subMinutes(5))->update(['updated_at' => now()])) continue;
            DeliverTrackedAnnouncement::dispatch((int) $id);
            $queued++;
        }
        $this->info("Recovered {$queued} pending jobs; {$expired} expired; {$uncertain} interrupted attempts require review.");
        return self::SUCCESS;
    }
}
