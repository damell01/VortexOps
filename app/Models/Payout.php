<?php

namespace App\Models;

use App\Models\Concerns\AuditsUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

class Payout extends Model
{
    use LogsActivity, AuditsUpdates;

    protected static array $doNotRecordEvents = ['updated'];
    private bool $writingAutomaticCalculation = false;


    protected static function booted(): void
    {
        static::saving(function (Payout $payout) {
            $batchId = $payout->getOriginal('weekly_payout_batch_id');
            $batchLocked = $payout->exists && $batchId && WeeklyPayoutBatch::whereKey($batchId)->where('status', '!=', 'draft')->exists();
            if ($payout->exists && ($batchLocked || !in_array($payout->getOriginal('status'), ['draft', 'pending'], true))) {
                $financialFields = [
                    'marketplace_order_id', 'marketplace_component', 'streamer_id', 'show_id', 'payout_type', 'gross_show_revenue',
                    'product_cost', 'hours_worked', 'shipments_count', 'burden_amount',
                    'net_revenue_basis', 'owner_fee_deducted', 'loan_repayment_deducted', 'ledger_charges_deducted',
                    'tips_included', 'pwe_count', 'label_count', 'burden_rate_applied',
                    'calculated_payout', 'compensation_snapshot', 'calculation_version', 'automatic_calculation',
                ];

                if (collect($financialFields)->contains(fn (string $field) => $payout->isDirty($field))) {
                    throw new \RuntimeException('Finalized payout calculations are historical and cannot be recalculated.');
                }

                return;
            }

            // An explicit edit to an automatic line owns its amount from now
            // on, even if an editor did not set a custom override marker.
            if ($payout->exists && ! $payout->writingAutomaticCalculation
                && is_array($payout->getOriginal('automatic_calculation'))
                && ($payout->getOriginal('automatic_calculation')['source'] ?? null) !== 'manual'
                && $payout->isDirty(['calculated_payout','calculation_notes','routing_bank_label','gross_show_revenue',
                    'product_cost','hours_worked','shipments_count','pwe_count','label_count','tips_included',
                    'net_revenue_basis','burden_amount','owner_fee_deducted','loan_repayment_deducted','ledger_charges_deducted'])) {
                $payout->markManualCalculation();
            }

            if (! $payout->streamer_id) {
                return;
            }

            $member = Streamer::find($payout->streamer_id);
            if (! $member) {
                return;
            }

            $resolved = $member->effectiveCompensation();
            $payout->compensation_snapshot = [
                'member_type' => $resolved['member_type'],
                'structure' => $resolved['structure'],
                'defaults' => $resolved['defaults'],
                'overrides' => $resolved['overrides'],
                'effective' => $resolved['effective'],
                'legacy' => $resolved['legacy'],
            ];
            $payout->calculation_version = $resolved['version'];
        });
    }

