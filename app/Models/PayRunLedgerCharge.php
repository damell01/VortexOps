<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayRunLedgerCharge extends Model
{
    public const STATUS_LABELS = [
        'pending' => 'Will deduct',
        'deducted' => 'Deducted',
        'removed' => 'Removed',
        'carried' => 'Next run',
        'not_deducted' => 'Not deducted',
    ];

    protected $fillable = [
        'weekly_payout_batch_id', 'streamer_id', 'whatnot_ledger_entry_id', 'show_id', 'category',
        'ledger_amount', 'amount', 'deducted_amount', 'status', 'edited', 'reason', 'updated_by',
    ];

    protected $casts = [
        'ledger_amount' => 'decimal:2',
        'amount' => 'decimal:2',
        'deducted_amount' => 'decimal:2',
        'edited' => 'boolean',
    ];

    /**
     * Presentation only: an edited row may stay pending for audit even
     * when it does not participate in this run's current deduction plan.
     */
    public function displayStatus(?array $personPlan): string
    {
        if ($this->status !== 'pending') {
            return $this->status;
        }

        if (in_array($this->id, $personPlan['carried'] ?? [], true)) {
            return 'carried';
        }

        return in_array($this->id, $personPlan['applied'] ?? [], true) ? 'pending' : 'not_deducted';
    }

    public function batch(): BelongsTo { return $this->belongsTo(WeeklyPayoutBatch::class, 'weekly_payout_batch_id'); }
    public function streamer(): BelongsTo { return $this->belongsTo(Streamer::class); }
    public function ledgerEntry(): BelongsTo { return $this->belongsTo(WhatnotLedgerEntry::class, 'whatnot_ledger_entry_id'); }
    public function show(): BelongsTo { return $this->belongsTo(Show::class); }
    public function updater(): BelongsTo { return $this->belongsTo(User::class, 'updated_by'); }
}
