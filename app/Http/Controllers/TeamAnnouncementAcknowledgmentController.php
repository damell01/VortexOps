<?php

namespace App\Http\Controllers;

use App\Models\TeamAnnouncement;
use App\Services\TeamCommunications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamAnnouncementAcknowledgmentController
{
    public function __invoke(Request $request, TeamAnnouncement $announcement): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && config('chatify-preview.available', false), 403);
        return DB::transaction(function () use ($request, $user, $announcement) {
        $announcement = TeamAnnouncement::lockForUpdate()->findOrFail($announcement->id);
        abort_if($announcement->is_preview && ! TeamCommunications::canAccess($user), 403);
        abort_unless($announcement->status === 'published' && $announcement->show_banner, 404);
        abort_unless($announcement->starts_at && $announcement->starts_at->lte(now()), 404);
        abort_unless($announcement->ends_at && $announcement->ends_at->gt(now()), 404);
        abort_unless($announcement->recipients()->whereKey($user->id)->exists(), 403);

        $token = $request->input('version');
        if ($token !== null) {
            abort_unless(is_string($token) && hash_equals($announcement->acknowledgmentToken(), $token), 409, 'Announcement changed. Refresh before acknowledging.');
        }

        DB::table('team_announcement_acknowledgments')->insertOrIgnore([
            'announcement_id' => $announcement->id,
            'user_id' => $user->id,
            'acknowledged_at' => now(),
        ]);

        return response()->json(['acknowledged' => true]);
        });
    }
}
