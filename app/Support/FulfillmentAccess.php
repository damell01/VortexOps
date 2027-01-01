<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Who may do what in the Fulfillment Center. One place, so every page and service agrees. */
final class FulfillmentAccess
{
    /** Fulfillment admins, admins and the owner run the floor. */
    public static function isManager(?User $user): bool
    {
        return (bool) ($user && ($user->isOwner() || $user->isAdmin() || $user->isFulfillmentAdmin()));
    }

    /** Account creation is narrower than operational manager access. */
    public static function canCreateWorker(?User $user): bool
    {
        return (bool) ($user && self::moduleEnabled()
            && ($user->isOwner() || (!$user->isStreamerAssistant() && $user->hasAnyRole(['admin', 'super_admin', 'fulfillment_admin'])))
            && !NavVisibility::isReadOnlyForUser(\App\Filament\Pages\FulfillmentHome::class, $user));
    }

    /** This is a narrow worker directory, not general admin-account management. */
    public static function canViewWorkerAccounts(?User $user): bool
    {
        return (bool) ($user && self::moduleEnabled()
            && ($user->isOwner() || (!$user->isStreamerAssistant() && $user->hasAnyRole(['admin', 'super_admin', 'fulfillment_admin'])))
            && !NavVisibility::isHiddenForUser(\App\Filament\Pages\FulfillmentUsers::class, $user));
    }

    public static function canManageWorkerAccounts(?User $user): bool
    {
        return self::canViewWorkerAccounts($user)
            && !NavVisibility::isReadOnlyForUser(\App\Filament\Pages\FulfillmentUsers::class, $user)
            && !NavVisibility::isReadOnlyForUser(\App\Filament\Pages\FulfillmentHome::class, $user);
    }

    /** Anyone who works in fulfillment, managers included. */
    public static function isMember(?User $user): bool
    {
        return (bool) ($user && (self::isManager($user) || ($user->isFulfillment() && $user->streamer()->where('status','!=','inactive')->exists())));
    }

    /** May this person act on this run (pack, scan, flag)? Managers always; members when they are on it. */
    public static function canWorkRun(?User $user, int $runId): bool
    {
        if (! $user) return false;
        if (self::isManager($user)) return true;
        if (! self::isMember($user)) return false;

        // Historical contributors retain their audit records, not control of a released show.
        $run = DB::table('fulfillment_runs')->where('id', $runId)->first();
        if (!$run) return false;
        if ($run->station_id === null && in_array($run->status, \App\Models\FulfillmentRun::OPEN, true)) {
            return DB::table('show_fulfillment_user')->where('show_id', $run->show_id)->where('user_id', $user->id)->exists();
        }
        return DB::table('fulfillment_run_packers')->where('run_id', $runId)->where('user_id', $user->id)->exists()
            || DB::table('fulfillment_runs')->join('show_fulfillment_user', 'show_fulfillment_user.show_id', '=', 'fulfillment_runs.show_id')
                ->where('fulfillment_runs.id', $runId)->where('show_fulfillment_user.user_id', $user->id)->exists();
    }

    public static function moduleEnabled(): bool
    {
        return AdminModules::isEnabled('fulfillment');
    }
}
