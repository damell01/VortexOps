<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

class InventoryLocation extends Model
{
    use LogsActivity;

    protected $fillable = [
        'name',
        'type',
        'streamer_id',
        'business_id',
        'whatnot_channel_id',
        'status',
        'notes',
    ];

    /**
     * Locations are almost always rendered with their streamer, and lazy
     * loading is disabled outside production, so several pages fataled the
     * first time they touched it. Always loading it removes a whole class of
     * LazyLoadingViolationException without hunting every call site.
     */
    protected $with = ['streamer'];

    /** Apply the inventory display policy to selectors and location pages. */
    public function scopeVisibleTo(\Illuminate\Database\Eloquent\Builder $query, ?User $user = null): \Illuminate\Database\Eloquent\Builder
    {
        $user ??= auth()->user();
        // Queued reports and internal jobs have no interactive inventory viewer.
        if ($user === null) return $query;
        $ids = \App\Support\InventoryVisibility::locationIdsFor($user);
        return $ids === null ? $query : $query->whereIn($query->qualifyColumn('id'), $ids);
    }

    private static function visibleOptions(array $options): array
    {
        if (! auth()->check()) return $options;
        $ids = \App\Support\InventoryVisibility::locationIdsFor(auth()->user());
        return $ids === null ? $options : array_intersect_key($options, array_flip($ids));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty();
    }

    public function streamer(): BelongsTo
    {
        return $this->belongsTo(Streamer::class);
    }

