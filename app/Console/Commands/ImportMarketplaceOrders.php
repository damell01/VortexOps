<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Services\MarketplaceOrderImporter;

class ImportMarketplaceOrders extends Command
{
    protected $signature = 'whatnot:marketplace-import {--apply : Persist verified marketplace orders}';
    protected $description = 'Reconcile marketplace orders from existing captured Whatnot order snapshots';

    public function handle(MarketplaceOrderImporter $importer): int
    {
        $dryRun = ! $this->option('apply');
        $failed = false;
        $snapshots = DB::table('whatnot_api_snapshots')->where('resource','orders')->select('id','whatnot_channel_id')->orderBy('id')->cursor();
        foreach ($snapshots as $snapshot) {
            try {
                $counts = $importer->import((int)$snapshot->whatnot_channel_id,(int)$snapshot->id,$dryRun);
                $this->line('Snapshot '.$snapshot->id.': '.json_encode($counts));
            } catch (\Throwable $e) {
                $failed = true;
                $this->error('Snapshot '.$snapshot->id.' could not be reconciled.');
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
