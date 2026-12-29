<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Deterministic allocation of one shared weekly burden, not one per streamer
 * or channel. Amounts are integer cents, and the monthly cap belongs to the
 * scheduled payday (not the show date, invoice date or execution time).
 *
 * Pure policy. The caller must obtain all eligible periods for a payday month,
 * including existing immutable allocations, under an arrangement-level lock.
 * It must persist the selected first show and separate positive allowance
 * atomically with the ordinary payroll transaction. Never backfill history
 * by calling this class alone.
 */
final class SharedWeeklyBurdenPlan
{
    /**
     * @param list<array{period_start:string,period_end:string,show_id:int,streamer_id:int,show_date:string}> $shows
     *   Eligible group-owned show reports only. The caller must exclude
     *   independent sales splits, marketplace orders, cancellations and
     *   mixed/unverified ownership.
     * @param list<array{period_start:string,period_end:string,payday:string,show_id:int,streamer_id:int,amount_cents:int}> $locked
     *   Allocations already finalized in chronological or nonchronological order.
     *   They remain unchanged even if an earlier report is subsequently entered.
     * @return list<array{period_start:string,period_end:string,payday:string,show_id:int,streamer_id:int,amount_cents:int,locked:bool}>
     */
    public static function allocate(
        array $shows,
        array $locked,
        string $effectiveFrom,
        int $amountCents,
        int $maxWeeks,
        int $monthlyCapCents,
        int $paydayOffsetDays,
    ): array {
        if ($amountCents <= 0 || $maxWeeks < 1 || $maxWeeks > 5 || $monthlyCapCents <= 0
            || $paydayOffsetDays < 0 || $paydayOffsetDays > 14) {
            throw new InvalidArgumentException('Invalid shared weekly burden policy.');
        }
        $effective = self::date($effectiveFrom);
        $reserved = [];
        $weekCount = $monthTotal = [];
        foreach ($locked as $row) {
            self::validatePeriod($row['period_start'], $row['period_end']);
            $payday = self::date($row['payday']);
            $key = $row['period_start'];
            if (isset($reserved[$key]) || $row['amount_cents'] < 0
                || $row['show_id'] <= 0 || $row['streamer_id'] <= 0) {
                throw new InvalidArgumentException('Conflicting historical burden allocation.');
            }
            foreach ($reserved as $previous) {
                if ($previous['period_start'] <= $row['period_end'] && $previous['period_end'] >= $key) {
                    throw new InvalidArgumentException('Overlapping historical burden allocations.');
                }
            }
            $month = $payday->format('Y-m');
            // An already closed zero-cap decision fixes the period without
            // spending a future month's monetary or count capacity.
            if ($row['amount_cents'] > 0) {
                $weekCount[$month] = ($weekCount[$month] ?? 0) + 1;
                $monthTotal[$month] = ($monthTotal[$month] ?? 0) + $row['amount_cents'];
            }
            $reserved[$key] = array_merge($row, ['locked' => true]);
        }

        $first = [];
        foreach ($shows as $row) {
            $start = self::validatePeriod($row['period_start'], $row['period_end']);
            $date = self::date($row['show_date']);
            if ($date->lt($start) || $date->gt(self::date($row['period_end']))
                || $row['show_id'] <= 0 || $row['streamer_id'] <= 0) {
                throw new InvalidArgumentException('Invalid eligible burden show.');
            }
            // Do not retrofit a partial or historical week.
            if ($start->lt($effective)) {
                continue;
            }
            $key = $row['period_start'];
            if (isset($reserved[$key])) {
                if ($reserved[$key]['period_end'] !== $row['period_end']) {
                    throw new InvalidArgumentException('Historical payroll period changed.');
                }
                continue;
            }
            if (isset($first[$key]) && $first[$key]['period_end'] !== $row['period_end']) {
                throw new InvalidArgumentException('Eligible payroll period changed.');
            }
            if (! isset($first[$key]) || [$row['show_date'], $row['show_id'], $row['streamer_id']]
                < [$first[$key]['show_date'], $first[$key]['show_id'], $first[$key]['streamer_id']]) {
                $first[$key] = $row;
            }
        }
        ksort($first);
        foreach ($first as $key => $row) {
            foreach ($reserved as $previous) {
                if ($previous['period_start'] <= $row['period_end'] && $previous['period_end'] >= $key) {
                    throw new InvalidArgumentException('Overlapping eligible payroll periods.');
                }
            }
            $payday = self::date($row['period_end'])->addDays($paydayOffsetDays);
            $month = $payday->format('Y-m');
            if (($weekCount[$month] ?? 0) >= $maxWeeks
                || ($monthTotal[$month] ?? 0) + $amountCents > $monthlyCapCents) {
                continue;
            }
            $weekCount[$month] = ($weekCount[$month] ?? 0) + 1;
            $monthTotal[$month] = ($monthTotal[$month] ?? 0) + $amountCents;
            // The burden is a fixed weekly amount. Do not silently prorate a
            // charge if an administrator changes the rate or monthly cap.
            $reserved[$key] = [
                'period_start' => $key,
                'period_end' => $row['period_end'],
                'payday' => $payday->toDateString(),
                'show_id' => $row['show_id'],
                'streamer_id' => $row['streamer_id'],
                'amount_cents' => $amountCents,
                'locked' => false,
            ];
        }
        ksort($reserved);

        return array_values($reserved);
    }

    private static function validatePeriod(string $from, string $until): CarbonImmutable
    {
        $start = self::date($from);
        if ($start->addDays(6)->toDateString() !== $until) {
            throw new InvalidArgumentException('Shared burden requires a complete seven-day pay period.');
        }
        self::date($until);

        return $start;
    }

    private static function date(string $value): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
            if ($date && $date->toDateString() === $value) {
                return $date;
            }
        } catch (\Throwable) {
            // Carbon parses tolerant inputs by default; insist on exact dates.
        }
        throw new InvalidArgumentException('Invalid payroll date: '.$value);
    }
}
