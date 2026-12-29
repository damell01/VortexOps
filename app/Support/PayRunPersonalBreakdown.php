<?php

namespace App\Support;

use App\Models\Payout;
use Illuminate\Support\Collection;

/**
 * Break apart the personal payroll already recorded on the run. Never
 * recalculate saved profit share or infer an unrecorded historical wage split.
 */
final class PayRunPersonalBreakdown
{
    public static function forLines(Collection $lines): array
    {
        $totals = array_fill_keys(['hourly','shipping','share','allowance','marketplace','combined','tips','recorded','loans','ledger','basis_burden'], 0);
        $cents = fn ($value) => (int) round((float) $value * 100);

        foreach ($lines as $line) {
            $pay = $cents($line->calculated_payout);
            $tips = $cents($line->tips_included);
            $loan = $cents($line->loan_repayment_deducted);
            $ledger = $cents($line->ledger_charges_deducted);
            $gross = $pay + $loan + $ledger - $tips;
            $totals['tips'] += $tips;
            $totals['loans'] += $loan;
            $totals['ledger'] += $ledger;
            $totals['recorded'] += $pay;
            if (in_array($line->payout_type, ['profit_share','shift_share'], true) && $line->marketplace_order_id === null) {
                $totals['basis_burden'] += $cents($line->burden_amount);
            }

            if ($line->marketplace_order_id !== null) $totals['marketplace'] += $gross;
            elseif ($line->payout_type === 'weekly_burden_allowance') $totals['allowance'] += $gross;
            elseif (in_array($line->payout_type, ['hourly','clocked_time'], true)) $totals['hourly'] += $gross;
            elseif (in_array($line->payout_type, ['pwe_labels','fulfillment_shipments'], true)) $totals['shipping'] += $gross;
            elseif (in_array($line->payout_type, ['profit_share','shift_share'], true)) $totals['share'] += $gross;
            elseif ($line->payout_type === 'show_hours' && ($split = self::wageSplit($line, $gross)) !== null) {
                $totals['hourly'] += $split[0];
                $totals['shipping'] += $split[1];
            } else $totals['combined'] += $gross;
        }

        return array_map(fn ($cents) => $cents / 100, $totals);
    }

    /**
     * Only itemize combined show wages when recorded hours, counts and the
     * immutable rate snapshot produce exactly that line's gross amount.
     */
    private static function wageSplit(Payout $line, int $gross): ?array
    {
        $rates = data_get($line->compensation_snapshot, 'effective', []);
        if (!is_array($rates) || !is_numeric($rates['hourly_rate'] ?? null) || $line->hours_worked === null) return null;
        $hourly = (int) round((float)$rates['hourly_rate'] * (float)$line->hours_worked * 100);
        $shipping = 0;

        if (($rates['payout_type'] ?? null) === 'shift_share') {
            if (!is_numeric($rates['pwe_rate'] ?? null) || !is_numeric($rates['label_rate'] ?? null)
                || $line->pwe_count === null || $line->label_count === null) return null;
            $shipping = (int) round(((float)$line->pwe_count * (float)$rates['pwe_rate']
                + (float)$line->label_count * (float)$rates['label_rate']) * 100);
        }

        return $hourly + $shipping === $gross ? [$hourly, $shipping] : null;
    }
}
