<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StreamerLogEntry extends Model
{
    protected $fillable = [
        'show_id', 'streamer_id', 'status', 'hard_copy', 'hours_streamed',
        'number_of_shipments', 'pwe_count', 'label_count', 'number_of_packages_over_500',
        'pwe_pay', 'hourly_pay', 'profit_share_amount', 'profit_share_paid', 'tips_paid',
        'total_due', 'total_paid', 'business_net_rev', 'gross_revenue', 'product_cost',
        'reviewed_by', 'reviewed_at', 'streamer_reviewed_at', 'fulfillment_reviewed_by',
        'fulfillment_reviewed_at', 'notes', 'draft_step', 'draft_saved_at', 'submitted_at', 'locked_at', 'edit_window_minutes',
        'revision_requested_at', 'revision_reason',
        'approval_requested_at', 'approval_status', 'approval_notes',
        'hours_review', 'hours_reviewed_by', 'hours_reviewed_at', 'hours_review_note',
    ];

    protected $casts = [
        'hard_copy' => 'boolean',
        'profit_share_paid' => 'boolean',
        'hours_streamed' => 'decimal:2',
        'pwe_pay' => 'decimal:2',
        'hourly_pay' => 'decimal:2',
        'profit_share_amount' => 'decimal:2',
        'tips_paid' => 'decimal:2',
        'total_due' => 'decimal:2',
        'total_paid' => 'decimal:2',
        'business_net_rev' => 'decimal:2',
        'gross_revenue' => 'decimal:2',
        'product_cost' => 'decimal:2',
        'number_of_shipments' => 'integer',
        'pwe_count' => 'integer',
        'label_count' => 'integer',
        'number_of_packages_over_500' => 'integer',
        'edit_window_minutes' => 'integer',
        'draft_step' => 'integer',
        'draft_saved_at' => 'datetime',
        'hours_reviewed_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'streamer_reviewed_at' => 'datetime',
        'submitted_at' => 'datetime',
        'locked_at' => 'datetime',
        'revision_requested_at' => 'datetime',
        'approval_requested_at' => 'datetime',
        'fulfillment_reviewed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // A settled Hours Worked figure is settled for the hours it settled.
        // Change the hours afterwards and an admin looks again.
        static::saving(function (self $entry) {
            if ($entry->exists && $entry->isDirty('hours_streamed') && ! $entry->isDirty('hours_review')) {
                $entry->hours_review = null;
            }
        });

        static::saved(function (self $entry) {
            if ($entry->wasChanged(['status', 'gross_revenue', 'product_cost', 'hours_streamed', 'number_of_shipments', 'pwe_count', 'label_count'])) {
                // Refresh after the source transaction commits; never take a
                // pay-run lock while an inventory/report write holds locks.
                $showId = (int) $entry->show_id;
                \Illuminate\Support\Facades\DB::afterCommit(fn () => app(\App\Services\WhatnotDraftPayrollRefresh::class)->onInputsChanged($showId));
            }
        });

        // Approved (automatically or by an admin): the streamer catches a Pokémon.
        static::saved(function (self $entry) {
            if ($entry->wasChanged('status') && $entry->status === 'admin_approved') {
                try {
                    \App\Support\Pokedex::catchFor($entry);
                } catch (\Throwable $e) {
                    report($e); // a Pokémon must never stop a report being approved
                }
            }
        });
    }

    public static function statusLabels(): array
    {
        return [
            'pending' => 'Pending',
            'changes_requested' => 'Changes Requested',
            'streamer_reviewed' => 'Streamer Reviewed',
            'admin_approved' => 'Admin Approved',
        ];
    }

    public function profitShareAmount(): ?float
    {
        $show = $this->show;
        $earnings = $show ? \App\Support\ProfitShareFormula::earningsForShow($show) : null;
        if ($earnings === null || ! $this->streamer) return null;
        return \App\Support\ProfitShareFormula::forShow(
            $earnings,
            (float) ($this->product_cost ?? 0),
            (float) ($this->hours_streamed ?? 0),
            (float) ($this->number_of_shipments ?? $show->shipments()->count()),
            (float) $this->streamer->compensationValue('payout_percentage', 0),
        )['earnings'];
    }

    public function show(): BelongsTo { return $this->belongsTo(Show::class); }

    public function scopeInChannelContext(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        if (! \App\Support\ChannelContext::isScoped()) return $query;
        return $query->whereHas('show', fn (\Illuminate\Database\Eloquent\Builder $q) =>
            $q->where('whatnot_channel_id', \App\Support\ChannelContext::currentId())
        );
    }

    public function items(): HasMany { return $this->hasMany(StreamerLogItem::class, 'streamer_log_entry_id'); }
    public function showOrders(): HasMany { return $this->hasMany(WhatnotShowOrder::class, 'show_id', 'show_id'); }
    public function streamer(): BelongsTo { return $this->belongsTo(Streamer::class); }
    public function reviewedBy(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function fulfillmentReviewedBy(): BelongsTo { return $this->belongsTo(User::class, 'fulfillment_reviewed_by'); }

    /**
     * Current Whatnot sales for the report inbox, without editing its filed
     * revenue/cost snapshot. Manual shows retain their entered report sales.
     */
    public function currentReportSales(): ?float
    {
        $show = $this->show;
        if ($show && ($show->import_source === 'auto_whatnot' || filled($show->whatnot_show_id))) {
            $imported = $show->observedFinancialAmount('gross_revenue');
            if ($imported !== null) return $imported;
            // A non-zero amount entered by the streamer is still useful
            // before Whatnot publishes sales; a default zero is not evidence.
            return $this->gross_revenue !== null && (float) $this->gross_revenue !== 0.0
                ? (float) $this->gross_revenue : null;
        }
        $sales = $this->gross_revenue ?? $show?->gross_revenue;
        return $sales === null ? null : (float) $sales;
    }

    public function needsFulfillmentReview(): bool
    {
        return $this->status === 'admin_approved'
            && $this->fulfillment_reviewed_at === null
            && ($this->streamer?->payout_type === 'pwe_labels');
    }

    public function isSubmitted(): bool { return $this->submitted_at !== null; }

    /**
     * The streamer asking for a filed report to be reopened.
     *
     * Not a status change: the report is still submitted and still counts.
     * This is a flag on top of it saying somebody wants it back, which an
     * admin answers with the Request Changes action they already have.
     */
    public function requestRevision(?string $reason = null): void
    {
        $this->update([
            'revision_requested_at' => now(),
            'revision_reason'       => filled($reason) ? trim($reason) : null,
        ]);
    }

    public function hasPendingRevisionRequest(): bool
    {
        return $this->revision_requested_at !== null;
    }

    /** Cleared when the entry is reopened or approved — the question is answered either way. */
    public function clearRevisionRequest(): void
    {
        if ($this->revision_requested_at === null) {
            return;
        }

        $this->update(['revision_requested_at' => null, 'revision_reason' => null]);
    }

    /**
     * Say no to a reopen request.
     *
     * The report is untouched — this only clears the question and tells the
     * person who asked. Without it the only way to answer a request was to
     * grant it, so a declined one stayed in the queue for good.
     */
    public function declineRevisionRequest(string $reason): void
    {
        $this->clearRevisionRequest();

        $this->notifyStreamer(
            'Your edit request was declined',
            "{$this->show?->title} stays as filed.\n\nReason: {$reason}",
            'warning',
        );
    }

    /**
     * Can this person ask for it back?
     *
     * Only once it is filed and past the point where they could simply edit
     * it — while the edit window is open the answer is "just change it".
     */
    public function canRequestRevision(): bool
    {
        return $this->isSubmitted()
            && ! $this->canStreamerEdit()
            && ! $this->hasPendingRevisionRequest();
    }
    public function isLocked(): bool { return $this->locked_at !== null; }

    public function canStreamerEdit(): bool
    {
        if ($this->status === 'admin_approved' || $this->approval_status === 'approved') return false;
        if ($this->isLocked()) return false;
        if (! $this->isSubmitted()) return true;
        if (! $this->submitted_at) return true;
        return ! $this->submitted_at->copy()->addMinutes($this->edit_window_minutes)->isPast();
    }

    public function getEditWindowExpiresAt(): ?\Illuminate\Support\Carbon
    {
        return $this->submitted_at ? $this->submitted_at->copy()->addMinutes($this->edit_window_minutes) : null;
    }

    public function getMinutesUntilEditWindowCloses(): ?int
    {
        if (! $this->submitted_at) return null;
        return max(0, now()->diffInMinutes($this->getEditWindowExpiresAt(), false));
    }

    public function submitReport(): array
    {
        $this->update([
            'submitted_at' => now(),
            'streamer_reviewed_at' => now(),
            'status' => 'streamer_reviewed',
            'approval_status' => 'pending_approval',
            'approval_requested_at' => now(),
            'locked_at' => null,
            'edit_window_minutes' => $this->edit_window_minutes ?? 120,
        ]);

        $postingPolicy = (string) Setting::get('show_inventory_posting_policy', 'on_submit');
        $problems = $this->inventoryPostingProblems();

        if ($postingPolicy === 'on_submit') {
            $problems = $this->postInventoryMovements();
        } elseif ($postingPolicy === 'clean_only' && $problems === []) {
            $problems = $this->postInventoryMovements();
        }

        $this->applyReviewPolicy($problems);
        // A filed report confirms the show ended, independently of financial approval.
        // Draft saves, background imports and historic reports must not release packing work.
        if ($actor = auth()->user()) {
            app(\App\Services\ShowFulfillmentCompletion::class)->complete((int)$this->show_id,$actor,true);
        }
        return $problems;
    }

    private function applyReviewPolicy(array $problems): void
    {
        $reviewPolicy = (string) Setting::get('show_report_review_policy', 'required');
        if ($reviewPolicy === 'required') return;
        if ($reviewPolicy === 'exceptions_only' && $problems !== []) return;
        $this->approveAutomatically($reviewPolicy === 'auto' ? 'Auto-approved by workflow policy.' : 'Auto-approved: no inventory exceptions.');
    }

    public function approveAutomatically(?string $note = null): array
    {
        $postingProblems = [];
        if ((string) Setting::get('show_inventory_posting_policy', 'on_submit') === 'on_approval') {
            $postingProblems = $this->postInventoryMovements();
        }

        $combinedNote = trim(implode("\n", array_filter([
            $this->approval_notes,
            $note,
            $postingProblems ? 'Inventory exceptions: ' . implode(' | ', $postingProblems) : null,
        ])));

        $this->update([
            'status' => 'admin_approved',
            'approval_status' => 'approved',
            'reviewed_by' => null,
            'reviewed_at' => now(),
            'locked_at' => now(),
            'approval_notes' => $combinedNote ?: null,
            'revision_requested_at' => null,
            'revision_reason' => null,
        ]);

        return $postingProblems;
    }

    public function reconcileWorkflowAfterFix(): array
    {
        $problems = $this->inventoryPostingProblems();
        $postingPolicy = (string) Setting::get('show_inventory_posting_policy', 'on_submit');

        if ($postingPolicy === 'clean_only' && $problems === []) {
            $problems = $this->postInventoryMovements();
        }

        if ($this->status !== 'admin_approved') {
            $this->applyReviewPolicy($problems);
        }

        return $problems;
    }

    public function lockReport(): void { $this->update(['locked_at' => now()]); }
    public function unlockReport(): void { $this->update(['locked_at' => null]); }

    public function requestAdminApproval(string $notes = ''): void
    {
        $this->update([
            'approval_requested_at' => now(),
            'approval_status' => 'pending_approval',
            'approval_notes' => $notes,
        ]);
    }

    public function approveByAdmin(): array
    {
        $postingProblems = [];
        if ((string) Setting::get('show_inventory_posting_policy', 'on_submit') === 'on_approval') {
            $postingProblems = $this->postInventoryMovements();
        }

        $this->update([
            'status' => 'admin_approved',
            'approval_status' => 'approved',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'locked_at' => now(),
            'approval_notes' => $postingProblems === []
                ? $this->approval_notes
                : trim(($this->approval_notes ? $this->approval_notes . "\n" : '') . 'Inventory exceptions: ' . implode(' | ', $postingProblems)),
            'revision_requested_at' => null,
            'revision_reason' => null,
        ]);

        $caught = \App\Models\PokemonCatch::where('streamer_log_entry_id', $this->id)->first();
        $this->notifyStreamer('✓ Show Report Approved', "Your show report for {$this->show?->title} has been approved."
            . ($caught ? ' You caught ' . ($caught->shiny ? 'a shiny ' : 'a ') . \App\Support\Pokedex::name($caught->species) . '!' : ''), 'success');
        return $postingProblems;
    }

    public function sendBackToStreamer(string $notes = ''): void
    {
        $this->rejectByAdmin($notes);

        $this->update([
            'status'                  => 'changes_requested',
            'streamer_reviewed_at'    => null,
            'reviewed_by'             => null,
            'reviewed_at'             => null,
            'fulfillment_reviewed_by' => null,
            'fulfillment_reviewed_at' => null,
            'submitted_at'            => null,
            'locked_at'               => null,
            'revision_requested_at'   => null,
            'revision_reason'         => null,
        ]);
    }

    public function reopenForEditing(?string $note = null): void
    {
        // The report editor treats filed reports as view-only unless they are
        // awaiting revisions. Preserve posted stock while actually reopening it.
        $this->update([
            'status'                => 'changes_requested',
            'approval_status'       => 'pending_approval',
            'submitted_at'          => now(),
            'locked_at'             => null,
            'revision_requested_at' => null,
            'revision_reason'       => null,
            'approval_notes'        => filled($note)
                ? trim(($this->approval_notes ? $this->approval_notes . "\n" : '') . $note)
                : $this->approval_notes,
        ]);

        $this->notifyStreamer(
            'Your show report is open again',
            "You can edit {$this->show?->title} for the next " . ($this->edit_window_minutes ?? 120) . ' minutes.',
            'success',
        );
    }

    public function rejectByAdmin(string $notes = ''): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($notes) {
        $this->restoreInventoryOnRejection();
        $this->update([
            'status' => 'streamer_reviewed',
            'approval_status' => 'rejected',
            'approval_notes' => $notes,
            'locked_at' => null,
        ]);

        });
        $this->notifyStreamer('Changes Requested on Your Show Report', "Your show report for {$this->show?->title} needs revision.\n\nReason: {$notes}", 'warning');
    }

    private function notifyStreamer(string $title, string $body, string $tone): void
    {
        $user = $this->streamer?->user;
        if (! $user) return;

        \App\Services\Notifier::send('report_reviewed', new \App\Notifications\VortexAlert(
            event: 'report_reviewed',
            title: $title,
            body: $body,
            tone: $tone === 'success' ? 'success' : 'warning',
            links: ['Open report' => \App\Support\NotificationLinks::forShow((int) $this->show_id, $user)],
        ), [$user]);
    }

    /**
     * Locations a streamer may use while filing a show report.
     *
     * Streamer-owned inventory remains first priority, but Main Storage and the
     * configured receiving location are shared show inventory as well. Keeping
     * this in the model makes validation, posting and reversals match the picker.
     */
    private function inventoryPostingLocations()
    {
        $allowed = \App\Support\InventoryVisibility::reportLocationIdsForStreamer($this->streamer_id);
        return InventoryLocation::where('status', 'active')->whereIn('id', $allowed)
            ->orderByRaw('CASE WHEN streamer_id = ? THEN 0 ELSE 1 END', [$this->streamer_id])->orderBy('id')->get();
    }

    public function inventoryPostingProblems(): array
    {
        if (! $this->show) return ['No show attached to this report.'];
        if (! $this->streamer) return ['No streamer attached to this report.'];

        $problems = [];
        $locations = $this->inventoryPostingLocations();
        $locationIds = $locations->pluck('id');

        foreach ($this->items()->with('inventoryItem')->get() as $line) {
            if (! $line->inventoryItem) {
                $problems[] = "\"{$line->item_name}\" is not linked to an inventory product.";
                continue;
            }

            $quantity = max(0, (int) $line->quantity - max(0, (int) $line->deducted_quantity));
            if ($quantity === 0) continue;

            $onHand = InventoryStock::where('inventory_item_id', $line->inventory_item_id)
                ->whereIn('inventory_location_id', $locationIds)
                ->sum('quantity');

            if ((float) $onHand < $quantity) {
                $problems[] = "\"{$line->item_name}\" needs {$quantity} more but only " . (float) $onHand . ' is in streamer / Main Warehouse inventory.';
            }
        }

        return $problems;
    }

    public function postInventoryMovements(): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () {
            // Serialize retries before reading deducted quantities. Stock and the
            // posting marker must commit together, including on approval/retry.
            static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            // Where stock may come from is the report's rule
            // (inventoryPostingLocations), not what the approving person's own
            // inventory view shows; an admin with this shelf hidden, or a
            // role-less approver, otherwise read 0 on hand and posting failed.
            return \App\Support\InventoryVisibility::withoutLocationRestrictions(
                fn () => $this->postInventoryMovementsWithinTransaction()
            );
        }, 3);
    }

    private function postInventoryMovementsWithinTransaction(): array
    {
        $problems = [];
        $costChanged = false;
        if (! $this->show) return ['No show attached to this report.'];
        if (! $this->streamer) return ['No streamer attached to this report.'];

        $inventoryService = app(\App\Services\InventoryService::class);
        $locations = $this->inventoryPostingLocations();

        foreach ($this->items()->with('inventoryItem')->get() as $line) {
            $alreadyPosted = max(0, (int) $line->deducted_quantity);
            $requested = max(0, (int) $line->quantity);
            $quantity = max(0, $requested - $alreadyPosted);
            if ($quantity === 0) continue;

            if (! $line->inventoryItem) {
                $problems[] = "\"{$line->item_name}\" is not linked to an inventory product, so no stock was posted.";
                continue;
            }

            $item = $line->inventoryItem;
            $candidates = $line->inventory_location_id
                ? $locations->where('id', $line->inventory_location_id)
                : $locations;

            $posted = false;
            foreach ($candidates as $location) {
                $stock = InventoryStock::where('inventory_item_id', $item->id)
                    ->where('inventory_location_id', $location->id)
                    ->lockForUpdate()
                    ->first();

                if (! $stock || (float) $stock->quantity < $quantity) continue;

                $movementType = match ($line->disposition ?? 'sold') {
                    'giveaway' => 'giveaway',
                    'promo' => 'promo',
                    'other' => 'show_other',
                    default => 'show_sale',
                };

                // Freeze the current on-hand average before removing stock.
                $averageBefore = $item->fresh()->costBasis();
                $movement = $inventoryService->adjustStock(
                    $item,
                    $location,
                    (float) $stock->quantity - $quantity,
                    $line->dispositionLabel() . " - show: {$this->show->title}",
                    $movementType,
                    'show',
                    $this->show->id,
                );

                $updates = ['inventory_location_id' => $location->id, 'deducted_quantity' => $alreadyPosted + $quantity];
                // Freeze at the pre-deduction on-hand average, or the lot cost the
                // deduction took. Stock without lot coverage still has a saved
                // average: freezing only when lots covered it left such reports
                // following the live cost, so a later receipt restated a paid show.
                $portionCost = $averageBefore ?? ($movement->reference_unit_cost !== null ? (float) $movement->reference_unit_cost : null);
                if ($line->unit_cost === null && $portionCost !== null && ($alreadyPosted === 0 || $line->fifo_cost_total !== null)) {
                    // The legacy column name is retained for compatibility with filed reports.
                    $allocatedCost = $quantity * $portionCost;
                    $updates['fifo_cost_total'] = round((float) ($line->fifo_cost_total ?? 0) + $allocatedCost, 2);
                    $costChanged = true;
                }
                $line->update($updates);
                $posted = true;
                break;
            }

            if (! $posted) {
                $onHand = InventoryStock::where('inventory_item_id', $item->id)
                    ->whereIn('inventory_location_id', $locations->pluck('id'))
                    ->sum('quantity');
                $problems[] = "\"{$item->name}\" needed {$quantity} but only " . (float) $onHand . ' was available in streamer / Main Warehouse inventory.';
            }
        }

        // Payroll and profitability read the report's persisted product_cost.
        if ($costChanged) {
            $this->update(['product_cost' => round((float) $this->items()->with('inventoryItem')->get()->sum(fn ($line) => $line->total_cost), 2)]);
        }
        return $problems;
    }

    public function deductInventoryOnSubmission(): array
    {
        return $this->postInventoryMovements();
    }

    /** Whether show compensation can no longer be changed as draft pay. */
    public function lockedShowPayouts(): HasMany
    {
        return $this->hasMany(Payout::class, 'show_id', 'show_id')
            ->where(fn ($q) => $q->where('status', '!=', 'draft')
                ->orWhereHas('batch', fn ($b) => $b->where('status', '!=', 'draft')));
    }

    public function hasLockedShowPay(): bool
    {
        return $this->lockedShowPayouts()->exists();
    }

    /**
     * Throw the report away so the show reads as never started — for reports
     * opened by mistake or while testing.
     *
     * Stock the report took is put back first (and nothing is deleted if any
     * of it cannot be); pay worked out from it is removed while it is still a
     * draft, and the reset is refused once that pay is on a submitted or paid
     * run. The hours-change history stays, unlinked from the report.
     *
     * @throws \RuntimeException with a reason an admin can act on
     */
    public function resetToNotStarted(): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () {
            if ($this->hasLockedShowPay()) {
                throw new \RuntimeException('Pay for this show is already on a submitted or paid pay run, so the report has to stay.');
            }

            $this->restoreInventoryOnRejection();
            if ($this->items()->where('deducted_quantity', '>', 0)->exists()) {
                throw new \RuntimeException('Some stock this report took could not be put back (its location no longer has a stock row). Nothing was changed.');
            }

            Payout::where('show_id', $this->show_id)->where('status', 'draft')->delete();
            if (\Illuminate\Support\Facades\Schema::hasTable('time_entry_changes')) {
                \Illuminate\Support\Facades\DB::table('time_entry_changes')->where('streamer_log_entry_id', $this->id)->update(['streamer_log_entry_id' => null]);
            }

            $this->items()->delete();
            $this->delete();
        });
    }

    public function restoreInventoryOnRejection(): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () {
            static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $this->restoreInventoryWithinTransaction();
        }, 3);
    }

    private function restoreInventoryWithinTransaction(): void
    {
        if (! $this->show || ! $this->streamer) return;

        $inventoryService = app(\App\Services\InventoryService::class);
        $locations = $this->inventoryPostingLocations();

        foreach ($this->items()->with('inventoryItem')->where('deducted_quantity', '>', 0)->get() as $line) {
            if (! $line->inventoryItem) continue;

            $item = $line->inventoryItem;
            $quantity = (int) $line->deducted_quantity;
            // A reversal returns stock to its original shelf, even if the
            // visibility policy changed after posting. It never chooses a new shelf.
            $candidates = $line->inventory_location_id ? InventoryLocation::whereKey($line->inventory_location_id)->get() : $locations;

            foreach ($candidates as $location) {
                $stock = InventoryStock::where('inventory_item_id', $item->id)
                    ->where('inventory_location_id', $location->id)
                    ->lockForUpdate()
                    ->first();
                if ($stock === null) continue;

                $inventoryService->adjustStock(
                    $item,
                    $location,
                    (float) $stock->quantity + $quantity,
                    "Show report reversed - {$this->show->title}",
                    'show_reversal',
                    'show',
                    $this->show->id,
                    // The line's own cost: typed, or frozen when it was posted.
                    legacyReversalCost: $line->unit_cost !== null
                        ? (float) $line->unit_cost
                        : ($line->fifo_cost_total !== null && (float) $line->deducted_quantity > 0 ? round((float) $line->fifo_cost_total / (float) $line->deducted_quantity, 4) : null),
                );
                $line->update(['deducted_quantity' => 0, 'fifo_cost_total' => null]);
                break;
            }
        }
    }
}
