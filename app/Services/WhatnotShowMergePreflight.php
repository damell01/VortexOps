<?php

namespace App\Services;

use App\Models\Show;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read-only dependency survey, never authority to perform a merge. */
final class WhatnotShowMergePreflight
{
    public function inspect(Show $manual): array
    {
        $manual = Show::query()->findOrFail($manual->id);
        abort_unless(ManualWhatnotShowLink::canStage($manual), 403);

        $review = data_get($manual->raw_import_payload, '_manual_whatnot_review');
        $candidateId = (int) data_get($review, 'show_id', 0);
        $candidate = $candidateId && ManualWhatnotShowLink::optionLabel($manual, $candidateId)
            ? Show::query()->find($candidateId) : null;

        if (! $candidate || strtolower((string) $candidate->whatnot_show_id) !== data_get($review, 'uuid')) {
            return ['status' => 'blocked', 'scan_complete' => false, 'dependencies' => [],
                'reasons' => ['The selected Whatnot match is missing or has changed. Select it again.']];
        }

        $reasons = [];
        $dependencies = [];
        $complete = true;
        try {
            if (ManualWhatnotShowLink::hasCompetingProposal($manual, $candidate)) {
                $reasons[] = 'The selected imported show has competing proposed matches. Clear the conflicting proposal before reconciliation.';
            }
            $schema = DB::connection()->getSchemaBuilder();
            foreach ($schema->getTables() as $tableInfo) {
                $table = $tableInfo['name'];
                if ($table === 'shows') continue;
                $columns = collect($schema->getColumns($table))->pluck('name')->all();
                $references = [];
                foreach ($schema->getForeignKeys($table) as $fk) {
                    if ($fk['foreign_table'] !== 'shows') continue;
                    if ($fk['foreign_columns'] !== ['id'] || count($fk['columns']) !== 1) {
                        $complete = false;
                        $reasons[] = 'An unsupported show foreign key requires engineering review.';
                        continue;
                    }
                    $references[$fk['columns'][0]] = 'local';
                }
                foreach ($columns as $column) {
                    if ($column === 'whatnot_show_id' || str_ends_with($column, '_whatnot_show_id')) {
                        $references[$column] ??= 'external';
                    } elseif ($column === 'show_id' || str_ends_with($column, '_show_id')) {
                        $references[$column] ??= 'local';
                    }
                }
                foreach ($references as $column => $kind) {
                    // Do not read record contents or monetary values. Counts
                    // include soft-deleted rows and bypass Eloquent's scopes.
                    $manualCount = $kind === 'local' ? DB::table($table)->where($column, $manual->id)->count() : 0;
                    $importedQuery = DB::table($table)->where($column,
                        $kind === 'local' ? $candidate->id : $candidate->whatnot_show_id);
                    if ($kind === 'external') {
                        if (! in_array('whatnot_channel_id', $columns, true)) {
                            $reasons[] = 'An external-ID reference lacks a channel discriminator and needs separate review.';
                            continue;
                        }
                        $importedQuery->where('whatnot_channel_id', $candidate->whatnot_channel_id);
                    }
                    $importedCount = $importedQuery->count();
                    if ($manualCount || $importedCount) {
                        $dependencies[] = ['reference' => $table.'.'.$column,
                            'manual' => $manualCount, 'imported' => $importedCount];
                    }
                }

                // Activity/audit and other polymorphic links need their own
                // type discriminator, not just a coincidentally equal ID.
                foreach ($columns as $typeColumn) {
                    if (! str_ends_with($typeColumn, '_type')) continue;
                    $idColumn = substr($typeColumn, 0, -5).'_id';
                    if (! in_array($idColumn, $columns, true)) continue;
                    $types = array_unique([Show::class, $manual->getMorphClass(), 'show']);
                    $query = DB::table($table)->whereIn($typeColumn, $types);
                    $manualCount = (clone $query)->where($idColumn, $manual->id)->count();
                    $importedCount = (clone $query)->where($idColumn, $candidate->id)->count();
                    if ($manualCount || $importedCount) {
                        $dependencies[] = ['reference' => $table.'.'.$idColumn.' (show reference)',
                            'manual' => $manualCount, 'imported' => $importedCount];
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
            $complete = false;
            $reasons[] = 'Dependency scan could not finish; no reconciliation is permitted.';
        }

        if (collect($dependencies)->contains(fn ($row) => $row['manual'] || $row['imported'])) {
            $reasons[] = 'Existing linked records require preservation; none will be moved or deleted.';
        }
        foreach ([$manual, $candidate] as $show) {
            foreach (['units_sold', 'gross_revenue', 'whatnot_net', 'whatnot_fees', 'whatnot_payout_amount',
                'tips', 'paper_sales_gross', 'paper_sales_units', 'completed_earnings', 'giveaway_spend',
                'shipping_surcharge_count', 'shipping_surcharge_total'] as $field) {
                if ((float) $show->getAttribute($field) !== 0.0) {
                    $reasons[] = 'One or both shows have persisted sales, inventory or financial figures.';
                    break 2;
                }
            }
        }
        // A zero-row survey is not a proof of merge safety: raw JSON, cached
        // jobs, audit/provenance, external IDs and aggregate/report rules may
        // carry indirect references. Never mark this review safe to execute.
        $reasons[] = 'Canonical reconciliation is blocked until indirect references, sync concurrency and reporting behavior are verified.';

        return ['status' => 'blocked', 'scan_complete' => $complete,
            'dependencies' => $dependencies, 'reasons' => array_values(array_unique($reasons))];
    }

    public function description(Show $manual): string
    {
        $result = $this->inspect($manual);
        $parts = $result['reasons'];
        foreach ($result['dependencies'] as $row) {
            $parts[] = $row['reference'].': '.$row['manual'].' manual / '.$row['imported'].' imported.';
        }
        return implode(' ', $parts);
    }
}
