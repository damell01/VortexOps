<?php
namespace App\Jobs;

use App\Models\Show;
use App\Models\WhatnotApiConnection;
use App\Services\WhatnotApiOrderApplier;
use App\Services\WhatnotApiShowAnalyticsApplier;
use App\Services\WhatnotSellerApiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class RetryShowAnalytics implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 120;
    public int $uniqueFor = 300;

    public bool $manual = false;

    public function __construct(public int $showId, bool $manual = false) { $this->manual = $manual; $this->onQueue('whatnot'); }
    public function uniqueId(): string { return (string) $this->showId; }

    public function handle(WhatnotSellerApiClient $client, WhatnotApiShowAnalyticsApplier $applier): void
    {
        try {
            $show = $this->manual ? Show::find($this->showId) : Show::readyForAnalytics()->find($this->showId);
            if ($this->manual && $show && ! $show->canRetryAnalyticsManually()) return;
            if (! $show || ! $show->whatnot_show_id || ! $show->whatnot_channel_id) return;
            $meta = is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
            if (! empty($meta['_analytics_api_generated_at'])) return;
            // Atomic guard also covers old queued retries and overlapping workers.
            $guardKey = 'whatnot:show-analytics-api-attempt:'.$show->id;
            $lastAttempt = $meta['_analytics_last_attempt_at'] ?? null;
            if ($lastAttempt) {
                try {
                    if (Carbon::parse($lastAttempt)->gt(now()->subMinutes(15))) return;
                } catch (\Throwable) {}
            }
            if (! Cache::add($guardKey, now()->toIso8601String(), now()->addMinutes(15))) return;

            $connection = WhatnotApiConnection::query()
                ->where('whatnot_channel_id', $show->whatnot_channel_id)
                ->where('enabled', true)
                ->first();

            if (! $connection || ! $connection->access_token) {
                Cache::forget($guardKey);
                // Do not silently report a queued retry as successful when no API call was made.
                Log::warning('Show analytics retry skipped: API connection unavailable', ['show_id' => $this->showId]);
                if (Schema::hasColumn('shows', 'analytics_sync_note')) {
                    $show->forceFill(['analytics_sync_note' => 'API retry could not run: channel API connection is disabled or missing a token.'])->save();
                }
                return;
            }

            // Persist the attempt even when Whatnot has not generated analytics yet.
            // The Shows modal reads this stamp instead of displaying "Not checked yet".
            if (WhatnotApiOrderApplier::writesAllowed()) {
                $payloadMeta = $show->raw_import_payload ?? [];
                if (! is_array($payloadMeta)) $payloadMeta = [];
                $payloadMeta['_analytics_last_attempt_at'] = now()->toIso8601String();
                $show->raw_import_payload = $payloadMeta;
                $show->save();
            }

            $response = $client->call($connection, 'show_analytics', (string) $show->whatnot_show_id);
            if (! $response->successful()) {
                throw new RuntimeException('Whatnot show analytics API returned HTTP '.$response->status());
            }

            $payload = $response->json();
            if (! is_array($payload)) {
                throw new RuntimeException('Whatnot show analytics API returned invalid JSON');
            }

            $result = $applier->apply((int) $show->whatnot_channel_id, $payload, ! WhatnotApiOrderApplier::writesAllowed());
            if (WhatnotApiOrderApplier::writesAllowed() && in_array($result['outcome'], ['not_ready', 'not_calculated'], true)) {
                $show->refresh();
                $columns = [];
                if (Schema::hasColumn('shows', 'analytics_sync_status')) {
                    $columns['analytics_sync_status'] = $result['outcome'] === 'not_ready' ? 'pending' : 'unavailable';
                }
                if (Schema::hasColumn('shows', 'analytics_sync_note')) {
                    $apiStatus = strtoupper((string) ($payload['calculation_status'] ?? ''));
                    $columns['analytics_sync_note'] = $result['outcome'] === 'not_ready'
                        ? ($apiStatus === 'PENDING'
                            ? 'Whatnot API reports PENDING. Seller Hub may already show preliminary figures; final API analytics are not generated yet. The next eligible sync will retry.'
                            : 'Whatnot API analytics are not ready yet ('.$apiStatus.'). The next eligible sync will retry.')
                        : 'Whatnot API reports that analytics will not be calculated for this show.';
                }
                if ($columns !== []) $show->forceFill($columns)->save();
            }
            Log::info('Show analytics API retry finished', [
                'show_id' => $this->showId,
                'outcome' => $result['outcome'],
                'writes_allowed' => WhatnotApiOrderApplier::writesAllowed(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Show analytics API retry failed', ['show_id' => $this->showId, 'error' => $e->getMessage()]);
            throw $e;
        }
    }
}
