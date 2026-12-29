<?php

namespace App\Services;

use App\Models\Show;
use Illuminate\Support\Facades\DB;

/** Single execution gate for ordinary admin show deletion. */
final class AdminShowDeletion
{
    public static function canDelete(Show $show): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            && self::unblocked($show);
    }

    private static function unblocked(Show $show, bool $lock = false): bool
    {
        if (ManualWhatnotShowLink::hasOutstandingProposal($show, $lock)) {
            return false;
        }
        foreach ([$show->orders(), $show->deductionRequests(), $show->payouts(),
            $show->shippingSurcharges(), $show->streamers(), $show->streamerLogEntry(),
            $show->fulfillmentUsers()] as $relation) {
            // A locking current read avoids stale repeatable-read snapshots
            // (including when Filament wraps the action in a transaction).
            if ($lock ? $relation->lockForUpdate()->first() !== null : $relation->exists()) {
                return false;
            }
        }
        return true;
    }

    /** Do not trust authorization or proposal state captured when a modal opened. */
    public function delete(Show $record): bool
    {
        if (! (auth()->user()?->isAdmin() ?? false)) {
            return false;
        }

        return DB::transaction(function () use ($record): bool {
            // The proposal action locks both show rows before writing a match.
            // Holding the target row lock and making a fresh locking read of
            // the proposal prevents a concurrent stage from slipping past.
            $fresh = Show::query()->inChannelContext()->inBusinessContext()
                ->whereKey($record->getKey())->lockForUpdate()->first();
            if (! $fresh || ! (auth()->user()?->isAdmin() ?? false)
                || ! self::unblocked($fresh, true)) {
                return false;
            }

            return (bool) $fresh->delete();
        }, 3);
    }
}
