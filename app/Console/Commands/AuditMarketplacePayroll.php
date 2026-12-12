<?php
namespace App\Console\Commands;

use App\Services\MarketplaceEarnings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditMarketplacePayroll extends Command
{
    protected $signature = 'accounting:marketplace-payroll-audit {--from=} {--until=}';
    protected $description = 'Review marketplace earnings and compensation readiness without changing payroll';

    public function handle(MarketplaceEarnings $earnings): int
    {
        $today = now('America/Chicago');
        $filters = validator([
            'from'=>$this->option('from') ?? $today->copy()->startOfMonth()->toDateString(),
            'until'=>$this->option('until') ?? $today->toDateString(),
        ],['from'=>'required|date_format:Y-m-d','until'=>'required|date_format:Y-m-d|after_or_equal:from']);
        if ($filters->fails()) {
            $this->error($filters->errors()->first());
            return self::FAILURE;
        }
        $dates = $filters->validated();
        $rows = DB::table('marketplace_orders as m')->leftJoin('streamers as s','s.id','=','m.streamer_id')
            ->whereDate('m.ordered_at','>=',$dates['from'])->whereDate('m.ordered_at','<=',$dates['until'])
            ->orderBy('m.id')->get(['m.*','s.name as streamer']);
        $results = $earnings->forOrders($rows);
        $output = [];
        foreach ($rows as $row) {
            $entry = $results[$row->id];
            $state = match(true) {
                in_array($entry['state'],MarketplaceEarnings::BLOCKED_STATES,true) => 'Excluded: '.$entry['state'],
                $row->streamer_id === null => 'Needs streamer assignment',
                $entry['net'] === null => 'Needs ledger earnings',
                $row->accounting_compensation === null => 'Needs compensation review',
                default => 'Compensation recorded for reporting; payroll linkage not verified',
            };
            $output[] = [$row->id,$row->streamer ?? 'Unassigned',$entry['net'] ?? '—',$entry['tips'] ?? '—',$entry['corrections'] ?? '—',$row->accounting_compensation ?? '—',$state];
        }
        $this->table(['Order','Streamer','Net earnings','Tips','Corrections','Reporting compensation','Review status'],$output);
        $this->info(count($output).' marketplace orders reviewed. No payroll or accounting records changed.');
        $this->warn('Marketplace reporting compensation is not proof of payroll payment. No order-level payroll linkage exists.');
        return self::SUCCESS;
    }
}
