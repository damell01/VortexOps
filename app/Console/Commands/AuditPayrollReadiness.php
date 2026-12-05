<?php

namespace App\Console\Commands;

use App\Models\Streamer;
use App\Models\WeeklyPayoutBatch;
use App\Models\LedgerEntry;
use App\Models\TimeEntry;
use App\Services\PayRunReadinessService;
use App\Services\PayRunReconciliationDiagnostics;
use App\Services\PayoutService;
use Illuminate\Console\Command;

class AuditPayrollReadiness extends Command
{
    protected $signature = 'payroll:audit-readiness {--run= : Specific pay run ID}';
    protected $description = 'Read-only review of payroll readiness, tips, employee profiles, loan history and attendance';

    public function handle(): int
    {
        $this->info('READ ONLY — no payroll, inventory, loans or employee records will be modified.');
        $members = Streamer::query()->where('status','active')->whereDoesntHave('user')->with('business')->get();
        $this->info('Active profiles without user accounts: '.$members->count());
        $this->table(['ID','Name','Business','Payouts','Loans'], $members->map(fn ($m)=>[$m->id,$m->name,$m->business?->name,$m->payouts()->count(),$m->loans()->count()])->all());

        $runs = WeeklyPayoutBatch::query()->with('business')
            ->when($this->option('run'),fn ($q)=>$q->whereKey((int)$this->option('run')),fn ($q)=>$q->where('status','draft'))
            ->orderByDesc('week_end')->get();
        if ($this->option('run') && $runs->isEmpty()) {
            $this->error('Pay run not found.');
            return self::FAILURE;
        }
        foreach ($runs as $run) {
            $this->newLine();
            $this->info("Run #{$run->id} — {$run->businessLabel()} — {$run->week_start->toDateString()} to {$run->week_end->toDateString()} — {$run->status}");
            $lines=$run->payouts()->with('streamer.user','show')->get();
            $this->table(['Person','Show','Type','Pay','Tips','Hours','Account'], $lines->map(fn ($p)=>[
                $p->streamer?->name ?? 'Unknown',$p->show?->title ?? 'Manual',$p->payout_type,
                $p->calculated_payout,$p->tips_included,$p->hours_worked,$p->streamer?->user ? 'Yes':'Missing'
            ])->all());
            if ($run->status==='draft') {
                $problems=app(PayRunReadinessService::class)->problems($run);
                $this->line('Readiness blockers: '.count($problems));
                foreach ($problems as $problem) $this->warn($problem);
                $preview=app(PayoutService::class)->previewFinalization($run);
                $this->line(sprintf('Expected gross %.2f / loans %.2f / net %.2f',$preview['gross'],$preview['loan'],$preview['net']));
            }
            foreach (app(PayRunReconciliationDiagnostics::class)->for($run) as $notice) {
                $this->warn($notice['label'].' — '.$notice['title'].': '.$notice['detail']);
            }
            $users=$lines->map(fn ($p)=>$p->streamer?->user_id)->filter()->unique();
            $entries=TimeEntry::query()->whereIn('user_id',$users)
                ->whereBetween('clocked_in_at',[$run->week_start->copy()->startOfDay(),$run->week_end->copy()->endOfDay()])
                ->where(fn ($q)=>$q->where('status','flagged')->orWhereNull('clocked_out_at'))->get();
            $this->table(['Time entry','User ID','Show ID','Status','Clock in','Clock out'], $entries->map(fn ($e)=>[$e->id,$e->user_id,$e->show_id,$e->status,$e->clocked_in_at?->toDateTimeString(),$e->clocked_out_at?->toDateTimeString()])->all());
        }

        $this->info('Loan history reconciliation (differences may reflect opening balances or older repayments):');
        $loans=\App\Models\StreamerLoan::query()->with('streamer')->withSum('payments','amount')->get();
        $differences=$loans->filter(fn ($l)=>abs((float)$l->original_amount-(float)$l->remaining_balance-(float)$l->payments_sum_amount)>.01);
        $this->table(['Loan ID','Employee','Original','Remaining','Recorded payments','Difference'],$differences->map(fn ($l)=>[
            $l->id,$l->streamer?->name,$l->original_amount,$l->remaining_balance,$l->payments_sum_amount ?? 0,
            round((float)$l->original_amount-(float)$l->remaining_balance-(float)$l->payments_sum_amount,2)
        ])->all());
        $balance=0.0;
        $mismatches=0;
        foreach (LedgerEntry::query()->orderBy('id')->cursor() as $entry) {
            $balance=round($balance+($entry->direction==='credit'?1:-1)*(float)$entry->amount,2);
            if (abs($balance-(float)$entry->balance_after)>.01) {
                if ($mismatches<20) $this->warn(sprintf('Finance ledger #%d: saved %.2f, computed %.2f',$entry->id,$entry->balance_after,$balance));
                $mismatches++;
            }
        }
        $this->info('Finance ledger running-balance differences: '.$mismatches);
        $this->info('Audit complete; no records changed.');
        return self::SUCCESS;
    }
}
