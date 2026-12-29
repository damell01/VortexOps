<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // The catalog already enables ready email on fresh installs. Existing
        // installations may have saved the old in-app-only event rule.
        $rules = json_decode((string) Setting::get('notification_rules', '{}'), true);
        if (! is_array($rules) || ! is_array($rules['fulfillment_show_ready'] ?? null)
            || ($rules['fulfillment_show_ready']['email'] ?? true) !== false) return;

        DB::transaction(function () use ($rules) {
            // Do not start emailing people who had no choice while this channel
            // was unavailable. Keep any saved choice; unset choices opt in.
            User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', ['fulfillment', 'fulfillment_admin']))
                ->chunkById(100, function ($users) {
                    foreach ($users as $user) {
                        $preferences = (array) $user->notification_preferences;
                        if (array_key_exists('email', (array) ($preferences['fulfillment_show_ready'] ?? []))) continue;
                        $preferences['fulfillment_show_ready'] = [
                            ...(array) ($preferences['fulfillment_show_ready'] ?? []),
                            'email' => false,
                        ];
                        $user->forceFill(['notification_preferences' => $preferences])->saveQuietly();
                    }
                });

            $rules['fulfillment_show_ready']['email'] = true;
            Setting::set('notification_rules', json_encode($rules));
        });
    }

    public function down(): void
    {
        // The previous event rule and any subsequent owner change are unknown.
    }
};