    /** @return array<int,string> */
    public function auditableFields(): array
    {
        return ['status', 'calculated_payout', 'weekly_payout_batch_id', 'calculation_version'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'calculated_payout', 'weekly_payout_batch_id', 'calculation_version'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('payout');
    }

    protected $fillable = [
        'show_id',
        'streamer_id',
        'whatnot_channel_id',
        'weekly_payout_batch_id',
        'payout_type',
        'gross_show_revenue',
        'product_cost',
        'hours_worked',
        'shipments_count',
        'burden_amount',
        'net_revenue_basis',
        'owner_fee_deducted',
        'loan_repayment_deducted', 'ledger_charges_deducted',
        'tips_included',
        'pwe_count',
        'label_count',
        'burden_rate_applied',
        'routing_bank_label',
        'calculated_payout',
        'calculation_notes',
        'compensation_snapshot',
        'calculation_version',
        'automatic_calculation',
        'status',
        'shipping_surcharge_deducted',
    ];

    protected $casts = [
        'gross_show_revenue' => 'decimal:2',
        'product_cost' => 'decimal:2',
        'hours_worked' => 'decimal:2',
        'shipments_count' => 'integer',
        'burden_amount' => 'decimal:2',
        'net_revenue_basis' => 'decimal:2',
        'owner_fee_deducted' => 'decimal:2',
        'loan_repayment_deducted' => 'decimal:2',
        'ledger_charges_deducted' => 'decimal:2',
        'tips_included' => 'decimal:2',
        'burden_rate_applied' => 'decimal:4',
        'calculated_payout' => 'decimal:2',
        'pwe_count' => 'integer',
        'label_count' => 'integer',
        'shipping_surcharge_deducted' => 'decimal:2',
        'compensation_snapshot' => 'array',
        'automatic_calculation' => 'array',
    ];

    public function exclusionIdentity(): ?string
    {
        if ($this->marketplace_order_id) return "marketplace:{$this->marketplace_order_id}:{$this->marketplace_component}";
        if ($this->payout_type === 'clocked_time') return "clocked_time:{$this->streamer_id}";
        if ($this->show_id && !in_array($this->payout_type, ['run_adjustment','other_payment'], true)) {
            return "show:{$this->show_id}:{$this->streamer_id}:{$this->payout_type}";
        }
        return null;
    }

    public function saveManualDraftEdit(array $data): self
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            $run = $this->weekly_payout_batch_id ? WeeklyPayoutBatch::query()->lockForUpdate()->find($this->weekly_payout_batch_id) : null;
            $line = self::query()->lockForUpdate()->findOrFail($this->id);
            abort_unless($line->status === 'draft' && (!$line->weekly_payout_batch_id || ($run && $run->status === 'draft' && $line->weekly_payout_batch_id == $run->id)), 403);
            $line->fill($data);
            $line->markManualCalculation();
            $line->save();
            if ($run) $run->recalculateTotal();
            return $line;
        }, 3);
    }

    public function removeFromDraft(): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () {
            $run = $this->weekly_payout_batch_id ? WeeklyPayoutBatch::query()->lockForUpdate()->find($this->weekly_payout_batch_id) : null;
            $line = self::query()->lockForUpdate()->findOrFail($this->id);
            abort_unless($line->status === 'draft' && (!$line->weekly_payout_batch_id || ($run && $run->status === 'draft' && $line->weekly_payout_batch_id == $run->id)), 403);
            if ($run && ($key = $line->exclusionIdentity())) {
                $run->update(['payout_exclusions' => array_values(array_unique([...($run->payout_exclusions ?? []), $key]))]);
            }
            $deleted = (bool) $line->delete();
            if ($run) $run->recalculateTotal();
            return $deleted;
        }, 3);
    }

    public function markManualCalculation(): void
    {
        $this->automatic_calculation = ['source' => 'manual'];
    }

    public function isManualPayrollAmount(): bool
    {
        return ($this->automatic_calculation['source'] ?? null) === 'manual'
            || str_contains((string) $this->calculation_notes, 'Manual Pay Run override');
    }

    public function isAutomaticPayrollAmount(string $source): bool
    {
        return ($this->automatic_calculation['source'] ?? null) === $source
            && ! $this->isManualPayrollAmount()
            && ! str_contains((string) $this->calculation_notes, '[OTHER_PAYMENT]');
    }

    public function automaticInputChanged(string $source, string $hash): bool
    {
        return ! $this->isAutomaticPayrollAmount($source)
            || ($this->automatic_calculation['input_hash'] ?? null) !== $hash;
    }

    public function saveAutomaticCalculation(string $source, string $hash): bool
    {
        $this->automatic_calculation = ['source' => $source, 'input_hash' => $hash];
        $this->writingAutomaticCalculation = true;
        try {
            return $this->save();
        } finally {
            $this->writingAutomaticCalculation = false;
        }
    }

    public function show(): BelongsTo { return $this->belongsTo(Show::class, 'show_id'); }
    public function streamer(): BelongsTo { return $this->belongsTo(Streamer::class); }
    public function batch(): BelongsTo { return $this->belongsTo(WeeklyPayoutBatch::class, 'weekly_payout_batch_id'); }
    public function channel(): BelongsTo { return $this->belongsTo(WhatnotChannel::class, 'whatnot_channel_id'); }

    public function scopeInChannelContext(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Support\ChannelContext::isScoped()
            ? $query->where('whatnot_channel_id', \App\Support\ChannelContext::currentId())
            : $query;
    }

    /** Limit to the business payroll is being run for (App\Support\BusinessContext), if any. Payroll pages only. */
    public function scopeInBusinessContext(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Support\BusinessContext::isScoped()
            ? $query->whereHas('streamer', fn ($s) => $s->where('business_id', \App\Support\BusinessContext::currentId()))
            : $query;
    }

    public static function statusLabels(): array
    {
        return [
            'draft' => 'Draft',
            'approved' => 'Approved',
            'paid' => 'Paid',
        ];
    }
}