    /** For a streamer's own location: their business, so it lists under it. */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** The businesses a shared location is for; none means everyone. */
    public function businesses(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Business::class);
    }

    /** Types a business's streamers draw from; returns and damaged stock are not sold from. */
    public const POOL_TYPES = ['main_storage', 'streamer_inventory', 'fulfillment', 'other'];

    /**
     * Whether a business has storage of its own. If it does, its streamers
     * draw from that instead of the shared Main Storage.
     */
    public static function businessHasPool(?int $businessId): bool
    {
        return $businessId > 0 && static::query()
            ->whereHas('businesses', fn ($b) => $b->whereKey($businessId))->whereNull('streamer_id')
            ->where('status', 'active')->whereIn('type', self::POOL_TYPES)
            ->exists();
    }

    /** "Everyone", the business's name, or the streamer's: who this location is for. */
    public function audience(): string
    {
        return match (true) {
            $this->streamer_id !== null => 'streamer',
            $this->sharedBusinessIds() !== [] => 'business',
            default => 'everyone',
        };
    }

    public function audienceLabel(): string
    {
        return match ($this->audience()) {
            'streamer' => $this->streamer?->name ?? 'A streamer',
            'business' => $this->sharedBusinessNames(),
            default => 'Everyone',
        };
    }

    /** @return list<int> */
    public function sharedBusinessIds(): array
    {
        return ($this->relationLoaded('businesses') ? $this->businesses : $this->businesses()->get(['businesses.id']))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The locations whose items belong to the same list as this one, for
     * pickers that should not mix one business's stock with another's.
     *
     * A business's location (or a streamer's shelf in that business) groups
     * with every location of that business. A location for everyone groups
     * with the other locations for everyone and the shelves of streamers
     * whose business has no storage of its own.
     *
     * @return list<int>
     */
    public function catalogueGroupIds(): array
    {
        $businessIds = $this->sharedBusinessIds();
        if ($this->streamer_id !== null && $this->business_id) {
            $businessIds[] = (int) $this->business_id;
        }
        $businessIds = array_values(array_unique($businessIds));

        $query = static::query()->withoutGlobalScopes();
        if ($businessIds !== []) {
            $query->where(fn ($q) => $q->whereHas('businesses', fn ($b) => $b->whereIn('businesses.id', $businessIds))
                ->orWhere(fn ($q) => $q->whereNotNull('streamer_id')->whereIn('business_id', $businessIds)));
        } else {
            $pooled = Business::query()->pluck('id')->filter(fn ($id) => static::businessHasPool((int) $id))->map(fn ($id) => (int) $id)->all();
            $query->whereDoesntHave('businesses')
                ->where(fn ($q) => $q->whereNull('streamer_id')->orWhereNull('business_id')->orWhereNotIn('business_id', $pooled ?: [0]));
        }

        return array_values(array_unique(array_merge([(int) $this->id], $query->pluck('id')->map(fn ($id) => (int) $id)->all())));
    }

    /** "Estill Distribution" or "Estill Distribution & Vortex Collects". */
    public function sharedBusinessNames(): string
    {
        $names = ($this->relationLoaded('businesses') ? $this->businesses : $this->businesses()->get())
            ->sortBy('sort_order')->map(fn ($b) => $b->short_name ?: $b->name)->values();

        return match ($names->count()) {
            0 => 'Everyone',
            1 => ($this->relationLoaded('businesses') ? $this->businesses : $this->businesses()->get())->first()->name,
            default => $names->join(', ', ' & '),
        };
    }

    /** Channel this location's stock is grouped under for reporting/costing. */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(WhatnotChannel::class, 'whatnot_channel_id');
    }

    /** Limit to the admin's currently active channel (App\Support\ChannelContext), if any. */
    public function scopeInChannelContext(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Support\ChannelContext::isScoped()
            ? $query->where('whatnot_channel_id', \App\Support\ChannelContext::currentId())
            : $query;
    }

    /**
     * Stock at this location, for items that still exist.
     *
     * Products are soft-deleted, so their stock rows survive them — deliberately,
     * because the movement history behind those rows is the record of what
     * happened and deleting it would be worse. But the rows kept counting: an
     * item deleted from inventory went on being listed here and included in this
     * location's totals, which reads as the deletion having silently failed.
     *
     * whereHas applies the product's own soft-delete scope, so a restored item
     * comes back into the count without anything else being written.
     */
    public function stock(): HasMany
    {
        // The whereHas that used to be here is a global scope on InventoryStock
        // now, so this is every screen's behaviour rather than only this one's.
        return $this->hasMany(InventoryStock::class);
    }

    /**
     * Every stock row, including those belonging to deleted items.
     *
     * For the places that genuinely need the raw rows — reconciling history, or
     * working out what a restore would bring back.
     */
    public function allStock(): HasMany
    {
        return $this->hasMany(InventoryStock::class)
            ->withoutGlobalScope(InventoryStock::LIVE_PRODUCT_SCOPE);
    }

    public function movementsFrom(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'from_location_id');
    }

    public function movementsTo(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'to_location_id');
    }

    /** All active locations as id→name array, cached 5 min. */
    public static function activeOptions(): array
    {
        $options = cache()->remember('inv_loc:active', 300, fn () =>
            static::where('status', 'active')->orderBy('name')->pluck('name', 'id')->toArray()
        );
        return static::visibleOptions($options);
    }

    /**
     * Where received stock lands when nothing more specific has been said.
     *
     * A pallet is unloaded into one place and sorted afterwards, so answering
     * "which location?" for every line while holding a box is the same answer
     * typed repeatedly. Set once under Settings — call it Staging, Receiving,
     * Back Room, whatever the place is actually called.
     *
     * Falls through to the only active location when there is just one, which
     * is the case where the question has no content at all.
     */
    /** The business's main warehouse: Main Warehouse by name, else the first active main storage. */
    public static function mainId(): ?int
    {
        $id = static::query()->whereNull('streamer_id')->where('status', 'active')->where(fn ($q) => $q->where('type', 'main_storage')->orWhereIn(\Illuminate\Support\Facades\DB::raw('LOWER(name)'), ['main warehouse', 'main storage', 'main']))
            ->orderByRaw("CASE WHEN LOWER(name) = 'main warehouse' THEN 0 WHEN LOWER(name) = 'main storage' THEN 1 WHEN LOWER(name) = 'main' THEN 2 ELSE 3 END")->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Give a product with no stock line anywhere a zero line at Main, so a
     * product added from a sheet lists under Main and can be counted there.
     */
    public static function tieToMain(int $productId): void
    {
        $main = static::mainId();
        if ($main && ! InventoryStock::withoutGlobalScopes()->where('inventory_item_id', $productId)->exists()) {
            InventoryStock::withoutGlobalScopes()->firstOrCreate(['inventory_item_id' => $productId, 'inventory_location_id' => $main], ['quantity' => 0]);
        }
    }

    public static function defaultReceivingId(): ?int
    {
        $configured = Setting::get('default_receiving_location_id');

        if ($configured && static::visibleTo()->where('id', $configured)->where('status', 'active')->exists()) {
            return (int) $configured;
        }

        $options = static::activeOptions();

        return count($options) === 1 ? (int) array_key_first($options) : null;
    }

    /** Active locations filtered by type, cached 5 min. */
    public static function activeOptionsByType(string $type): array
    {
        $options = cache()->remember("inv_loc:type:{$type}", 300, fn () =>
            static::where('type', $type)->where('status', 'active')->orderBy('name')->pluck('name', 'id')->toArray()
        );
        return static::visibleOptions($options);
    }

    /** Bust location option caches when a location is saved or deleted. */
    protected static function booted(): void
    {
        // A name typed or imported with a stray space (" Main Warehouse") looked
        // the same everywhere but matched nothing when a page filtered by name.
        static::saving(function (self $location) {
            if (is_string($location->name)) $location->name = trim($location->name);
        });

        $bust = function () {
            \App\Support\InventoryVisibility::flushMemo();
            cache()->forget('inv_loc:active');
            foreach (['main_storage', 'streamer_inventory', 'returned', 'damaged', 'fulfillment', 'other'] as $type) {
                cache()->forget("inv_loc:type:{$type}");
            }
        };

        static::saved($bust);
        static::deleted($bust);
    }

    public static function typeLabels(): array
    {
        return [
            'main_storage' => 'Main Storage',
            'streamer_inventory' => 'Streamer Inventory',
            'returned' => 'Returned',
            'damaged' => 'Damaged',
            'fulfillment' => 'Fulfillment',
            'other' => 'Other',
        ];
    }

    public static function statusLabels(): array
    {
        return [
            'active' => 'Active',
            'inactive' => 'Inactive',
        ];
    }
}
