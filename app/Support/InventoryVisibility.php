<?php

namespace App\Support;

use App\Models\InventoryLocation;
use App\Models\Setting;
use App\Models\User;

/**
 * Which locations a person is allowed to see stock in.
 *
 * Streamers need to look at main inventory — they cannot ask for a case to be
 * sent to them if they cannot see one exists. But "main inventory" is not the
 * same as "everything": another streamer's shelf, the damaged bin and the
 * returns pile are none of their business, and showing them turns a useful
 * screen into a list to scroll past.
 *
 * So the answer is configured rather than guessed, in one place, and every
 * screen that shows stock asks here instead of writing its own rule. The
 * alternative — each list deciding for itself — is how one page ends up
 * stricter than another and nobody can say which is right.
 *
 * A streamer always sees their own location whatever the setting says. It is
 * theirs; hiding it would leave them unable to see what they were sent.
 */
class InventoryVisibility
{
    /** Admins are allowed every location unless explicitly hidden on that location. */
    public static function adminCanSeeLocation(?User $user, int $locationId): bool
    {
        if ($user === null) return false;
        if ($user->isOwner()) return true;
        if (! $user->isAdmin()) return false;
        $raw = Setting::get('inventory_hidden_admins:' . $locationId);
        $hidden = is_array($raw) ? $raw : json_decode((string) ($raw ?? '[]'), true);
        return ! in_array((int) $user->id, array_map('intval', is_array($hidden) ? $hidden : []), true);
    }

