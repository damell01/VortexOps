<?php

namespace App\Services;

use App\Models\Shipment;
use App\Models\Show;
use App\Models\ShowIngestionLog;
use App\Models\WhatnotBuyer;
use App\Models\WhatnotChannel;
use App\Models\WhatnotShowOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WhatnotReportingReconciler
{
    private const ORDER_PAGE_SIZE = 100;

    public function __construct(
        private readonly WhatnotScraper $scraper,
        private readonly WhatnotDataNormalizer $normalizer,
    ) {}

    public function discoverShows(WhatnotChannel $channel, ?callable $progress = null, ?Carbon $since = null): array
    {
        $progress && $progress('discovery: scanning Seller Hub Current, Upcoming, and Past with Scrapling');
        $index = $this->scraper->fetchSellerHubIndex($channel->whatnot_username, false, $progress, $since?->toDateString());
        $created = $updated = $skipped = $flagged = 0;

        $groups = [
            'current' => (array) ($index['current'] ?? []),
            'upcoming' => (array) ($index['upcoming'] ?? []),
            'past' => (array) ($index['past'] ?? []),
        ];
        $totalSeen = array_sum(array_map('count', $groups));
        if ($totalSeen === 0) {
            throw new \RuntimeException('Seller Hub returned zero Current, Upcoming, and Past shows; refusing to treat an empty page as authoritative.');
        }

        $seenIds = [];
        foreach ($groups as $state => $rows) {
            foreach ($rows as $raw) {
                if (! is_array($raw)) { $skipped++; continue; }
                $liveId = strtolower(trim((string) ($raw['live_id'] ?? $raw['whatnot_live_id'] ?? '')));
                if ($liveId === '') { $skipped++; continue; }
                $seenIds[$liveId] = true;

                // A collector payload cannot author or replace manager review metadata.
                unset($raw['_manual_whatnot_review']);
                $normalized = $this->normalizer->normalizeShow($raw);
                $title = trim((string) ($normalized['title'] ?? $raw['title'] ?? ''));
                $date = $normalized['show_date'] ?? $raw['show_date'] ?? null;
                if ($title === '' || ! $date) { $skipped++; continue; }

                // Whatnot UUID is globally unique in our schema. Never create a
                // duplicate merely because a channel context was wrong.
                $show = Show::query()->where('whatnot_show_id', $liveId)->first();
                // Shows from the hourly import often carry the live id only in
                // their link. Match those too, or a show whose date was saved
                // wrong (UTC) gets a second, corrected copy beside it instead
                // of being corrected.
                $show ??= Show::query()->whereNull('whatnot_show_id')
                    ->whereNull('raw_import_payload->_manual_whatnot_review')
                    ->where('detail_url', 'like', '%'.$liveId.'%')
                    ->orderBy('id')->first();
                // CSV exports contain no UUID. Attach a uniquely matching CSV
                // shell instead of creating another copy during later discovery.
                if (! $show) {
                    $csvMatches = Show::where('whatnot_channel_id', $channel->id)
                        ->whereNull('whatnot_show_id')->whereNull('raw_import_payload->_manual_whatnot_review')->whereDate('show_date', $date)->get()
                        ->filter(function (Show $candidate) use ($title) {
                            $payload = is_array($candidate->raw_import_payload) ? $candidate->raw_import_payload : [];
                            $normalize = fn ($value) => (string) \Illuminate\Support\Str::of((string) $value)->lower()->squish()->replaceMatches('/[^\\pL\\pN]+/u', '');
                            return (isset($payload['_analytics_csv']) || ($payload['source'] ?? null) === 'whatnot_analytics_csv')
                                && $normalize($candidate->title) === $normalize($title);
                        })->values();
                    if ($csvMatches->count() === 1) $show = $csvMatches->first();
                }
                $channelMismatch = $show && $show->whatnot_channel_id && (int) $show->whatnot_channel_id !== (int) $channel->id;

                $previousRaw = $show && is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
                $fields = array_filter([
                    'whatnot_channel_id' => $channelMismatch ? $show->whatnot_channel_id : $channel->id,
                    'channel_attribution_suspect' => $channelMismatch ? true : ($show?->channel_attribution_suspect ?? false),
                    'whatnot_show_id' => $liveId,
                    'title' => $title,
                    'show_date' => $date,
                    // Seller Hub rows usually carry the time only in their text;
                    // read it from there when the scraper sent none. That
                    // fallback only fills a missing time: one already on the
                    // show (set by hand) stays.
                    'start_time' => $normalized['start_time'] ?? $raw['start_time']
                        ?? ($show?->start_time ? null : \App\Support\ShowTimeText::fromPayload($raw, $date, $title)),
                    'end_time' => $normalized['end_time'] ?? $raw['end_time'] ?? null,
                    'detail_url' => $raw['detail_url'] ?? $raw['open_url'] ?? ('https://www.whatnot.com/dashboard/live/'.$liveId),
                    'import_source' => 'auto_whatnot',
                    'last_synced_at' => now(),
                    'raw_import_payload' => array_merge($previousRaw, $raw, [
                        '_seller_hub_state' => $state,
                        '_seller_hub_seen_at' => now()->toIso8601String(),
                        // Which channels' Seller Hub (scraped after switching to and
                        // verifying that account) listed this show. The channel repair
                        // uses it to tell which channel a show really belongs to.
                        '_seller_hub_channels' => array_values(array_unique(array_map('intval', array_merge(
                            (array) ($previousRaw['_seller_hub_channels'] ?? []), [$channel->id]
                        )))),
                    ]),
                ], fn ($v) => $v !== null);

                if ($show) {
                    $show->forceFill($fields)->save();
                    $updated++;
                } else {
                    $fields['status'] = 'draft';
                    $fields['created_by'] = null;
                    $show = Show::create($fields);
                    $show->detectStreamers();
                    $created++;
                }
            }
        }

        // A formerly-upcoming show disappearing is suspicious, not proof of a
        // cancellation. Flag it for reconciliation instead of silently deleting
        // or cancelling a legitimate show.
        $future = Show::query()
            ->where('whatnot_channel_id', $channel->id)
            ->where('import_source', 'auto_whatnot')
            ->whereDate('show_date', '>=', today())
            ->get();
        foreach ($future as $show) {
            $raw = is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
            if (($raw['_seller_hub_state'] ?? null) !== 'upcoming' || isset($seenIds[strtolower((string) $show->whatnot_show_id)])) continue;
            $raw['_seller_hub_missing_since'] ??= now()->toIso8601String();
            $show->forceFill(['raw_import_payload' => $raw])->saveQuietly();
            $flagged++;
        }

        $progress && $progress("discovery: {$created} created, {$updated} refreshed, {$skipped} skipped, {$flagged} missing-upcoming flagged");
        return array_merge(compact('created', 'updated', 'skipped', 'flagged'), [
            'counts' => [
                'current' => count($groups['current']),
                'upcoming' => count($groups['upcoming']),
                'past' => count($groups['past']),
            ],
        ]);
    }

    public function reconcileOrders(WhatnotChannel $channel, Carbon $since, int $batchSize = 25, ?callable $progress = null): array
    {
        $batchSize = max(1, min(30, $batchSize));

        $shows = Show::query()
            ->where('whatnot_channel_id', $channel->id)
            ->whereDate('show_date', '>=', $since->toDateString())
            ->whereDate('show_date', '<=', \App\Support\BusinessTime::local()->toDateString())
            ->whereNotIn('status', ['cancelled'])
            ->whereNotNull('whatnot_show_id')
            ->withCount('orders')
            ->orderByRaw('CASE WHEN (SELECT COUNT(*) FROM whatnot_show_orders WHERE whatnot_show_orders.show_id = shows.id) > 5000 THEN 0 WHEN (SELECT COUNT(*) FROM whatnot_show_orders WHERE whatnot_show_orders.show_id = shows.id) = 0 THEN 1 ELSE 2 END')
            ->orderBy('show_date')
            ->orderBy('id')
            ->get();

        $checked = $replaced = $created = $rejected = $skipped = 0;

        foreach ($shows->chunk($batchSize) as $chunk) {
            $sources = [];
            $byKey = [];

            foreach ($chunk as $show) {
                $liveId = $this->liveId($show);
                if (! $liveId) {
                    $skipped++;
                    continue;
                }

                $sources[] = ['live_id' => $liveId, 'show_key' => $show->id];
                $byKey[(string) $show->id] = $show;
            }

            if ($sources === []) {
                continue;
            }

            $progress && $progress('orders: scraping '.count($sources).' show(s) as one verified channel batch');
            $rowsByShow = $this->scraper->fetchOrdersForShows($sources, $channel->whatnot_username, false, $progress);

            foreach ($sources as $source) {
                $key = (string) $source['show_key'];
                $show = $byKey[$key] ?? null;
                if (! $show) {
                    continue;
                }

                $checked++;

                if (! array_key_exists($key, $rowsByShow) && ! array_key_exists((int) $key, $rowsByShow)) {
                    $rejected++;
                    $progress && $progress("orders: show #{$show->id} rejected — scraper returned no keyed result");
                    continue;
                }

                $rows = $rowsByShow[$key] ?? $rowsByShow[(int) $key] ?? [];

                if (! is_array($rows)) {
                    $rejected++;
                    $progress && $progress("orders: show #{$show->id} rejected — scraper returned a non-array result");
                    continue;
                }

                $incomingCount = count($rows);

                // Whatnot currently serves the orders table in 100-row pages. If the
                // scraper returns exactly one full page, we cannot prove the result is
                // complete unless pagination metadata says so. The batch scraper does
                // not currently expose that proof to PHP, therefore fail closed here.
                // This prevents a truncated 100-row scrape from deleting authoritative
                // rows that may exist beyond page one.
                if ($incomingCount === self::ORDER_PAGE_SIZE) {
                    $rejected++;
                    $progress && $progress(
                        "orders: show #{$show->id} protected — exactly ".self::ORDER_PAGE_SIZE.
                        ' rows returned; pagination completeness is ambiguous, existing rows preserved'
                    );
                    Log::warning('Whatnot order reconciliation protected an ambiguous full page', [
                        'show_id' => $show->id,
                        'whatnot_show_id' => $show->whatnot_show_id,
                        'existing_rows' => WhatnotShowOrder::where('show_id', $show->id)->count(),
                        'incoming_rows' => $incomingCount,
                    ]);
                    continue;
                }

                if (! $this->orderBatchLooksPlausible($show, $rows)) {
                    $rejected++;
                    $progress && $progress("orders: show #{$show->id} rejected — implausible row count {$incomingCount}");
                    continue;
                }

                $before = WhatnotShowOrder::where('show_id', $show->id)->count();

                // Never delete historical rows based on an unverified source-filtered
                // scrape. Keep existing associations intact until a separate,
                // auditable reconciliation can prove each order's owning live ID.
                // persistShowOrders is idempotent for known order IDs and adds only
                // new rows that pass its contamination safeguards.
                $result = DB::transaction(function () use ($show, $rows) {
                    $result = $this->scraper->persistShowOrders($show, $rows);
                    $show->updateQuietly(['last_synced_at' => now()]);
                    return $result;
                });

                $newRows = (int) ($result['created'] ?? 0);
                // Existing orders are preserved; no rows were replaced.
                $created += $newRows;
                ShowIngestionLog::create([
                    'show_id' => $show->id,
                    'whatnot_channel_id' => $channel->id,
                    'source' => 'whatnot_orders',
                    'status' => 'success',
                    'raw_payload' => [
                        'show_title' => $show->title,
                        'show_date' => $show->show_date?->toDateString(),
                        'whatnot_show_id' => $show->whatnot_show_id,
                        'orders_before' => $before,
                        'orders_imported' => $newRows,
                        'orders_replaced' => 0,
                    ],
                ]);
                $progress && $progress("orders: show #{$show->id} imported {$newRows} new order row(s); {$before} existing row(s) preserved");
            }
        }

        $buyers = $this->rebuildBuyers($channel, $since);
        $progress && $progress("buyers: {$buyers['created']} created, {$buyers['updated']} updated");

        return compact('checked', 'replaced', 'created', 'rejected', 'skipped', 'buyers');
    }

    public function backfillAnalytics(WhatnotChannel $channel, Carbon $since, ?int $limit = 25, ?callable $progress = null, ?array $onlyShowIds = null): array
    {
        $progress && $progress(
            'analytics: checking ended shows for @'.$channel->whatnot_username.
            ' since '.$since->toDateString().' (30 minutes after a known end, or confirmed completed)'
        );

        // A null/zero limit means no artificial cap: process every incomplete show.
        // Explicit limits are still honored for smoke tests or targeted runs.
        $batchSize = $limit === null || $limit <= 0 ? null : max(1, (int) $limit);
        // Coverage and targeting must use the same population. Older imports
        // sometimes have a UUID only inside detail_url, so recover it before
        // deciding that a due show cannot be targeted.
        $dueShows = Show::query()
            ->where('whatnot_channel_id', $channel->id)
            ->whereDate('show_date', '>=', $since->toDateString())
            ->readyForAnalytics()
            ->when($onlyShowIds !== null, fn ($query) => $query->whereKey($onlyShowIds), fn ($query) => $query->missingAnalytics())
            // Yesterday's and today's shows always go first, whatever their
            // status: one tried too early (partial, or not published yet) must
            // not wait behind a week of first-time checks. Then the backlog in
            // the same order as Show Data Audit: first-time checks, partial
            // rows, then old unavailable rows whose retry window has elapsed.
            ->orderByRaw('CASE WHEN show_date >= ? THEN 0 ELSE 1 END', [\App\Support\BusinessTime::local()->subDay()->toDateString()])
            ->orderByRaw("CASE
                WHEN analytics_sync_status IS NULL THEN 0
                WHEN analytics_sync_status = 'partial' THEN 1
                WHEN analytics_sync_status = 'unavailable' THEN 2
                ELSE 3
            END")
            ->orderByDesc('show_date')
            ->orderByDesc('id')
            ->get();

        $targets = [];
        $targetMetadata = [];
        $unresolved = 0;
        foreach ($dueShows as $show) {
            $liveId = $this->liveId($show);
            if (! $liveId) {
                $unresolved++;
                continue;
            }
            if (Cache::has('whatnot-analytics-retry:'.$channel->id.':'.strtolower($liveId))) {
                $progress && $progress("analytics: show #{$show->id} deferred by retry cooldown");
                continue;
            }
            if (! $show->whatnot_show_id) {
                // A UUID recovered from detail_url may already belong to an older,
                // canonical row. Never let recovery violate the unique index or
                // abort analytics for the rest of the channel.
                $owner = Show::query()
                    ->where('whatnot_show_id', $liveId)
                    ->whereKeyNot($show->getKey())
                    ->first();

                if ($owner) {
                    $unresolved++;
                    $progress && $progress(
                        "analytics: show #{$show->id} UUID collision with canonical show #{$owner->id} ({$liveId}); ".
                        'skipping duplicate candidate for manual reconciliation'
                    );
                    Log::warning('Whatnot analytics UUID recovery collision', [
                        'show_id' => $show->id,
                        'canonical_show_id' => $owner->id,
                        'whatnot_show_id' => $liveId,
                        'channel' => $channel->whatnot_username,
                    ]);
                    continue;
                }

                try {
                    $show->forceFill(['whatnot_show_id' => $liveId])->saveQuietly();
                } catch (\Illuminate\Database\QueryException $e) {
                    // Protect against a concurrent process assigning the same UUID
                    // after the ownership check but before this write.
                    $owner = Show::query()
                        ->where('whatnot_show_id', $liveId)
                        ->whereKeyNot($show->getKey())
                        ->first();

                    if ($owner) {
                        $unresolved++;
                        $progress && $progress(
                            "analytics: show #{$show->id} UUID collision with canonical show #{$owner->id} ({$liveId}); ".
                            'skipping duplicate candidate for manual reconciliation'
                        );
                        Log::warning('Whatnot analytics UUID recovery collision after concurrent write', [
                            'show_id' => $show->id,
                            'canonical_show_id' => $owner->id,
                            'whatnot_show_id' => $liveId,
                            'channel' => $channel->whatnot_username,
                        ]);
                        continue;
                    }

                    throw $e;
                }
            }
            $payload = is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
            $payload['_analytics_last_attempt_at'] = now()->toIso8601String();
            $show->forceFill(['raw_import_payload' => $payload])->saveQuietly();
            $targets[] = $liveId;
            $targetMetadata[strtolower($liveId)] = [
                'title' => $show->title,
                'show_date' => $show->show_date ? \Illuminate\Support\Carbon::parse($show->show_date)->toDateString() : null,
            ];
            if ($batchSize !== null && count($targets) >= $batchSize) {
                break;
            }
        }
        $targets = array_values(array_unique($targets));

        if ($unresolved > 0) {
            $progress && $progress("analytics: {$unresolved} due show(s) still have no recoverable Whatnot UUID; leaving them due rather than silently excluding them");
        }

        if ($targets === []) {
            $progress && $progress('analytics: no missing analytics targets remain for this channel');
            return ['updated' => 0, 'failed' => 0, 'skipped' => 0];
        }

        $progress && $progress('analytics: targeting '.count($targets).' incomplete show(s)'.($batchSize === null ? ' (all)' : ''));

        // Keep browser batches small, but exhaust every analytics candidate that
        // can actually be matched for this channel during this run. Never retry a
        // returned UUID in the same run: a show can legitimately remain incomplete
        // when Whatnot has not published settlement/duration yet.
        $updated = $failed = $skipped = 0;
        $seen = [];
        $pendingTargets = array_values(array_unique($targets));
        $batchNumber = 0;

        while ($pendingTargets !== []) {
            if (($deadline = config('vortex.whatnot.runtime_deadline')) && microtime(true) >= (float) $deadline - 30) {
                $progress && $progress('analytics: overnight window ending; remaining targets left due for next night');
                break;
            }
            $batchNumber++;
            $progress && $progress(
                'analytics: batch '.$batchNumber.' requesting '.count($pendingTargets).
                ' not-yet-attempted target(s)'
            );

            $rawRows = $this->scraper->fetchHistoricalAnalytics(
                since: $since->toDateString(),
                channelUsername: $channel->whatnot_username,
                onProgress: $progress,
                targetLiveIds: $pendingTargets,
                batchSize: 10,
                targetMetadata: array_intersect_key($targetMetadata, array_flip(array_map('strtolower', $pendingTargets))),
            );

            if ($rawRows === []) {
                // An empty browser batch can be caused by navigation, hydration,
                // authentication, or transport trouble. It is not proof that all
                // requested UUIDs are unavailable, so leave every target due.
                $failed += count($pendingTargets);
                $progress && $progress(
                    'analytics: browser batch returned no rows; '.
                    count($pendingTargets).' target(s) left due for retry (not marked unavailable)'
                );
                break;
            }

            $returnedIds = [];
            foreach ($rawRows as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $returnedId = strtolower(trim((string) ($raw['whatnot_live_id'] ?? $raw['live_id'] ?? '')));
                if ($returnedId !== '') {
                    $returnedIds[$returnedId] = true;
                }
            }

            if ($returnedIds === []) {
                $progress && $progress('analytics: batch returned no identifiable UUIDs; stopping to avoid a retry loop');
                break;
            }

            $pendingTargets = array_values(array_filter(
                $pendingTargets,
                fn ($id) => ! isset($returnedIds[strtolower(trim((string) $id))])
            ));

            foreach ($rawRows as $raw) {
            if (! is_array($raw)) {
                $skipped++;
                continue;
            }

            $liveId = strtolower(trim((string) ($raw['whatnot_live_id'] ?? $raw['live_id'] ?? '')));
            if ($liveId === '' || isset($seen[$liveId])) {
                $skipped++;
                continue;
            }
            $seen[$liveId] = true;

            $show = Show::query()
                ->where('whatnot_channel_id', $channel->id)
                ->where(function ($q) use ($liveId) {
                    $q->where('whatnot_show_id', $liveId)
                        ->orWhere('detail_url', 'like', '%'.$liveId.'%');
                })
                ->first();

            if (! $show) {
                $skipped++;
                $progress && $progress("analytics: Seller Hub uuid={$liveId} is not in this channel's database yet; discovery will import it");
                continue;
            }

            // A browser/network/navigation failure is not evidence that
            // analytics are unavailable. The scraper returns an identifiable
            // transient row so this UUID counts as attempted but remains due.
            if (($raw['_analytics_transient_failure'] ?? false) === true) {
                $failed++;
                $note = trim((string) ($raw['_analytics_failure_note'] ?? 'Transient Seller Hub analytics failure.'));
                $show->forceFill([
                    'analytics_sync_note' => $note,
                    'analytics_unavailable_at' => null,
                ])->saveQuietly();
                Cache::put('whatnot-analytics-retry:'.$channel->id.':'.strtolower($liveId), true,
                    str_contains($note, 'not present in the scanned') && $show->show_date < today()->subDays(7) ? now()->addDay() : now()->addHour());
                $progress && $progress("analytics: show #{$show->id} transient failure · {$note} · left due for retry");
                continue;
            }

            try {
                $normalized = $this->normalizer->normalizeShow($raw);

                // Whatnot explicitly reporting a zero-minute duration on a show
                // at least two calendar days old means the scheduled show never
                // actually happened. Do not confuse this with a missing/null
                // duration, which remains eligible for analytics retry.
                $explicitZeroDuration = array_key_exists('show_duration', $raw)
                    && $raw['show_duration'] !== null
                    && (int) $raw['show_duration'] === 0;
                $showDate = $show->show_date ? \Illuminate\Support\Carbon::parse($show->show_date)->startOfDay() : null;
                $isOldEnoughNoShow = $showDate
                    && $showDate->lte(now()->startOfDay()->subDays(2));

                // A zero duration can be a delayed/broken metric for a real show.
                // Sales, buyers, or views are positive evidence that it happened.
                $hasActivity = collect(['gross_revenue', 'whatnot_net', 'completed_earnings', 'units_sold', 'buyers_count', 'total_views'])
                    ->contains(fn ($field) => (float) ($normalized[$field] ?? $raw[$field] ?? 0) > 0);
                if ($explicitZeroDuration && $isOldEnoughNoShow && ! $hasActivity) {
                    $showId = $show->id;
                    $showDateDisplay = $showDate->toDateString();
                    $previousStatus = $show->status;

                    // Preserve the row and its audit/relationship history, but remove
                    // confirmed no-shows from every operational/reporting total. The
                    // audit page already excludes cancelled rows. Hard-deleting here
                    // is unsafe because shows can have NO ACTION/SET NULL/CASCADE
                    // relationships even when Whatnot reports a zero-minute stream.
                    $show->forceFill([
                        'status' => 'cancelled',
                        'analytics_sync_status' => 'unavailable',
                        'analytics_sync_note' => 'Automatically excluded: Whatnot reported a 0-minute duration at least 2 days after the scheduled show.',
                        'analytics_unavailable_at' => now(),
                        'last_analytics_synced_at' => now(),
                        'last_synced_at' => now(),
                    ])->save();

                    ShowIngestionLog::create([
                        'show_id' => $showId,
                        'whatnot_channel_id' => $channel->id,
                        'source' => 'whatnot_show_analytics',
                        'status' => 'success',
                        'raw_payload' => [
                            'show_title' => $show->title,
                            'show_date' => $showDateDisplay,
                            'whatnot_show_id' => $liveId,
                            'event' => 'no_show_excluded',
                            'show_duration' => 0,
                            'previous_status' => $previousStatus,
                            'new_status' => 'cancelled',
                        ],
                    ]);

                    $updated++;
                    $progress && $progress(
                        "analytics: show #{$showId} excluded as no-show · {$showDateDisplay} · Whatnot reported 0-minute duration at least 2 days after scheduled date"
                    );
                    continue;
                }

                $fields = [];
                foreach (['gross_revenue','whatnot_net','completed_earnings','avg_order_value','giveaway_spend','units_sold','giveaways_count','buyers_count','first_time_buyers','returning_buyers','shares_count','max_concurrent_viewers','total_views','show_duration'] as $field) {
                    if (($normalized[$field] ?? null) !== null) {
                        $fields[$field] = $normalized[$field];
                    }
                }

                if ($fields === []) {
                    $failed++;
                    $progress && $progress("analytics: show #{$show->id} returned no usable metrics");
                    continue;
                }

                // The API may finish while the browser is navigating. Never let a
                // late Seller Hub response overwrite already-generated API values.
                $show->refresh();
                $currentMeta = is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
                if (! empty($currentMeta['_analytics_api_generated_at'])) {
                    $skipped++;
                    $progress && $progress("analytics: show #{$show->id} skipped; official API already generated");
                    continue;
                }

                $beforeAnalytics = [];
                foreach (array_keys($fields) as $field) {
                    $beforeAnalytics[$field] = $show->{$field};
                }

                $fields['last_synced_at'] = now();
                $fields['last_analytics_synced_at'] = now();
                $fields['raw_import_payload'] = array_merge(is_array($show->raw_import_payload) ? $show->raw_import_payload : [], $raw);
                $show->forceFill($fields)->save();
                Cache::forget('whatnot-analytics-retry:'.$channel->id.':'.strtolower($liveId));

                $changes = [];
                foreach ($beforeAnalytics as $field => $beforeValue) {
                    $afterValue = $show->{$field};
                    if ((string) ($beforeValue ?? '') !== (string) ($afterValue ?? '')) {
                        $changes[$field] = ['before' => $beforeValue, 'after' => $afterValue];
                    }
                }

                $fresh = $show->fresh();
                $analyticsComplete = $fresh->gross_revenue !== null
                    && $fresh->show_duration !== null
                    // Seller Hub's current settled/net metric is Completed Earnings.
                    // Do not mark a positive-gross show complete until it is captured.
                    && ((float) $fresh->gross_revenue <= 0 || (float) ($fresh->completed_earnings ?? 0) > 0);
                $fresh->forceFill([
                    'analytics_sync_status' => $analyticsComplete ? 'complete' : 'partial',
                    'analytics_sync_note' => $analyticsComplete
                        ? 'Seller Hub analytics imported.'
                        : 'Seller Hub analytics reached; one or more optional/settlement metrics are still unavailable.',
                    'analytics_unavailable_at' => null,
                ])->saveQuietly();
                $updated++;

                ShowIngestionLog::create([
                    'show_id' => $show->id,
                    'whatnot_channel_id' => $channel->id,
                    'source' => 'whatnot_show_analytics',
                    'status' => 'success',
                    'raw_payload' => [
                        'show_title' => $show->title,
                        'show_date' => $show->show_date?->toDateString(),
                        'whatnot_show_id' => $liveId,
                        'analytics_status' => $fresh->analytics_sync_status,
                        'changed_fields' => $changes,
                        'changed_count' => count($changes),
                        'analytics' => $raw,
                    ],
                ]);

                $fresh = $fresh->fresh();
                $netDisplay = $fresh->whatnot_net === null
                    ? 'unavailable'
                    : '$'.number_format((float) $fresh->whatnot_net, 2);

                $progress && $progress(
                    "analytics: show #{$show->id} updated · {$fresh->show_date} · gross $".
                    number_format((float) ($fresh->gross_revenue ?? 0), 2).
                    " · net {$netDisplay} · status {$fresh->analytics_sync_status}"
                );
            } catch (\Throwable $e) {
                $failed++;
                $progress && $progress("analytics: show #{$show->id} failed — {$e->getMessage()}");
                Log::warning('Channel-wide Whatnot analytics update failed', [
                    'show_id' => $show->id,
                    'channel' => $channel->whatnot_username,
                    'exception' => $e->getMessage(),
                ]);
            }
            }
        }

        $progress && $progress(
            'analytics: channel walk complete · '.number_format(count($seen)).
            " unique show(s) returned · {$updated} updated · {$failed} failed · {$skipped} skipped · ".
            number_format(count($pendingTargets)).' unavailable/not matched this run'
        );

        return compact('updated', 'failed', 'skipped');
    }

    public function reconcileShipments(WhatnotChannel $channel, Carbon $since, int $batchSize = 25, ?callable $progress = null, ?int $maxShows = null): array
    {
        $batchSize = max(1, min(30, $batchSize));
        $shows = Show::query()->where('whatnot_channel_id', $channel->id)
            ->whereDate('show_date', '>=', $since->toDateString())->whereDate('show_date', '<=', \App\Support\BusinessTime::local()->toDateString())
            ->whereNotIn('status', ['cancelled'])->whereNotNull('whatnot_show_id')->orderBy('show_date')->orderBy('id')
            ->when($maxShows !== null, fn ($q) => $q->limit(max(1, $maxShows)))->get();
        $checked = $created = $updated = $skipped = 0;

        foreach ($shows->chunk($batchSize) as $chunk) {
            $before = Shipment::whereIn('show_id', $chunk->pluck('id'))->count();
            $progress && $progress("shipments: scraping {$chunk->count()} show(s)");
            $result = $this->scraper->refreshShipmentsForShows($chunk, $channel->whatnot_username);
            $after = Shipment::whereIn('show_id', $chunk->pluck('id'))->count();
            $chunkCreated = max(0, $after - $before);
            $chunkUpdated = max(0, (int) ($result['updated'] ?? 0) - $chunkCreated);
            $created += $chunkCreated;
            $updated += $chunkUpdated;
            $skipped += (int) ($result['skipped_shows'] ?? 0);
            $checked += $chunk->count();

            ShowIngestionLog::create([
                'whatnot_channel_id' => $channel->id,
                'source' => 'whatnot_shipments',
                'status' => 'success',
                'raw_payload' => [
                    'shows_checked' => $chunk->count(),
                    'show_ids' => $chunk->pluck('id')->values()->all(),
                    'created' => $chunkCreated,
                    'updated' => $chunkUpdated,
                    'skipped' => (int) ($result['skipped_shows'] ?? 0),
                ],
            ]);
        }

        return compact('checked', 'created', 'updated', 'skipped');
    }

    private function rebuildBuyers(WhatnotChannel $channel, Carbon $since): array
    {
        $usernames = WhatnotShowOrder::query()->join('shows', 'whatnot_show_orders.show_id', '=', 'shows.id')
            ->where('shows.whatnot_channel_id', $channel->id)->whereDate('shows.show_date', '>=', $since->toDateString())
            ->whereNotNull('whatnot_show_orders.buyer_username')->where('whatnot_show_orders.buyer_username', '<>', '')
            ->distinct()->pluck('whatnot_show_orders.buyer_username');
        $created = $updated = 0;

        foreach ($usernames as $username) {
            $agg = WhatnotShowOrder::query()->join('shows', 'whatnot_show_orders.show_id', '=', 'shows.id')
                ->where('shows.whatnot_channel_id', $channel->id)->whereDate('shows.show_date', '>=', $since->toDateString())
                ->where('whatnot_show_orders.buyer_username', $username)
                ->selectRaw('COUNT(*) as total_orders, SUM(whatnot_show_orders.total_price) as lifetime_spend, MIN(whatnot_show_orders.show_date) as first_purchase_date, MAX(whatnot_show_orders.show_date) as last_purchase_date, MAX(whatnot_show_orders.buyer_display_name) as display_name')->first();
            $totalOrders = (int) ($agg->total_orders ?? 0);
            $lifetimeSpend = (float) ($agg->lifetime_spend ?? 0);
            $attrs = ['total_orders' => $totalOrders, 'lifetime_spend' => $lifetimeSpend, 'avg_order_value' => $totalOrders > 0 ? round($lifetimeSpend / $totalOrders, 2) : null, 'first_purchase_date' => $agg->first_purchase_date ?? null, 'last_purchase_date' => $agg->last_purchase_date ?? null, 'display_name' => ($agg->display_name ?? null) ?: null];
            $buyer = WhatnotBuyer::where('username', $username)->first();
            if ($buyer) {
                $buyer->update($attrs);
                $updated++;
            } else {
                WhatnotBuyer::create(['username' => $username] + $attrs);
                $created++;
            }
        }

        if ($usernames->isNotEmpty()) {
            DB::statement('UPDATE whatnot_show_orders o JOIN whatnot_buyers b ON b.username = o.buyer_username SET o.whatnot_buyer_id = b.id WHERE o.whatnot_buyer_id IS NULL AND o.buyer_username IS NOT NULL');
        }

        return compact('created', 'updated');
    }

    private function orderBatchLooksPlausible(Show $show, array $rows): bool
    {
        $count = count($rows);
        if ($count > 5000) return false;
        $units = (int) ($show->units_sold ?? 0);
        if ($units > 0 && $count > max(500, ($units * 3) + 100)) return false;

        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row)) return false;
            $id = trim((string) ($row['order_id'] ?? ''));
            if ($id !== '') $ids[] = $id;
        }
        if (count($ids) > 20 && count(array_unique($ids)) < (int) floor(count($ids) * 0.8)) return false;

        return true;
    }

    private function liveId(Show $show): ?string
    {
        foreach ([$show->whatnot_show_id, $show->detail_url, $show->raw_import_payload] as $value) {
            if ($liveId = $this->findLiveId($value)) {
                return $liveId;
            }
        }

        // Older imports sometimes stored the Whatnot identity only in their
        // ingestion log. A log attached to this exact show is safe evidence.
        $payloads = ShowIngestionLog::query()
            ->where('show_id', $show->id)
            ->whereNotNull('raw_payload')
            ->orderByDesc('id')
            ->limit(25)
            ->pluck('raw_payload');

        foreach ($payloads as $payload) {
            if ($liveId = $this->findLiveId($payload)) {
                // Persist recovered identity only when another canonical show
                // does not already own it. Collision handling remains fail-closed.
                $owner = Show::query()
                    ->where('whatnot_show_id', $liveId)
                    ->where('id', '<>', $show->id)
                    ->first();

                if (! $owner) {
                    $show->forceFill([
                        'whatnot_show_id' => $liveId,
                        'detail_url' => $show->detail_url ?: 'https://www.whatnot.com/dashboard/live/'.$liveId,
                    ])->saveQuietly();

                    ShowIngestionLog::create([
                        'show_id' => $show->id,
                        'whatnot_channel_id' => $show->whatnot_channel_id,
                        'source' => 'whatnot_identity_recovery',
                        'status' => 'success',
                        'raw_payload' => ['event' => 'uuid_recovered_from_show_history', 'live_id' => $liveId],
                    ]);
                }

                return $liveId;
            }
        }

        return null;
    }

    private function findLiveId(mixed $value): ?string
    {
        if (is_string($value)) {
            return preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $value, $m)
                ? strtolower($m[0])
                : null;
        }

        if (! is_array($value)) {
            return null;
        }

        foreach (['whatnot_live_id', 'live_id', 'whatnot_show_id', 'show_id', 'detail_url', 'open_url', 'url', 'href'] as $key) {
            if (array_key_exists($key, $value) && ($liveId = $this->findLiveId($value[$key]))) {
                return $liveId;
            }
        }

        foreach ($value as $item) {
            if ($liveId = $this->findLiveId($item)) {
                return $liveId;
            }
        }

        return null;
    }
}
