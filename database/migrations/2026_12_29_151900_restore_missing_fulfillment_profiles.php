<?php

use App\Models\User;
use App\Services\UserTeamProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // The existing role assignment contract provisions a team profile.
        // Legacy role holders may predate that hook. Only restore a missing
        // profile; never reactivate inactive people or change existing pay.
        User::query()->whereHas('roles', fn ($roles) => $roles->where('name', 'fulfillment')->where('guard_name', 'web'))
            ->whereDoesntHave('streamer')->chunkById(100, function ($users): void {
                foreach ($users as $user) {
                    DB::transaction(function () use ($user): void {
                        $current = User::query()->lockForUpdate()->find($user->id);
                        if ($current && $current->isFulfillment() && ! $current->isStreamerAssistant()
                            && ! $current->streamer()->exists()) {
                            app(UserTeamProfileService::class)->sync($current);
                        }
                    });
                }
            });
    }

    public function down(): void
    {
        // Keep legitimate team profiles and any work recorded after repair.
    }
};
