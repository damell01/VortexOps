<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\PayRunAutomationService;
use Illuminate\Console\Command;

class SyncPayRuns extends Command
{
    protected $signature = 'payroll:sync-pay-runs {--week= : Any date in the scheduled period to sync} {--force : Recalculate drafts; only explicitly opted-in types can create runs}';

    protected $description = 'Create drafts only for pay run types with a schedule and automatic creation enabled.';

    public function handle(PayRunAutomationService $automation): int
    {
        $recalculate = $this->option('force') || Setting::getBool('payroll_auto_recalculate_drafts', true);

        try {
            // One run per business once people are in businesses.
            $results = $automation->syncAllForWeek($this->option('week') ?: now(), $recalculate, scheduled: true);
            if ($recalculate) {
                $conflicts = collect($results)->flatMap(fn ($r) => $r['conflict_run_ids'] ?? [])->unique()->all();
                app(\App\Services\WhatnotDraftPayrollRefresh::class)->refreshOpenDrafts($conflicts);
            }
        } catch (\Throwable $e) {
            Setting::set('payroll_last_automation_checked_at', now()->toISOString());
            Setting::set('payroll_last_automation_error', $e->getMessage());
            report($e);
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->line('Draft recalculation: ' . ($recalculate ? 'enabled' : 'disabled'));
        $notices = [];
        $blocked = [];
        foreach ($results as $result) {
            $batch = $result['batch'];
            if (isset($result['scheduled_notice'])) {
                $notices[] = $result['scheduled_notice'];
                if ($result['scheduled_outcome'] === 'blocked') $blocked[] = $result['scheduled_notice'];
                $this->warn($result['scheduled_notice']);
                continue;
            }
            $action = $result['created'] ? 'Created' : ($batch->status === 'draft' ? 'Updated' : 'Unchanged');
            $this->info($action . " Pay Run #{$batch->id} ({$batch->businessLabel()}): {$batch->week_start->toDateString()} - {$batch->week_end->toDateString()}");
            $this->line('Shows scanned: ' . $result['shows_scanned']);
            $this->line('New payouts attached: ' . $result['payouts_attached']);
            $this->line('Total: $' . number_format((float) $batch->total_payout, 2));

            foreach ($result['warnings'] as $warning) {
                $this->warn($warning);
            }
        }

        // A legitimate overlap is operator information, not a crash. Keep
        // the latest complete check separate from the last successful actual
        // payroll calculation, and clear stale errors only after this loop.
        $notice = implode("\n", $notices);
        $previous = (string) Setting::get('payroll_last_automation_warning', '');
        Setting::set('payroll_last_automation_warning', $notice);
        Setting::set('payroll_last_automation_checked_at', now()->toISOString());
        Setting::set('payroll_last_automation_error', '');
        if ($blocked !== [] && $notice !== $previous) {
            logger()->warning('Scheduled payroll periods need review.', ['notices' => $blocked]);
        }

        return self::SUCCESS;
    }
}
