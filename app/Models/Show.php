<?php

namespace App\Models;

use App\Models\Concerns\AuditsUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Show extends Model
{
    use LogsActivity, AuditsUpdates;

    // AuditsUpdates records the real diff for status transitions; LogsActivity's
    // (empty) auto "updated" entry is suppressed. Scoped to status so frequent
    // metric re-imports don't flood the audit log.
    protected static array $doNotRecordEvents = ['updated'];

    /**
     * Stamped into notes by reconcileEndedShowState() (SyncWhatnotReporting)
     * for a show 12+ hours past its scheduled time with zero orders,
     * shipments, units sold, gross, or net — a strong but not certain sign it
     * never aired. scopeMissingAnalytics() treats a flagged show as resolved
     * rather than leaving it in the retry pool forever: once nothing turned
     * up on the ground, there is nothing left for another analytics fetch to
     * find, so it belongs in a human review queue (Super Admin > No-Show
     * Cleanup) instead of being hammered on every future sync.
     */
    public const NO_ACTIVITY_FLAG = '[SYSTEM] Past show has no Whatnot sales, orders, shipments, gross, or net data. Verify whether the show happened or was cancelled.';

    /** @return array<int,string> */
    public function auditableFields(): array
    {
        return ['status'];
    }

    protected $fillable = [
        'house_cut_override',
        'whatnot_channel_id',
        'channel_attribution_suspect',
        'financials_revised_after_lock',
        'revision_notes',
        'whatnot_show_id',
        'cover_image_url',
        'title',
        'show_date',
        'start_time',
        'end_time',
        'units_sold',
        'gross_revenue',
        'whatnot_net',
        'fulfillment_notes',
        'is_slow_pack',
        'show_format',
        'title_tags',
        'title_tags_version',
        'whatnot_fees',
        'whatnot_payout_amount',
        'last_synced_at',
        'analytics_sync_status',
        'analytics_sync_note',
        'analytics_unavailable_at',
        'tips',
        'paper_sales_gross',
        'paper_sales_units',
        'paper_sales_notes',
        'sales_reconciled',
        'show_duration',
        'import_source',
        'detail_url',
        'completed_earnings',
        'avg_order_value',
        'giveaway_spend',
        'giveaways_count',
        'buyers_count',
        'first_time_buyers',
        'returning_buyers',
        'shares_count',
        'max_concurrent_viewers',
        'total_views',
        'avg_order_rating',
        'raw_import_payload',
        'ai_streamer_suggestion',
        'status',
        'status_changed_at',
        'notes',
        'created_by',
        'shipping_surcharge_count',
        'shipping_surcharge_total',
    ];

    protected $casts = [
        'house_cut_override'          => 'decimal:2',
        'show_date'                   => 'date',
        'start_time'                  => 'datetime',
        'end_time'                    => 'datetime',
        'fulfillment_ended_at'        => 'datetime',
        'status_changed_at'           => 'datetime',
        'channel_attribution_suspect' => 'boolean',
        'title_tags'                  => 'array',
        'financials_revised_after_lock' => 'boolean',
        'gross_revenue'          => 'decimal:2',
        'whatnot_net'            => 'decimal:2',
        'is_slow_pack'           => 'boolean',
        'whatnot_fees'           => 'decimal:2',
        'whatnot_payout_amount'  => 'decimal:2',
        'last_synced_at'         => 'datetime',
        'last_analytics_synced_at' => 'datetime',
        'analytics_unavailable_at' => 'datetime',
        'tips'                   => 'decimal:2',
        'paper_sales_gross'      => 'decimal:2',
        'sales_reconciled'       => 'boolean',
        'raw_import_payload'     => 'array',
        'ai_streamer_suggestion' => 'array',
        'units_sold'             => 'integer',
        'show_duration'          => 'integer',
        'completed_earnings'     => 'decimal:2',
        'avg_order_value'        => 'decimal:2',
        'giveaway_spend'         => 'decimal:2',
        'avg_order_rating'       => 'decimal:2',
        'giveaways_count'        => 'integer',
        'buyers_count'           => 'integer',
        'first_time_buyers'      => 'integer',
        'returning_buyers'       => 'integer',
        'shares_count'           => 'integer',
        'max_concurrent_viewers' => 'integer',
        'total_views'              => 'integer',
        'shipping_surcharge_count' => 'integer',
        'shipping_surcharge_total' => 'decimal:2',
    ];

    public function scopeWithPayoutCost(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->withSum('payouts', 'calculated_payout')
            ->withSum('payouts', 'loan_repayment_deducted');
    }

    /** Per-instance memo — the table calls profitAndLoss() twice per row (state + tooltip). */
    private ?array $profitAndLossCache = null;

    /**
     * Per-show profit & loss — the single source of truth for the P&L Summary
     * card and the Net Margin column. Margin = (Whatnot net + tips) − approved
     * COGS − streamer payouts, where COGS is the sum of the latest deduction
     * request's line totals. Uses loaded relations / withSum aggregates when
     * present (and explicit queries otherwise) so it stays cheap on list views
     * and safe with lazy loading disabled.
     *
     * @return array{gross: float, net: float, tips: float, cogs: float, cogs_recorded: bool, cogs_source: ?string, cogs_record_id: ?int, payouts: float, payout_cost: float, margin: float, margin_pct: float}
     */
    public function profitAndLoss(): array
    {
        if ($this->profitAndLossCache !== null) {
            return $this->profitAndLossCache;
        }

        $gross = (float) $this->gross_revenue;
        // Whatnot's Completed Earnings is the best settled/net figure once it
        // exists. Until the streamer report supplies COGS, use it as the
        // operating revenue base rather than showing a $0 Show Net simply
        // because Total Estimated Earnings was not captured.
        $completed = $this->completed_earnings;
        $estimated = $this->whatnot_net;
        $net = $completed !== null
            ? (float) $completed
            : (float) ($estimated ?? 0);
        $tips  = (float) $this->tips;

        // A processed/approved deduction is the authoritative COGS source.
        // If none exists, use the admin-approved streamer's recorded product
        // cost. Never add the two: they represent the same inventory expense.
        $dr = $this->relationLoaded('latestDeductionRequest')
            ? $this->getRelation('latestDeductionRequest')
            : $this->latestDeductionRequest()->with('lines')->first();

        $cogs = 0.0;
        $cogsSource = null;
        $cogsRecordId = null;
        $cogsRecorded = $dr && in_array($dr->status, ['approved', 'processed'], true);
        if ($cogsRecorded) {
            $cogs = (float) ($dr->relationLoaded('lines')
                ? $dr->lines->sum('line_total')
                : $dr->lines()->sum('line_total'));
            $cogsSource = 'deduction_request';
            $cogsRecordId = $dr->id;
        } else {
            $entry = $this->relationLoaded('streamerLogEntry')
                ? $this->getRelation('streamerLogEntry')
                : $this->streamerLogEntry()->first();

            if ($entry?->status === 'admin_approved' && $entry->product_cost !== null) {
                $cogs = (float) $entry->product_cost;
                $cogsRecorded = true;
                $cogsSource = 'streamer_log';
                $cogsRecordId = $entry->id;
            }
        }

        // Repaying loan principal reduces cash paid without reducing compensation expense.
        if (array_key_exists('payouts_sum_loan_repayment_deducted', $this->getAttributes())) {
            $payouts = (float) $this->payouts_sum_calculated_payout;
            $loanPrincipal = (float) $this->payouts_sum_loan_repayment_deducted;
        } else {
            $lines = $this->payouts()->get(['calculated_payout', 'loan_repayment_deducted']);
            $payouts = (float) $lines->sum('calculated_payout');
            $loanPrincipal = (float) $lines->sum('loan_repayment_deducted');
        }
        $payoutCost = round($payouts + $loanPrincipal, 2);

        $base = $net + $tips;
        $margin = round($base - $cogs - $payoutCost, 2);

        return $this->profitAndLossCache = [
            'gross'      => round($gross, 2),
            'net'        => round($net, 2),
            'tips'       => round($tips, 2),
            'cogs'       => round($cogs, 2),
            'cogs_recorded' => $cogsRecorded,
            // Which record supplied the cost, for breakdowns; never used in the figures.
            'cogs_source' => $cogsSource,
            'cogs_record_id' => $cogsRecordId,
            'payouts'    => round($payouts, 2),
            'payout_cost' => $payoutCost,
            'margin'     => $margin,
            'margin_pct' => $base > 0.0 ? round($margin / $base * 100, 1) : 0.0,
        ];
    }

    public function getNetProfitAttribute(): float
    {
        return $this->profitAndLoss()['margin'];
    }

    /**
     * Audience engagement, derived from the analytics fields imported with each
     * show. Conversion is buyers ÷ peak viewers (falling back to total views).
     *
     * @return array{peak_viewers:int, total_views:int, shares:int, buyers:int, first_time:int, returning:int, rating:?float, conversion_pct:?float, has_data:bool}
     */
    public function engagement(): array
    {
        $peak      = (int) ($this->max_concurrent_viewers ?? 0);
        $views     = (int) ($this->total_views ?? 0);
        $buyers    = (int) ($this->buyers_count ?? 0);
        $firstTime = (int) ($this->first_time_buyers ?? 0);
        $returning = (int) ($this->returning_buyers ?? 0);

        $denominator = $peak > 0 ? $peak : $views;

        return [
            'peak_viewers'   => $peak,
            'total_views'    => $views,
            'shares'         => (int) ($this->shares_count ?? 0),
            'buyers'         => $buyers,
            'first_time'     => $firstTime,
            'returning'      => $returning,
            'rating'         => $this->avg_order_rating !== null ? (float) $this->avg_order_rating : null,
            'conversion_pct' => $denominator > 0 ? round($buyers / $denominator * 100, 1) : null,
            'has_data'       => ($peak + $views + $buyers + $firstTime + $returning) > 0,
        ];
    }

    protected static function booted(): void
    {
        // Model::clearBootedModels() (called between tests by Laravel's test
        // TestCase::tearDown()) re-triggers booted() on next use — reset the
        // request-scoped outlier cache here too, or a test's static cache entry
        // would otherwise outlive the RefreshDatabase reset and serve stale data
        // to the next test that happens to reuse the same streamer id.
        static::$priorRevenuesCache = [];

        // Stamp status_changed_at whenever the show enters a new status (and on
        // create), so the pipeline board can show accurate time-in-status.
        static::creating(function (Show $show) {
            $show->status_changed_at ??= now();
        });

        static::updating(function (Show $show) {
            if ($show->isDirty('status')) {
                $show->status_changed_at = now();
            }
        });

        // The AuditsUpdates trait records the populated status-change audit entry.
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logAll()->logOnlyDirty();
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(WhatnotChannel::class, 'whatnot_channel_id');
    }

    /** Limit to the admin's currently active channel (App\Support\ChannelContext), if any. */
    /** Payroll uses the UTC start date; the calendar retains the local show date. */
    /** A scheduled date later than a verified end date cannot be the actual show date. */
    public function hasPayrollDateConflict(): bool
    {
        $meta = $this->raw_import_payload ?? [];
        $end = $meta['_whatnot_ended_at'] ?? null;
        if (! $this->show_date || ($meta['_whatnot_api_state'] ?? null) !== 'ended' || ! is_string($end)
            || ! preg_match('/(?:Z|[+-]\d{2}:\d{2})$/i', $end)) return false;
        try {
            return $this->show_date->toDateString() > \Illuminate\Support\Carbon::parse($end)
                ->setTimezone(config('vortex.whatnot.timezone', 'America/Chicago'))->toDateString();
        } catch (\Throwable $e) {
            return true;
        }
    }

    public function payrollDate(): ?string
    {
        return $this->show_date?->toDateString();
    }

    /** Payroll follows the recorded local show date, not the UTC start date. */
    public function scopeInPayrollPeriod(\Illuminate\Database\Eloquent\Builder $query, $start, $end): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereDate('shows.show_date', '>=', \Illuminate\Support\Carbon::parse($start)->toDateString())
            ->whereDate('shows.show_date', '<=', \Illuminate\Support\Carbon::parse($end)->toDateString());
    }

    public function scopeInChannelContext(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Support\ChannelContext::isScoped()
            ? $query->where($query->qualifyColumn('whatnot_channel_id'), \App\Support\ChannelContext::currentId())
            : $query;
    }

    /**
     * Limit to the business payroll is being run for (App\Support\BusinessContext).
     * Applied on payroll pages only; everywhere else shows every business.
     *
     * Both businesses stream on the same channels, so a show belongs to the
     * business of the people on it. A show nobody is assigned to yet stays
     * visible under either: assigning someone is how it finds its business.
     */
    public function scopeInBusinessContext(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        if (! \App\Support\BusinessContext::isScoped()) {
            return $query;
        }

        $businessId = \App\Support\BusinessContext::currentId();

        return $query->where(fn ($q) => $q
            ->whereHas('streamers', fn ($s) => $s->where('streamers.business_id', $businessId))
            ->orWhereDoesntHave('streamers'));
    }

    public function streamers(): BelongsToMany
    {
        return $this->belongsToMany(Streamer::class, 'show_streamer')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    /**
     * Whatnot links are stored whole. The scraper can hand over the page's own
     * relative href ("/dashboard/live/…"), which the show form's URL field — and
     * the browser before it — rejected, so the show could not be saved at all.
     */
    public static function normalizeWhatnotUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        if (str_starts_with($url, '/')) {
            return 'https://www.whatnot.com' . $url;
        }
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) && preg_match('#^(www\.)?whatnot\.com(/|$)#i', $url)) {
            return 'https://' . $url;
        }

        return $url;
    }

    public function setDetailUrlAttribute(?string $value): void
    {
        $this->attributes['detail_url'] = static::normalizeWhatnotUrl($value);
    }

    /**
     * Make sure a show with streamers has one marked primary — the one its report
     * and pay are filed under. Picking streamers on the show form saves them all
     * as non-primary, which left the show looking unowned.
     */
    public function ensurePrimaryStreamer(): void
    {
        $ids = $this->streamers()->orderBy('show_streamer.created_at')->pluck('streamers.id');
        if ($ids->isEmpty() || $this->streamers()->wherePivot('is_primary', true)->exists()) {
            return;
        }
        $this->streamers()->updateExistingPivot($ids->first(), ['is_primary' => true]);
        $this->unsetRelation('streamers');
    }

    public function primaryStreamer(): ?Streamer
    {
        return $this->streamers()->wherePivot('is_primary', true)->first();
    }

    /** Fulfillment-role users assigned to work this show — scopes their Fulfillment Center. */
    /** Fulfillment Center runs: the digital packing record for this show. */
    public function fulfillmentRuns(): HasMany
    {
        return $this->hasMany(FulfillmentRun::class);
    }

    public function fulfillmentUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'show_fulfillment_user')->withTimestamps();
    }

    public function deductionRequests(): HasMany
    {
        return $this->hasMany(DeductionRequest::class);
    }

    public function latestDeductionRequest(): HasOne
    {
        return $this->hasOne(DeductionRequest::class)->latestOfMany();
    }

    public function ingestionLogs(): HasMany
    {
        return $this->hasMany(ShowIngestionLog::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(WhatnotShowOrder::class);
    }

    /**
     * What Whatnot says left the shelf, against what the streamer logged.
     *
     * Two independent records of the same night. Whatnot counts what buyers
     * paid for; the streamer's End of Stream report counts what they physically
     * handed over, including the giveaways and promos Whatnot has no order for.
     * Neither is wrong when they differ — a difference is the thing worth
     * looking at, and until now nowhere in the app put the two side by side.
     *
     * Sold is the row that has to reconcile. Giveaways are compared where
     * Whatnot reports a count, and promo and other exist only in the report,
     * so they are shown as logged rather than as a comparison against nothing.
     *
     * @return array<int, array{key: string, label: string, whatnot: int|null, logged: int, difference: int|null}>
     */
    public function itemReconciliation(): array
    {
        $entry = $this->relationLoaded('streamerLogEntry')
            ? $this->streamerLogEntry
            : $this->streamerLogEntry()->first();

        $logged = $entry
            ? $entry->items()
                ->selectRaw('disposition, SUM(quantity) as total')
                ->groupBy('disposition')
                ->pluck('total', 'disposition')
            : collect();

        // Order rows are the finer-grained truth when they have been imported;
        // units_sold is Whatnot's own figure and all there is before that.
        $orderUnits = (int) $this->orders()->sum('quantity');
        $whatnotSold = $orderUnits > 0 ? $orderUnits : (int) ($this->units_sold ?? 0);

        $rows = [
            [
                'key'     => 'sold',
                'label'   => 'Sold',
                'whatnot' => $whatnotSold,
                'logged'  => (int) ($logged['sold'] ?? 0),
            ],
            [
                'key'     => 'giveaway',
                'label'   => 'Giveaways',
                'whatnot' => $this->giveaways_count === null ? null : (int) $this->giveaways_count,
                'logged'  => (int) ($logged['giveaway'] ?? 0),
            ],
            [
                'key'     => 'promo',
                'label'   => 'Promo / Bonus',
                'whatnot' => null,
                'logged'  => (int) ($logged['promo'] ?? 0),
            ],
            [
                'key'     => 'other',
                'label'   => 'Other',
                'whatnot' => null,
                'logged'  => (int) ($logged['other'] ?? 0),
            ],
        ];

        return array_map(
            fn (array $row) => $row + [
                'difference' => $row['whatnot'] === null ? null : $row['logged'] - $row['whatnot'],
            ],
            $rows,
        );
    }

    /**
     * Everything Whatnot told us about this show.
     *
     * All of this is imported and has been for a long time — twenty-two fields
     * land on every scrape — and the show page displayed seven of them. The
     * rest sat in columns nobody could read without opening the database,
     * which is a strange place for the only record of how many people watched.
     *
     * Grouped the way Whatnot's own analytics page groups them, so a figure
     * can be checked against the source without hunting for it.
     *
     * A null is reported as null rather than as zero. "No rating yet" and "a
     * rating of nothing" are different facts, and only one of them is true.
     *
     * @return array<string, array<int, array{label: string, value: string|null, hint: string|null}>>
     */
    public function whatnotAnalytics(): array
    {
        // The sign goes outside the symbol. number_format on a negative gives
        // "$-25.58", which reads as a currency nobody has. Completed earnings
        // genuinely run negative when refunds outrun settlement, so this is
        // not a hypothetical shape.
        $money = function ($value): ?string {
            if ($value === null) {
                return null;
            }

            $value = (float) $value;

            return ($value < 0 ? '-$' : '$') . number_format(abs($value), 2);
        };

        $count = fn ($value) => $value === null ? null : number_format((int) $value);

        $duration = function ($minutes): ?string {
            if ($minutes === null) {
                return null;
            }

            $minutes = (int) $minutes;

            return $minutes >= 60
                ? intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm'
                : $minutes . 'm';
        };

        return [
            'Sales' => [
                ['label' => 'Estimated sales',        'value' => $money($this->gross_revenue),      'hint' => 'Before Whatnot takes its cut'],
                ['label' => 'Total est. earnings',    'value' => $money($this->whatnot_net),        'hint' => 'What Whatnot expects to pay out'],
                ['label' => 'Completed earnings',     'value' => $money($this->completed_earnings), 'hint' => 'Settled so far'],
                ['label' => 'Orders',                 'value' => $count($this->units_sold),         'hint' => null],
                ['label' => 'Average order value',    'value' => $money($this->avg_order_value),    'hint' => null],
                ['label' => 'Giveaway spend',         'value' => $money($this->giveaway_spend),     'hint' => null],
                ['label' => 'Giveaways',              'value' => $count($this->giveaways_count),    'hint' => null],
                ['label' => 'Tips',                   'value' => $money($this->tips),               'hint' => null],
            ],

            'Audience' => [
                ['label' => 'Buyers',                 'value' => $count($this->buyers_count),           'hint' => null],
                ['label' => 'First-time buyers',      'value' => $count($this->first_time_buyers),      'hint' => 'Bought from this channel for the first time'],
                ['label' => 'Returning buyers',       'value' => $count($this->returning_buyers),       'hint' => null],
                ['label' => 'Shares',                 'value' => $count($this->shares_count),           'hint' => null],
                ['label' => 'Max concurrent viewers', 'value' => $count($this->max_concurrent_viewers), 'hint' => 'Most people watching at once'],
                ['label' => 'Total views',            'value' => $count($this->total_views),            'hint' => null],
                ['label' => 'Show duration',          'value' => $duration($this->show_duration),       'hint' => null],
                [
                    'label' => 'Average order rating',
                    'value' => $this->avg_order_rating === null ? null : number_format((float) $this->avg_order_rating, 2),
                    'hint'  => 'Whatnot reports none until a show has been rated',
                ],
            ],
        ];
    }

    /**
     * Whether the report has been filed at all.
     *
     * Nothing logged and a report never submitted is a different situation
     * from nothing logged after someone sat down and submitted an empty one,
     * and a screen that shows "0 vs 98" for both is telling a story about the
     * second while the truth is usually the first.
     */
    public function itemReportIsFiled(): bool
    {
        $entry = $this->relationLoaded('streamerLogEntry')
            ? $this->streamerLogEntry
            : $this->streamerLogEntry()->first();

        return (bool) $entry?->submitted_at;
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function shippingSurcharges(): HasMany
    {
        return $this->hasMany(ShippingSurcharge::class);
    }

    /**
     * The analytics figures a completed show should carry.
     *
     * Presence of the numbers, not of a timestamp. last_analytics_synced_at is
     * only written by the two commands that drive whatnot-production-sync, while
     * these columns are also filled by the show import — so hundreds of shows
     * had their figures and no stamp, and every count keyed off the stamp
     * reported them as never fetched.
     */
    public const ANALYTICS_COLUMNS = ['gross_revenue', 'completed_earnings', 'buyers_count', 'total_views'];

    /**
     * Shows that still need an analytics fetch attempt.
     *
     * A show carrying NO_ACTIVITY_FLAG is excluded even though nothing here
     * ever confirmed it via analytics — it has already been established, on
     * the ground, that there is nothing to fetch (no orders, no shipments, no
     * units, no revenue, well past its air time). Continuing to retry it
     * indefinitely wastes every future sync on a show that was never going to
     * resolve differently; it belongs in the No-Show Cleanup review queue
     * instead of the retry pool.
     */
    /** Recently ended shows can be checked without waiting until tomorrow. */
    public function scopeReadyForAnalytics(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        // show_date and end_time are the show's local (Central) date and time
        // of day. end_time is a TIME column: comparing it with a full
        // date-time (as this used to) is a text comparison that is always
        // true, so every future show with an end time counted as ended. A
        // show is ready once its date has passed, or today once it ended
        // at its recorded end time or Seller Hub lists it under Past.
        $local = \App\Support\BusinessTime::local();
        $today = $local->toDateString();

        // Today's shows: Whatnot decides. The API sync polls every minute and
        // records each show's state (_whatnot_api_state); "ended" makes a show
        // ready at once, and while Whatnot still calls it scheduled or live it
        // is not ready, however long it overruns. Only a show Whatnot has said
        // nothing about (added by hand, or not synced yet) falls back to the
        // schedule, read the way the Shows overview reads it (scheduleStateAt):
        // end time passed, or start + its length (three hours if unknown).
        // Worked out in PHP: a day holds a handful of shows, and TIME
        // arithmetic differs between MySQL and SQLite.
        $endedToday = static::query()
            ->whereDate('show_date', $today)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->get(['id', 'show_date', 'start_time', 'end_time', 'show_duration', 'status', 'raw_import_payload'])
            ->filter(function (self $show) use ($local) {
                $meta = is_array($show->raw_import_payload) ? $show->raw_import_payload : [];
                $apiState = $meta['_whatnot_api_state'] ?? null;
                if ($apiState === 'ended' || ($meta['_seller_hub_state'] ?? null) === 'past') return true;
                if ($apiState !== null) return false;

                return $show->start_time !== null && $show->scheduleStateAt($local) === 'done';
            })
            ->modelKeys();

        return $query->whereNotIn('status', ['cancelled'])->where(function ($eligible) use ($today, $local, $endedToday) {
            $eligible->whereDate('show_date', '<', $today)
                ->orWhereIn('id', $endedToday ?: [0])
                // No start time and nothing from Whatnot: the end time alone decides.
                ->orWhere(fn ($ended) => $ended->whereDate('show_date', $today)->whereNull('start_time')->whereNotNull('end_time')
                    ->whereNull('raw_import_payload->_whatnot_api_state')
                    ->whereTime('end_time', '<=', $local->format('H:i:s')));
        });
    }

    /** An owner-requested read-only analytics check may probe a stale scheduled show.
     * Never infer completion or change the show status from this permission.
     */
    public function earningsAnalyticsDisplayState(): ?string
    {
        if ($this->status === 'cancelled') return null;
        $meta = is_array($this->raw_import_payload) ? $this->raw_import_payload : [];
        if ($this->analytics_sync_status === 'unavailable') return 'unavailable';
        if ($this->analytics_sync_status === 'failed') return 'failed';
        if ($this->analytics_sync_status === 'complete') return 'received';
        if (($meta['_analytics_api_calculation_status'] ?? null) === 'PENDING') return 'waiting';
        if ($this->canRetryAnalyticsManually()) return 'awaiting';
        return null;
    }

    public function canRetryAnalyticsManually(): bool
    {
        if ($this->status === 'cancelled' || ! $this->show_date) return false;
        $meta = is_array($this->raw_import_payload) ? $this->raw_import_payload : [];
        if (($meta['_whatnot_api_state'] ?? null) === 'live') return false;
        $local = \App\Support\BusinessTime::local();
        if (($meta['_whatnot_api_state'] ?? null) === 'ended' || ($meta['_seller_hub_state'] ?? null) === 'past') return true;

        if ($this->start_time !== null) return $this->scheduleStateAt($local) === 'done';
        if ($this->show_date->toDateString() < $local->toDateString()) return true;
        return $this->show_date->toDateString() === $local->toDateString()
            && $this->end_time !== null && $this->end_time->format('H:i:s') <= $local->format('H:i:s');
    }

    /** Unknown fields in a historical export, preserving confirmed zero/loss figures. */
    public function scopeMissingHistoricalAnalytics(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(fn ($q) => $q->whereNull('gross_revenue')->orWhereNull('completed_earnings')
            ->orWhereNull('buyers_count')->orWhereNull('total_views'));
    }

    public function scopeMissingAnalytics(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query
            ->where(function ($q) {
                $q->whereNull('analytics_sync_status')
                    // Current Seller Hub exposes Completed Earnings as the net
                    // payout metric. Rows scraped before that mapping was fixed
                    // may be marked complete with gross sales but no settlement;
                    // send those through one more analytics refresh.
                    ->orWhere(function ($settlementMissing) {
                        $settlementMissing->where('gross_revenue', '>', 0)
                            ->where(function ($net) {
                                $net->whereNull('completed_earnings')
                                    ->orWhere('completed_earnings', '<=', 0);
                            });
                    })
                    ->orWhere(function ($partial) {
                        $partial->where('analytics_sync_status', 'partial')
                            ->where(function ($stale) {
                                $stale->whereNull('last_analytics_synced_at')
                                    ->orWhere('last_analytics_synced_at', '<=', now()->subDay())
                                    ->orWhere(fn ($recent) => $recent->whereDate('show_date', '>=', today()->subDays(7))->where('last_analytics_synced_at', '<=', now()->subHour()));
                            });
                    })
                    ->orWhere(function ($unavailable) {
                        $unavailable->where('analytics_sync_status', 'unavailable')
                            ->where(function ($retry) {
                                $retry->whereNull('analytics_unavailable_at')
                                    ->orWhere('analytics_unavailable_at', '<=', now()->subDays(7))
                                    ->orWhere(fn ($recent) => $recent->whereDate('show_date', '>=', today()->subDays(7))->where('analytics_unavailable_at', '<=', now()->subHour()));
                            });
                    });
            })
            ->where(function ($notFlagged) {
                $notFlagged->whereNull('notes')
                    ->orWhere('notes', 'not like', '%'.self::NO_ACTIVITY_FLAG.'%')
                    // A premature no-activity flag must never suppress the normal
                    // recent analytics retries. Keep the last seven days eligible
                    // while Seller Hub finishes publishing data.
                    ->orWhereDate('show_date', '>=', today()->subDays(7));
            });
    }

    public function analyticsCoverageStatus(): string
    {
        // A verified CSV/scraper import is stronger evidence than an old
        // "unavailable" classification from a non-exhaustive Past index.
        if ($this->hasVerifiedCoreAnalytics()) {
            return 'complete';
        }

        if ($this->analytics_sync_status === 'unavailable') {
            return 'unavailable';
        }

        if ($this->last_analytics_synced_at !== null) {
            return 'partial';
        }

        return 'unclassified';
    }

    public function hasVerifiedCoreAnalytics(): bool
    {
        $payloadSource = is_array($this->raw_import_payload)
            ? ($this->raw_import_payload['source'] ?? null)
            : null;

        $verifiedSource = $this->last_analytics_synced_at !== null
            || $payloadSource === 'whatnot_analytics_csv'
            || $this->analytics_sync_status === 'complete';

        return $verifiedSource
            && $this->gross_revenue !== null
            && $this->show_duration !== null
            && ($this->whatnot_net !== null || $this->completed_earnings !== null);
    }

    /**
     * Financial columns historically defaulted to zero before Whatnot had
     * supplied them. Non-zero values and completed earnings are explicit;
     * for a zero, require actual field evidence or legacy complete analytics.
     */
    public function observedFinancialAmount(string $field): ?float
    {
        if (! in_array($field, ['gross_revenue', 'whatnot_net', 'completed_earnings'], true)) return null;
        $value = $this->getAttribute($field);
        if ($value === null) return null;
        if ((float) $value !== 0.0 || $field === 'completed_earnings') return (float) $value;

        $rawMeta = array_key_exists('raw_import_payload', $this->getAttributes()) ? $this->raw_import_payload : null;
        $meta = is_array($rawMeta) ? $rawMeta : [];
        $apiFields = $meta['_analytics_api_financial_fields'] ?? null;
        if (is_array($apiFields) && in_array($field, $apiFields, true)) return 0.0;

        // Seller Hub returns normalized top-level keys; recent refresh and
        // CSV retain the original financial column names as well.
        $names = $field === 'gross_revenue' ? ['Estimated Sales', 'Est. Sales'] : ['Total Estimated Earnings', 'Estimated Earnings', 'Est. Earnings'];
        $actual = [$meta[$field] ?? null];
        foreach (['_analytics_metrics', '_analytics_csv'] as $source) {
            if (! is_array($meta[$source] ?? null)) continue;
            foreach ($names as $name) $actual[] = $meta[$source][$name] ?? null;
        }
        foreach ($actual as $raw) {
            if (is_scalar($raw) && preg_match('/^\s*[-+]?\s*\$?\s*\d[\d,]*(?:\.\d+)?\s*$/', (string) $raw)
                && (float) str_replace(['$', ',', ' '], '', (string) $raw) === 0.0) return 0.0;
        }

        // A newer API response with a missing field is not proof of zero.
        if (is_array($apiFields)) return null;
        return ($this->getAttributes()['analytics_sync_status'] ?? null) === 'complete' ? 0.0 : null;
    }

    public function hasVerifiedAnalyticsField(string $field): bool
    {
        if ($this->getAttribute($field) === null) {
            return false;
        }

        if ($field === 'completed_earnings') {
            // Settlement is independent of core Seller Analytics completeness.
            return true;
        }

        $payloadSource = is_array($this->raw_import_payload)
            ? ($this->raw_import_payload['source'] ?? null)
            : null;

        return $this->last_analytics_synced_at !== null
            || $payloadSource === 'whatnot_analytics_csv'
            || $this->analytics_sync_status === 'complete';
    }

    /**
     * Shows whose shipments have never been fetched.
     *
     * A show can legitimately have no shipments at all, so rows alone cannot
     * prove a fetch — but rows are proof that one happened, which is the half
     * the stamp misses on everything imported before it was written.
     */
    public function scopeMissingShipments(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query
            ->whereNull('last_shipments_synced_at')
            ->whereDoesntHave('shipments');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function streamerLogEntry(): HasOne
    {
        return $this->hasOne(StreamerLogEntry::class);
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(ShowChangeLog::class)->latest();
    }

    public function reopeningRequests(): HasMany
    {
        return $this->hasMany(ShowReopeningRequest::class);
    }

    public function pendingReopeningRequest(): HasOne
    {
        return $this->hasOne(ShowReopeningRequest::class)->where('status', 'pending');
    }

    /**
     * Log changes for specific fields before updating the model.
     * Call this before updating the model to track what changed.
     */
    public function trackChanges(array $newValues, string $source = 'manual'): self
    {
        $fieldsToTrack = ['gross_revenue', 'whatnot_net', 'whatnot_fees', 'tips', 'status', 'show_date', 'units_sold'];

        foreach ($newValues as $field => $newValue) {
            if (! in_array($field, $fieldsToTrack)) {
                continue;
            }

            $oldValue = $this->{$field};

            // Skip if value hasn't actually changed
            if ((string) $oldValue === (string) $newValue || (in_array($field, ['gross_revenue', 'whatnot_net', 'whatnot_fees', 'tips', 'units_sold'], true) && is_numeric($oldValue) && is_numeric($newValue) && (float) $oldValue === (float) $newValue)) {
                continue;
            }

            ShowChangeLog::create([
                'show_id' => $this->id,
                'field_name' => $field,
                'old_value' => is_scalar($oldValue) ? (string) $oldValue : json_encode($oldValue),
                'new_value' => is_scalar($newValue) ? (string) $newValue : json_encode($newValue),
                'changed_by' => auth()->user()?->email ?? 'system',
                'source' => $source,
            ]);
        }

        return $this;
    }

    /**
     * Match the show title against active streamer names and auto-attach high-confidence matches.
     * Stores results in ai_streamer_suggestion. Returns the suggestions array.
     */
    public function detectStreamers(): array
    {
        $title = strtolower($this->title ?? '');
        if (empty($title)) {
            return [];
        }

        $suggestions = [];

        // Word-boundary match, not a bare substring check — "Ty" is a plain
        // str_contains() hit inside "Tyler" (its first two letters), which
        // was wrongly attaching both "Ty" and "Tyler" to any show titled
        // with "Tyler" in it. \b requires Ty to stand alone (surrounded by
        // non-word characters or the string edges), so "Tyler" no longer
        // matches "Ty" while "Ty & Luna" or "Ty's show" still do.
        $matchesWholeWord = fn (string $needle, string $haystack): bool =>
            $needle !== '' && preg_match('/\b' . preg_quote($needle, '/') . '\b/u', $haystack) === 1;

        foreach (Streamer::where('status', 'active')->with('aliases:id,streamer_id,alias')->get(['id', 'name']) as $streamer) {
            $lowerName = strtolower($streamer->name);
            $identityNames = collect([$streamer->name])->merge($streamer->aliases->pluck('alias'))->filter()->unique();

            foreach ($identityNames as $identity) {
                $lowerIdentity = strtolower($identity);
                if ($matchesWholeWord($lowerIdentity, $title)) {
                    $suggestions[] = [
                        'streamer_id' => $streamer->id,
                        'streamer_name' => $streamer->name,
                        'confidence' => 'high',
                        'reason' => $identity === $streamer->name ? "Name \"{$streamer->name}\" found in show title" : "Alias \"{$identity}\" matched show title",
                    ];
                    continue 2;
                }
            }

            if ($matchesWholeWord($lowerName, $title)) {
                $suggestions[] = [
                    'streamer_id'   => $streamer->id,
                    'streamer_name' => $streamer->name,
                    'confidence'    => 'high',
                    'reason'        => "Name \"{$streamer->name}\" found in show title",
                ];
                continue;
            }

            // Check each word of the name (4+ chars to skip short words like "The", "a")
            foreach (explode(' ', $lowerName) as $part) {
                if (strlen($part) >= 4 && $matchesWholeWord($part, $title)) {
                    $suggestions[] = [
                        'streamer_id'   => $streamer->id,
                        'streamer_name' => $streamer->name,
                        'confidence'    => 'medium',
                        'reason'        => "Name part \"{$part}\" found in show title",
                    ];
                    break;
                }
            }
        }

        if (! empty($suggestions)) {
            // Quietly, or this never returns.
            //
            // Detection runs from the show observer, and the observer re-runs
            // detection on update. Writing the suggestion with update() fires
            // that observer, which calls back into here, which writes again —
            // and the attach below, the one thing that would have stopped it,
            // is never reached because each nested pass finds no streamers yet.
            //
            // Importing a show whose title matched a streamer therefore hung
            // outright: not slow, never returning, and every scheduled import
            // behind it stuck on a browser lock that was never released. The
            // empty-suggestion path a few lines away in the observer already
            // wrote quietly for the same reason.
            //
            // Nothing is lost by going quiet: this is a derived annotation
            // about the show, not a change to it that anyone needs notifying
            // about.
            $this->updateQuietly(['ai_streamer_suggestion' => $suggestions]);

            // Auto-attach only when the show has no streamers yet
            if ($this->streamers()->count() === 0) {
                $first = true;
                foreach ($suggestions as $s) {
                    if ($s['confidence'] === 'high') {
                        $this->streamers()->attach($s['streamer_id'], ['is_primary' => $first]);
                        $first = false;
                    }
                }
            }
        }

        return $suggestions;
    }

    /**
     * Return the primary streamer's best inventory location for deduction line defaults.
     * Prefers type=streamer_inventory, falls back to any active location owned by that streamer.
     */
    public function defaultInventoryLocation(): ?InventoryLocation
    {
        $streamer = $this->relationLoaded('streamers')
            ? $this->streamers->first()
            : $this->streamers()->first();

        if (! $streamer) {
            return null;
        }

        return InventoryLocation::where('streamer_id', $streamer->id)
            ->where('status', 'active')
            ->orderByRaw("CASE type WHEN 'streamer_inventory' THEN 0 ELSE 1 END")
            ->first();
    }

    /**
     * The full post-show pipeline, from creation through payout — a single
     * source ops can read to see exactly where a show is stuck, instead of
     * cross-referencing the deduction request and streamer log separately.
     * Never touches an unloaded relation directly (lazy loading is disabled
     * outside production), so each step falls back to an explicit query.
     *
     * @return array<int,array{key:string,label:string,status:string,note:?string}>
     */
    public function pipelineSteps(): array
    {
        $dr = $this->relationLoaded('latestDeductionRequest')
            ? $this->getRelation('latestDeductionRequest')
            : $this->latestDeductionRequest()->first();

        $log = $this->relationLoaded('streamerLogEntry')
            ? $this->getRelation('streamerLogEntry')
            : $this->streamerLogEntry()->first();

        $hasPayouts = $this->relationLoaded('payouts')
            ? $this->payouts->isNotEmpty()
            : $this->payouts()->exists();

        $mappingDone    = in_array($this->status, ['pending_approval', 'reconciled', 'closed']);
        $mappingCurrent = in_array($this->status, ['pending_review', 'mapping']);

        $approvalDone    = in_array($this->status, ['reconciled', 'closed']);
        $approvalCurrent = $this->status === 'pending_approval';

        $streamerDone    = $log && in_array($log->status, ['streamer_reviewed', 'admin_approved']);
        $streamerCurrent = $log && $log->status === 'pending';

        $logApprovedDone    = $log && $log->status === 'admin_approved';
        $logApprovedCurrent = $log && $log->status === 'streamer_reviewed';

        // Fulfillment review is an extra step that only applies to pwe_labels-payout
        // streamers, sitting after the regular admin log approval.
        $primaryStreamer      = $this->relationLoaded('streamers') ? $this->streamers->first() : $this->primaryStreamer();
        $needsFulfillmentStep = $primaryStreamer?->payout_type === 'pwe_labels';
        $fulfillmentDone      = $log && $log->fulfillment_reviewed_at !== null;
        $fulfillmentCurrent   = $log && $log->status === 'admin_approved' && ! $fulfillmentDone;

        $lineCount = fn () => $dr ? $dr->lines()->count() : null;

        $steps = [
            [
                'key'    => 'created',
                'label'  => 'Show Created',
                'status' => 'done',
                'note'   => $this->created_at?->format('M j, Y'),
            ],
            [
                'key'    => 'mapped',
                'label'  => 'Items Mapped',
                'status' => $mappingDone ? 'done' : ($mappingCurrent ? 'current' : 'pending'),
                'note'   => $lineCount() !== null ? "{$lineCount()} line" . ($lineCount() === 1 ? '' : 's') : null,
            ],
            [
                'key'    => 'deduction_approved',
                'label'  => 'Deduction Approved',
                'status' => $approvalDone ? 'done' : ($approvalCurrent ? 'current' : 'pending'),
                'note'   => $dr ? (DeductionRequest::statusLabels()[$dr->status] ?? null) : null,
            ],
            [
                'key'    => 'streamer_reviewed',
                'label'  => 'Streamer Reviewed',
                'status' => $streamerDone ? 'done' : ($streamerCurrent ? 'current' : 'pending'),
                'note'   => $log?->streamer_reviewed_at?->format('M j, Y'),
            ],
            [
                'key'    => 'log_approved',
                'label'  => 'Log Approved',
                'status' => $logApprovedDone ? 'done' : ($logApprovedCurrent ? 'current' : 'pending'),
                'note'   => $log?->reviewed_at?->format('M j, Y'),
            ],
        ];

        if ($needsFulfillmentStep) {
            $steps[] = [
                'key'    => 'fulfillment_reviewed',
                'label'  => 'Fulfillment Reviewed',
                'status' => $fulfillmentDone ? 'done' : ($fulfillmentCurrent ? 'current' : 'pending'),
                'note'   => $log?->fulfillment_reviewed_at?->format('M j, Y'),
            ];
        }

        $steps[] = [
            'key'    => 'payout',
            'label'  => 'Payout Calculated',
            'status' => $hasPayouts ? 'done' : 'pending',
            'note'   => null,
        ];

        // Cancelled shows never proceed further — mark whatever's left as skipped
        // rather than a misleading "pending".
        if ($this->status === 'cancelled') {
            foreach ($steps as &$step) {
                if ($step['status'] === 'pending') {
                    $step['status'] = 'skipped';
                }
            }
        }

        return $steps;
    }

    /**
     * True when this show's gross revenue is a statistical outlier compared
     * to the primary streamer's trailing shows — a quick "does this number
     * look right?" signal ops can check before approving payouts off it.
     * Computed live (not stored) so it always reflects current history.
     * Requires at least 5 prior shows for the same streamer, to avoid false
     * positives on thin history.
     */
    /**
     * Request-scoped cache of each streamer's recent-revenue pool, keyed by
     * streamer id. The Shows table renders many rows for the same streamer per
     * page and previously re-ran this query once per row (twice, since both
     * the column's ->color() and ->description() called this) — this shares
     * one query per streamer per request instead.
     *
     * @var array<int,\Illuminate\Support\Collection<int,float>>
     */
    protected static array $priorRevenuesCache = [];

    public function isRevenueOutlier(): bool
    {
        if ($this->gross_revenue === null) {
            return false;
        }

        $streamer = $this->relationLoaded('streamers') ? $this->streamers->first() : $this->primaryStreamer();
        if (! $streamer) {
            return false;
        }

        $pool = static::$priorRevenuesCache[$streamer->id] ??= static::whereHas('streamers', fn ($q) => $q->where('streamers.id', $streamer->id))
            ->whereNotIn('status', ['cancelled', 'draft'])
            ->whereNotNull('gross_revenue')
            ->orderByDesc('show_date')
            ->limit(20)
            ->pluck('gross_revenue', 'id')
            ->map(fn ($v) => (float) $v);

        $priorRevenues = $pool->except([$this->id])->take(10);

        if ($priorRevenues->count() < 5) {
            return false;
        }

        $mean = $priorRevenues->avg();
        if ($mean <= 0) {
            return false;
        }

        $ratio = (float) $this->gross_revenue / $mean;

        return $ratio > 2.5 || $ratio < 0.35;
    }

    /**
     * How this week's revenue-so-far compares to the same point in the last 4
     * weeks — "are we pacing ahead or behind" rather than a raw dollar figure.
     * Each trailing week is measured through the same relative day (e.g. if
     * today is Wednesday, each prior week is summed Mon–Wed too), so a
     * mid-week comparison is never unfairly stacked against a full week.
     * Channel-aware like the rest of the reporting surface.
     *
     * @return array{this_week_revenue:float, baseline_avg:float, pacing_pct:?float, days_into_week:int}
     */
    public static function weekPacing(): array
    {
        $today        = now();
        $daysIntoWeek = $today->dayOfWeekIso; // 1 (Mon) .. 7 (Sun)
        $weekStart    = $today->copy()->startOfWeek();

        // Upper bound includes a time component: a show_date row dated "today"
        // is stored with a midnight timestamp, which a bare date-string upper
        // bound would exclude via lexical comparison on SQLite.
        $revenueThrough = fn (\Illuminate\Support\Carbon $start, \Illuminate\Support\Carbon $end): float =>
            (float) static::whereBetween('show_date', [$start->toDateString(), $end->copy()->endOfDay()->toDateTimeString()])
                ->whereNotIn('status', ['cancelled'])
                ->inChannelContext()
                ->sum('gross_revenue');

        $thisWeekRevenue = $revenueThrough($weekStart, $today);

        $baselineRevenues = [];
        for ($i = 1; $i <= 4; $i++) {
            $priorStart = $weekStart->copy()->subWeeks($i);
            $priorEnd   = $priorStart->copy()->addDays($daysIntoWeek - 1);
            $baselineRevenues[] = $revenueThrough($priorStart, $priorEnd);
        }

        $baselineAvg = array_sum($baselineRevenues) / count($baselineRevenues);
        $pacingPct   = $baselineAvg > 0 ? round((($thisWeekRevenue - $baselineAvg) / $baselineAvg) * 100, 1) : null;

        return [
            'this_week_revenue' => round($thisWeekRevenue, 2),
            'baseline_avg'      => round($baselineAvg, 2),
            'pacing_pct'        => $pacingPct,
            'days_into_week'    => $daysIntoWeek,
        ];
    }

    /**
     * Same idea as weekPacing() but for the month, plus an actual projection:
     * extrapolating this month's current daily run rate across the rest of the
     * month. Baseline is the trailing 3 months, each measured through the same
     * relative day (capped to that month's own length, so pacing on day 31
     * doesn't break in a 30-day baseline month).
     *
     * @return array{this_month_revenue:float, baseline_avg:float, pacing_pct:?float, days_into_month:int, projected_month_total:?float}
     */
    public static function monthPacing(): array
    {
        $today         = now();
        $daysIntoMonth = $today->day;
        $monthStart    = $today->copy()->startOfMonth();

        // Upper bound includes a time component: a show_date row dated "today"
        // is stored with a midnight timestamp, which a bare date-string upper
        // bound would exclude via lexical comparison on SQLite.
        $revenueThrough = fn (\Illuminate\Support\Carbon $start, \Illuminate\Support\Carbon $end): float =>
            (float) static::whereBetween('show_date', [$start->toDateString(), $end->copy()->endOfDay()->toDateTimeString()])
                ->whereNotIn('status', ['cancelled'])
                ->inChannelContext()
                ->sum('gross_revenue');

        $thisMonthRevenue = $revenueThrough($monthStart, $today);

        $baselineRevenues = [];
        for ($i = 1; $i <= 3; $i++) {
            $priorStart = $monthStart->copy()->subMonths($i);
            $priorEnd   = $priorStart->copy()->addDays(min($daysIntoMonth, $priorStart->daysInMonth) - 1);
            $baselineRevenues[] = $revenueThrough($priorStart, $priorEnd);
        }

        $baselineAvg = array_sum($baselineRevenues) / count($baselineRevenues);
        $pacingPct   = $baselineAvg > 0 ? round((($thisMonthRevenue - $baselineAvg) / $baselineAvg) * 100, 1) : null;

        $projectedMonthTotal = $daysIntoMonth > 0
            ? round(($thisMonthRevenue / $daysIntoMonth) * $today->daysInMonth, 2)
            : null;

        return [
            'this_month_revenue'    => round($thisMonthRevenue, 2),
            'baseline_avg'          => round($baselineAvg, 2),
            'pacing_pct'            => $pacingPct,
            'days_into_month'       => $daysIntoMonth,
            'projected_month_total' => $projectedMonthTotal,
        ];
    }

    /**
     * The kinds of break this business runs.
     *
     * Set after the show, not before: nobody knows how a night went while
     * they are running it. Null means nobody has said yet, which the
     * comparison reports as its own group rather than folding into a default
     * — an unclassified show is not a standard one.
     */
    public static function formatLabels(): array
    {
        return [
            'standard'     => 'Standard break',
            'sudden_death' => 'Sudden death',
            'big_giveaway' => 'Big giveaway',
            'low_giveaway' => 'Low giveaway',
            'themed'       => 'Themed / special',
            'personal'     => 'Personal break',
        ];
    }

    public function formatLabel(): string
    {
        return static::formatLabels()[$this->show_format] ?? 'Unclassified';
    }

    public static function statusLabels(): array
    {
        return [
            'draft'            => 'Draft',
            'pending_review'   => 'Pending Review',
            'mapping'          => 'Mapping',
            'pending_approval' => 'Pending Approval',
            'reconciled'       => 'Reconciled',
            'closed'           => 'Closed',
            'cancelled'        => 'Cancelled',
        ];
    }

    public static function importSourceLabels(): array
    {
        return [
            'manual'       => 'Manual',
            'auto_whatnot' => 'Auto (Whatnot)',
        ];
    }

    /**
     * Start and end as minutes from midnight of show_date. show_date is the
     * calendar day the show starts, as Whatnot dates it: a 4:07 AM start on
     * Oct 20 is 4:07 AM on Oct 20, not the late end of Oct 19 (reading it that
     * way showed finished early-morning shows as a day away). A show running
     * past midnight ends past 1440. End is null when unknown.
     *
     * @return array{0: ?int, 1: ?int}
     */
    public function scheduleMinutes(): array
    {
        if (! $this->start_time) return [null, null];
        $start = $this->start_time->hour * 60 + $this->start_time->minute;
        if ($this->end_time) {
            $end = $this->end_time->hour * 60 + $this->end_time->minute;
            while ($end <= $start) $end += 1440;
        } elseif ($this->show_duration > 0) {
            // show_duration is stored in minutes by the importer and the form.
            $end = $start + (int) $this->show_duration;
        } else {
            $end = null;
        }
        return [$start, $end];
    }

    /** upcoming, live, done or cancelled, as of $now (whose timezone the times are read in). */
    public function scheduleStateAt(\Carbon\CarbonInterface $now): string
    {
        if ($this->status === 'cancelled') return 'cancelled';
        // What Whatnot last said beats the schedule (recorded by the API sync).
        $apiState = array_key_exists('raw_import_payload', $this->attributes) && is_array($this->raw_import_payload)
            ? ($this->raw_import_payload['_whatnot_api_state'] ?? null) : null;
        if ($apiState === 'ended') return 'done';
        if ($apiState === 'live') return 'live';
        if (! $this->show_date) return 'upcoming';
        [$startMin, $endMin] = $this->scheduleMinutes();
        $day = \Illuminate\Support\Carbon::parse($this->show_date->toDateString(), $now->getTimezone());
        if ($startMin === null) return $day->isAfter($now->copy()->startOfDay()) || $day->isSameDay($now) ? 'upcoming' : 'done';
        $start = $day->copy()->addMinutes($startMin);
        $end = $day->copy()->addMinutes($endMin ?? $startMin + 180);
        if ($now->lt($start)) return 'upcoming';
        return $now->lte($end) ? 'live' : 'done';
    }

    /** When the show starts, read in $tz (late-night starts land on the next calendar day). */
    public function startsAt(string $tz): ?\Illuminate\Support\Carbon
    {
        [$startMin] = $this->scheduleMinutes();
        if ($startMin === null || ! $this->show_date) return null;

        return \Illuminate\Support\Carbon::parse($this->show_date->toDateString(), $tz)->addMinutes($startMin);
    }

    /** Streaming right now, in the signed-in person's timezone (as the Shows calendar reads it). */
    public function isLive(?\Carbon\CarbonInterface $now = null): bool
    {
        return $this->scheduleStateAt($now ?? now(auth()->user()?->timezone ?: config('app.timezone'))) === 'live';
    }
}