    public static function adminVisibleLocationIds(User $user): array
    {
        return InventoryLocation::query()->pluck('id')->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => self::adminCanSeeLocation($user, $id))->values()->all();
    }

    /** Locations chosen in Settings as visible to streamers. */
    public const SETTING_KEY = 'streamer_visible_location_ids';

    /**
     * Location ids this user may see stock in, or null for "no limit".
     *
     * Null rather than "every id" so callers can skip the filter entirely for
     * an admin: a whereIn against every row is a slower way of saying nothing.
     *
     * @return array<int, int>|null
     */
    public static function locationIdsFor(?User $user): ?array
    {
        if (self::$unrestrictedDepth > 0 || ($user !== null && $user->isOwner())) return null;
        if ($user === null) return [];
        // Fulfillment managers may inspect stock across locations, but StockGate
        // and resource policies continue to deny every stock mutation.
        if ($user->isFulfillmentAdmin() && ! $user->isAdmin() && ! self::isReadOnlyStreamer($user)) return null;

        // Memoised per request: the stock and movement global scopes ask on
        // every query, and the admin answer reads one setting per location.
        $key = $user->id . ':' . ($user->streamer?->id ?? 'none');
        $memo = request()->attributes->get('vx.inventory.visibility', []);
        if (array_key_exists($key, $memo)) return $memo[$key];
        if ($user->isShowSupervisor() && ! $user->canSeeShowMoney()) {
            // The shared warehouses they run, plus their own shelf.
            $ids = array_values(array_unique(array_merge(
                InventoryLocation::query()->whereNull('streamer_id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
                static::ownLocationIds($user),
            )));
        } elseif ($user->isAdmin()) {
            // An admin who also streams still sees every location they are
            // not hidden from; isReadOnlyStreamer() keeps them from changing
            // stock outside their own shelf.
            $ids = self::adminVisibleLocationIds($user);
        } else {
            $own = static::ownLocationIds($user);
            $ids = $own ?: array_values(array_filter([InventoryLocation::mainId()], fn ($id) => $id !== null));
        }
        $memo[$key] = $ids;
        request()->attributes->set('vx.inventory.visibility', $memo);
        return $ids;
    }

    /**
     * Only users whose effective access is the streamer role are read-only.
     * Admin and owner access always takes precedence when roles are combined:
     * an admin who also streams retains the same administrative capabilities
     * as any other admin. Streamer Supervisors retain their separately granted
     * warehouse permissions (StockGate::runsWarehouseStock).
     */
    public static function isReadOnlyStreamer(?User $user = null): bool
    {
        $user ??= auth()->user();
        return $user !== null && ! $user->isOwner() && ! $user->isAdmin() && ! $user->isShowSupervisor()
            && ($user->hasRole('streamer') || ($user->streamer?->isStreamer() ?? false));
    }

    /** Owners and admins (streaming or not) may pick "All locations" on inventory screens. */
    public static function seesAllLocations(?User $user = null): bool
    {
        $user ??= auth()->user();
        return $user !== null && ($user->isOwner() || ($user->isAdmin() && (! $user->isShowSupervisor() || $user->canSeeShowMoney())));
    }

    private static int $unrestrictedDepth = 0;

    /** Internal stock bookkeeping must see both sides; UI authorization stays at the action boundary. */
    public static function withoutLocationRestrictions(callable $callback): mixed
    {
        self::$unrestrictedDepth++;
        try {
            return $callback();
        } finally {
            self::$unrestrictedDepth--;
        }
    }

    public static function flushMemo(): void
    {
        if (app()->bound('request')) request()->attributes->remove('vx.inventory.visibility');
    }

    public static function restrictionsSuspended(): bool
    {
        return self::$unrestrictedDepth > 0;
    }

    /**
     * Locations whose stock is *shown* to this user on inventory screens.
     *
     * Same as locationIdsFor(), except that admins, rather than everything,
     * see the business's own locations — Main and other shared ones — and
     * not streamers' shelves. A streamer's shelf is theirs to run
     * (StockGate); on the business's screens it only crowded Main's numbers.
     * The product list itself is not narrowed by this: an admin still sees
     * every product, counted at the shared locations.
     *
     * @return array<int, int>|null
     */
    public static function shownLocationIdsFor(?User $user): ?array
    {
        $ids = static::locationIdsFor($user);
        return $ids ?? InventoryLocation::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Null inherits global access; an empty list explicitly grants no locations. */
    public static function overrideForStreamer(?int $streamerId): ?array
    {
        if (!$streamerId) return null;
        $raw = Setting::get('streamer_inventory_locations:' . $streamerId);
        if ($raw === null || $raw === '') return null;
        $ids = json_decode((string) $raw, true);
        if (!is_array($ids)) return [];
        return array_values(array_unique(array_map('intval', $ids)));
    }

    public static function saveOverride(int $streamerId, array $data): void
    {
        abort_unless(auth()->user()?->isAdmin() || auth()->user()?->isOwner(), 403);
        $enabled = (bool) ($data['inventory_location_override_enabled'] ?? false);
        $ids = $data['inventory_location_override_ids'] ?? [];
        validator(['ids' => $ids], ['ids' => 'array', 'ids.*' => 'integer|exists:inventory_locations,id'])->validate();
        Setting::set('streamer_inventory_locations:' . $streamerId,
            $enabled ? json_encode(array_values(array_unique(array_map('intval', $ids)))) : '');
    }

    /** The same policy for report picking, validation, posting and retries. */
    public static function reportLocationIdsForStreamer(?int $streamerId): array
    {
        $override = static::overrideForStreamer($streamerId);
        if ($override !== null) return array_values(array_unique([...$override, ...static::mainStorageIds()]));
        return array_values(array_unique([
            ...static::configuredForStreamers(),
            ...InventoryLocation::where('streamer_id', $streamerId)->whereNotNull('streamer_id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ]));
    }

    /** Main warehouse stock remains visible even when a streamer has a custom location override. */
    private static function mainStorageIds(): array
    {
        return array_map('intval', array_keys(InventoryLocation::activeOptionsByType('main_storage')));
    }

    /** Whether this user's view of stock is limited at all. */
    public static function isLimited(?User $user): bool
    {
        return static::locationIdsFor($user) !== null;
    }

    /**
     * The locations Settings makes visible to streamers.
     *
     * Unset is not the same as empty. Nothing configured means nobody has made
     * the decision yet, and the sensible reading of that is "the main store" —
     * which is what a streamer is looking at when they want stock. An explicit
     * empty selection is a decision, and it is honoured: streamers then see
     * only their own shelf.
     *
     * @return array<int, int>
     */
    public static function configuredForStreamers(): array
    {
        $raw = Setting::get(static::SETTING_KEY);

        if ($raw === null || $raw === '') {
            return array_keys(InventoryLocation::activeOptionsByType('main_storage'));
        }

        $ids = is_array($raw) ? $raw : json_decode($raw, true);

        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * The streamer's own shelves.
     *
     * @return array<int, int>
     */
    public static function ownLocationIds(User $user): array
    {
        $streamerId = $user->streamer?->id;

        if (! $streamerId) {
            return [];
        }

        return InventoryLocation::where('streamer_id', $streamerId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Where this user can send stock to — their own inventory.
     *
     * A streamer with no location of their own has nowhere to send anything,
     * which is a setup problem rather than a permission one, so it comes back
     * as null and the caller says so.
     */
    public static function destinationFor(?User $user): ?InventoryLocation
    {
        if (! $user?->streamer?->id) {
            return null;
        }

        return InventoryLocation::where('streamer_id', $user->streamer->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();
    }

    /**
     * Locations this user can move stock *out of*.
     *
     * Their own is excluded: moving stock from your shelf to your shelf is not
     * a transfer, and offering it invites a movement that nets to nothing but
     * still lands in the audit trail.
     *
     * @return array<int, string>
     */
    public static function sourceOptionsFor(?User $user): array
    {
        $visible = static::locationIdsFor($user);
        $own     = $user ? static::ownLocationIds($user) : [];

        $query = InventoryLocation::where('status', 'active');

        if ($visible !== null) {
            $query->whereIn('id', $visible);
        }

        if ($own !== []) {
            $query->whereNotIn('id', $own);
        }

        return $query->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Options for the Settings control, so the list matches what exists. */
    public static function selectableLocations(): array
    {
        return InventoryLocation::where('status', 'active')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
