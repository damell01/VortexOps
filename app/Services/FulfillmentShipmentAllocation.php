<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/** Allocate confirmed categories independently; never duplicate or estimate counts. */
final class FulfillmentShipmentAllocation
{
    public static function resolve(array $packerIds, int $pwes, int $labels, string $method, array $custom = []): array
    {
        $ids = array_values(array_unique(array_map('intval', $packerIds)));
        sort($ids, SORT_NUMERIC);
        if (!$ids || min($ids) <= 0 || $pwes < 0 || $labels < 0
            || !in_array($method, ['single', 'even', 'custom'], true)
            || ($method === 'single' && count($ids) !== 1)) {
            throw ValidationException::withMessages(['allocation' => 'A valid contributor list and confirmed counts are required.']);
        }

        $result = [];
        if ($method === 'custom') {
            if (count($custom) !== count($ids) || array_diff(array_keys($custom), $ids)) {
                throw ValidationException::withMessages(['allocation' => 'Provide a split for every contributor and no other workers.']);
            }
            foreach ($ids as $id) {
                $row = $custom[$id] ?? [];
                foreach (['pwe', 'labels'] as $category) {
                    $count = filter_var($row[$category] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                    if ($count === false) {
                        throw ValidationException::withMessages(['allocation' => 'Each worker needs nonnegative whole-number counts for both categories.']);
                    }
                    $result[$id][$category] = $count;
                }
            }
        } else {
            foreach ($ids as $index => $id) {
                $result[$id] = [
                    'pwe' => intdiv($pwes, count($ids)) + (int) ($index < $pwes % count($ids)),
                    'labels' => intdiv($labels, count($ids)) + (int) ($index < $labels % count($ids)),
                ];
            }
        }

        if (array_sum(array_column($result, 'pwe')) !== $pwes || array_sum(array_column($result, 'labels')) !== $labels) {
            throw ValidationException::withMessages(['allocation' => 'Individual allocations must add up to the verified totals in both categories.']);
        }

        return $result;
    }
}
