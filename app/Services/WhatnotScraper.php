<?php

namespace App\Services;

use App\Models\Shipment;
use App\Models\Show;
use App\Models\ShowIngestionLog;
use App\Models\StreamerLogEntry;
use App\Models\WhatnotChannel;
use App\Models\WhatnotLedgerEntry;
use App\Models\WhatnotShowOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class WhatnotScraper
{
    public const EXIT_SELECTOR_MISS  = 2;
    public const EXIT_AUTH_REQUIRED  = 3;
    public const EXIT_RATE_LIMITED   = 4;

    private string $scriptPath;
    private string $nodeBin;

    public function __construct()
    {
        $this->scriptPath = base_path('scripts/whatnot-runner.cjs');
        $this->nodeBin    = config('vortex.whatnot.node_bin', 'node');
    }

    public function testConnection(bool $debug = false): array
    {
        $env = $this->baseEnv($debug);
        $env['WHATNOT_MODE'] = 'test';
        $process = $this->makeProcess($env, timeout: 60);
        $this->withBrowserLock(fn () => $process->run());
        $stderr = trim($process->getErrorOutput());
        $stdout = trim($process->getOutput());
        if ($stderr) Log::channel('stack')->warning('WhatnotScraper testConnection stderr', ['output' => $stderr]);
        if (! $process->isSuccessful()) throw new \RuntimeException('Connection test failed: ' . ($stderr ?: "Scraper exited with code {$process->getExitCode()}"));
        $data = json_decode($stdout, true);
        if (json_last_error() !== JSON_ERROR_NONE || empty($data['connected'])) throw new \RuntimeException('Unexpected scraper response during test: ' . $stdout);
        return $data;
    }

    public function fetchShows(
        int $limit = 50,
        bool $debug = false,
        ?string $channelUsername = null,
        ?callable $onProgress = null,
        ?string $seedLiveId = null,
        ?string $expectedTitle = null,
        ?string $expectedDate = null,
    ): array {
        $env = $this->baseEnv($debug);
        $env['WHATNOT_MODE'] = 'analytics';
        $env['WHATNOT_LIMIT'] = (string) $limit;
        if ($channelUsername) $env['WHATNOT_CHANNEL_NAME'] = $channelUsername;
        // Normal imports now start from Seller Hub -> Past and use each row's
        // own See Analytics href. Seed UUIDs are retained only for legacy callers
        // and are intentionally not sent to the normal analytics mode.
        $timeoutSeconds = max(1200, (int) ceil($limit / 50) * 1200);
        $process = $this->makeProcess($env, timeout: $timeoutSeconds);
        $this->withBrowserLock(function () use ($process, $onProgress) {
            $onProgress ? $this->streamProcess($process, $onProgress) : $process->run();
        }, waitSeconds: $timeoutSeconds);
        $stderr = trim($process->getErrorOutput());
        $stdout = trim($process->getOutput());
        if ($stderr) {
            Log::channel('stack')->warning('WhatnotScraper stderr', ['output' => $stderr, 'channel' => $channelUsername]);
            if ($debug) fwrite(STDERR, $stderr . "\n");
        }
        $this->throwForExitCode((int) $process->getExitCode(), $stderr, $process->getCommandLine());
        if (! $process->isSuccessful()) throw new \RuntimeException('Whatnot scraper failed: ' . ($stderr ?: "Scraper exited with code {$process->getExitCode()}"));
        if (empty($stdout)) return [];
        $data = json_decode($stdout, true);
        if (json_last_error() !== JSON_ERROR_NONE) throw new \RuntimeException('Whatnot scraper returned invalid JSON: ' . json_last_error_msg());
        return is_array($data) ? $data : [];
    }

    public function fetchSellerHubIndex(?string $channelUsername = null, bool $debug = false, ?callable $onProgress = null, ?string $since = null): array
    {
        $env = $this->baseEnv($debug);
        $env['WHATNOT_MODE'] = 'reconcile-index';
        $env['WHATNOT_RECONCILE_MAX_PASSES'] = '100';
        if ($since) $env['WHATNOT_RECONCILE_SINCE'] = $since;
        if ($channelUsername) $env['WHATNOT_CHANNEL_NAME'] = $channelUsername;
        $timeout = 1800;
        $process = $this->makeProcess($env, timeout: $timeout);
        $this->withBrowserLock(function () use ($process, $onProgress) {
            $onProgress ? $this->streamProcess($process, $onProgress) : $process->run();
        }, waitSeconds: $timeout);
        $stderr = trim($process->getErrorOutput());
        $stdout = trim($process->getOutput());
        if ($stderr) Log::channel('stack')->warning('Whatnot Seller Hub index stderr', ['output' => $stderr, 'channel' => $channelUsername]);
        $this->throwForExitCode((int) $process->getExitCode(), $stderr, $process->getCommandLine());
        if (! $process->isSuccessful()) throw new \RuntimeException('Seller Hub index failed: '.($stderr ?: "Scraper exited with code {$process->getExitCode()}"));
        if ($stdout === '') return [];
        $data = json_decode($stdout, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data) || empty($data['_seller_hub_index'])) {
            throw new \RuntimeException('Seller Hub index returned invalid JSON: '.json_last_error_msg());
        }
        return $data;
    }

    public function fetchHistoricalAnalytics(
        string $since,
        ?string $channelUsername = null,
        ?callable $onProgress = null,
        array $targetLiveIds = [],
        int $batchSize = 5,
        array $targetMetadata = [],
    ): array {
        $env = $this->baseEnv(false);
        $env['WHATNOT_MODE'] = 'historical-analytics';
        $env['WHATNOT_ANALYTICS_SINCE'] = $since;
        $env['WHATNOT_ANALYTICS_BATCH_SIZE'] = (string) max(1, min(10, $batchSize));
        if ($targetLiveIds !== []) {
            $env['WHATNOT_ANALYTICS_TARGET_IDS'] = implode(',', array_values(array_unique(array_filter(array_map('strval', $targetLiveIds)))));
        }
        if ($targetMetadata !== []) {
            $env['WHATNOT_ANALYTICS_TARGET_META'] = json_encode($targetMetadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($channelUsername) $env['WHATNOT_CHANNEL_NAME'] = $channelUsername;

        // Large channels can require more than 30 minutes just to traverse the
        // virtualized Past-show list before analytics collection begins. Scale the
        // process timeout to the requested target count, with a six-hour ceiling.
        $targetCount = max(1, count($targetLiveIds));
        $timeoutSeconds = max(3600, min(21600, 1800 + ($targetCount * 45)));
        $process = $this->makeProcess($env, timeout: $timeoutSeconds);
        $this->withBrowserLock(function () use ($process, $onProgress) {
            $onProgress ? $this->streamProcess($process, $onProgress) : $process->run();
        }, waitSeconds: $timeoutSeconds);

        $stderr = trim($process->getErrorOutput());
        $stdout = trim($process->getOutput());
        if ($stderr) {
            Log::channel('stack')->warning('Whatnot historical analytics stderr', [
                'output' => $stderr,
                'channel' => $channelUsername,
            ]);
        }
        $this->throwForExitCode((int) $process->getExitCode(), $stderr, $process->getCommandLine());
        if (! $process->isSuccessful()) {
            throw new \RuntimeException('Historical analytics scraper failed: '.($stderr ?: "Scraper exited with code {$process->getExitCode()}"));
        }
        if ($stdout === '') return [];

        $data = json_decode($stdout, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('Historical analytics scraper returned invalid JSON: '.json_last_error_msg());
        }

        return is_array($data) ? $data : [];
    }

    public function fetchSellerShowUrls(bool $debug = false, ?string $channelUsername = null, int $limit = 500): array
    {
        $env = $this->baseEnv($debug);
        $env['WHATNOT_MODE'] = 'seller-shows';
        $env['WHATNOT_LIMIT'] = (string) max(1, min(500, $limit));
        if ($channelUsername) $env['WHATNOT_CHANNEL_NAME'] = $channelUsername;
        $timeout = 1200;
        $process = $this->makeProcess($env, timeout: $timeout);
        $this->withBrowserLock(fn () => $process->run(), waitSeconds: $timeout);
        $stderr = trim($process->getErrorOutput());
        $stdout = trim($process->getOutput());
        if ($stderr) Log::channel('stack')->warning('WhatnotScraper seller-shows stderr', ['output' => $stderr, 'channel' => $channelUsername]);
        $this->throwForExitCode((int)$process->getExitCode(), $stderr, $process->getCommandLine());
        if (!$process->isSuccessful()) throw new \RuntimeException('Seller-shows scraper failed: ' . ($stderr ?: "exit code {$process->getExitCode()}"));
        $data=json_decode($stdout,true); return is_array($data)?$data:[];
    }

    public function importDetailUrls(bool $debug = false): array
    {
        $rows=$this->fetchSellerShowUrls($debug); $updated=0; $unmatched=0;
        foreach($rows as $row){
            if(empty($row['detail_url'])) continue;
            $title=isset($row['title'])?trim($row['title']):null; $date=$row['show_date']??null;
            $query=Show::query()->whereNull('detail_url');
            if($title&&$date){$query->where(function($q)use($title,$date){$q->where(fn($q2)=>$q2->where('title',$title)->whereDate('show_date',$date))->orWhere(fn($q2)=>$q2->whereDate('show_date',$date));});}
            elseif($date)$query->whereDate('show_date',$date); elseif($title)$query->where('title',$title); else{$unmatched++;continue;}
            $show=$query->orderByRaw($title?'title = ? DESC':'id DESC',$title?[$title]:[])->first();
            if($show){$show->update(['detail_url'=>$row['detail_url']]);$updated++;Log::info('WhatnotScraper: backfilled detail_url',['show_id'=>$show->id,'url'=>$row['detail_url']]);}else$unmatched++;
        }
        return compact('updated','unmatched');
    }

    public function fetchShowOrders(string $showUrl, bool $debug = false): array
    {
        $env=$this->baseEnv($debug);$env['WHATNOT_MODE']='show-orders';$env['WHATNOT_SHOW_URL']=$showUrl;
        $timeout=1200;
        $process=$this->makeProcess($env, timeout:$timeout);
        $this->withBrowserLock(fn()=>$process->run(), waitSeconds:$timeout);
        $stderr=trim($process->getErrorOutput());$stdout=trim($process->getOutput());
        if($stderr)Log::channel('stack')->warning('WhatnotScraper show-orders stderr',['output'=>$stderr]);
        $this->throwForExitCode((int)$process->getExitCode(),$stderr,$process->getCommandLine());
        if(!$process->isSuccessful())throw new \RuntimeException('Order scraper failed: '.($stderr?:"Scraper exited with code {$process->getExitCode()}"));
        if(empty($stdout))return[];$data=json_decode($stdout,true);
        if(json_last_error()!==JSON_ERROR_NONE)throw new \RuntimeException('Order scraper returned invalid JSON: '.json_last_error_msg());
        return is_array($data)?$data:[];
    }

    public function importShowOrders(Show $show,bool $debug=false,?callable $onProgress=null):array
    {
        $liveId=$this->extractLiveIdFromUrl($show->detail_url);if(!$liveId)throw new \RuntimeException("Show #{$show->id} has no livestream id — run `php artisan whatnot:import` first to capture the Whatnot show URL.");
        $show->loadMissing('channel');$ordersByShow=$this->fetchOrdersForShows([['live_id'=>$liveId,'show_key'=>$show->id]],$show->channel?->whatnot_username,$debug,$onProgress);
        return $this->persistShowOrders($show,$ordersByShow[$show->id]??[]);
    }

    public function persistShowOrders(Show $show,array $rows):array
    {
        // A lost Seller Hub show filter can return the whole channel's orders.
        // Leave existing rows untouched when the result is implausibly large.
        if ((int) $show->units_sold > 0 && count($rows) > ((int) $show->units_sold * 2 + 100)) {
            Log::warning('Whatnot order import rejected: result exceeds show count', ['show_id' => $show->id, 'expected_units' => $show->units_sold, 'rows' => count($rows)]);
            throw new \RuntimeException("Order import stopped for show #{$show->id}: the scraped count exceeds the expected show count. Verify the Seller Hub show filter before retrying.");
        }
        $created=0;$skipped=0;$updated=0;$defaultLocationId=$show->defaultInventoryLocation()?->id;
        $existingByOrderId=WhatnotShowOrder::where('show_id',$show->id)->whereNotNull('whatnot_order_id')->get()->keyBy('whatnot_order_id');
        $existingFallbackKeys=WhatnotShowOrder::where('show_id',$show->id)->whereNull('whatnot_order_id')->get(['buyer_username','item_name','lot_number'])->map(fn($r)=>"{$r->buyer_username}|{$r->item_name}|{$r->lot_number}")->flip()->toArray();
        foreach($rows as $row){$orderId=$row['order_id']??null;
            // A Whatnot order ID must not silently spread across unrelated shows.
            // Preserve existing historical rows for a separate, evidence-based repair.
            if ($orderId && WhatnotShowOrder::query()
                ->where('whatnot_order_id', $orderId)
                ->where('show_id', '<>', $show->id)
                ->exists()) {
                Log::warning('Whatnot order import quarantined: order already belongs to another show', [
                    'order_id' => $orderId, 'incoming_show_id' => $show->id,
                ]);
                $skipped++;
                continue;
            }
            if($orderId&&$existingByOrderId->has($orderId)){
                $existing = $existingByOrderId->get($orderId);
                $changed = $this->mergeShipmentFields($existing, $row);
                if (VerifiedOrderSource::matches($row, (string) $orderId, (string) $show->whatnot_show_id)) {
                    $raw = $existing->raw_data ?? [];
                    if (($raw['_source_evidence'] ?? null) !== $row['_source_evidence']) {
                        $raw['_source_evidence'] = $row['_source_evidence'];
                        $existing->raw_data = $raw;
                        $existing->save();
                        $changed = true;
                    }
                }
                if($changed)$updated++;else$skipped++;
                continue;
            }if(empty($row['buyer'])&&empty($row['item_name'])){$skipped++;continue;}if(!$orderId){$key=($row['buyer']??'').'|'.($row['item_name']??'').'|'.($row['lot_number']??'');if(isset($existingFallbackKeys[$key])){$skipped++;continue;}$existingFallbackKeys[$key]=true;}
            WhatnotShowOrder::create(['show_id'=>$show->id,'whatnot_order_id'=>$orderId,'whatnot_show_url'=>$show->detail_url,'inventory_location_id'=>$defaultLocationId,'buyer_username'=>$row['buyer']??null,'lot_number'=>$row['lot_number']??null,'item_name'=>$row['item_name']??null,'quantity'=>$row['quantity']??1,'unit_price'=>$row['unit_price']??null,'total_price'=>$row['total_price']??null,'status'=>$row['status']??'completed','show_date'=>$show->show_date,'raw_data'=>$row]);$created++;}
        Log::info('WhatnotScraper persistShowOrders complete',['show_id'=>$show->id,'created'=>$created,'updated'=>$updated,'skipped'=>$skipped]);return compact('created','skipped','updated');
    }

    public function persistShipments(Show $show,array $rows):array
    {
        $created=0;$updated=0;$skipped=0;$existingByTracking=Shipment::where('show_id',$show->id)->whereNotNull('tracking_number')->get()->keyBy('tracking_number');
        foreach($rows as $row){$trackingNumber=$row['tracking_number']??null;if(!$trackingNumber){$skipped++;continue;}if($existingByTracking->has($trackingNumber)){$shipment=$existingByTracking->get($trackingNumber);$updateData=array_filter(['buyer_username'=>$row['buyer']??null,'item_count'=>$row['quantity']??null,'shipping_cost'=>$row['total_price']??null,'weight_oz'=>$row['weight_oz']??null,'dimensions_json'=>$this->parseDimensions($row),'status'=>$row['shipping_status_scraped']??null,'carrier'=>$row['shipping_carrier']??null,'insurance_added'=>$this->detectInsuranceAdded($row),'signature_required'=>$this->detectSignatureRequired($row),'raw_payload'=>$row],fn($v)=>$v!==null&&$v!=='');if(!empty($updateData)){$shipment->update($updateData);$updated++;}continue;}Shipment::create(['show_id'=>$show->id,'whatnot_order_id'=>$row['order_id']??null,'buyer_username'=>$row['buyer']??null,'created_at_whatnot'=>$show->show_date,'item_count'=>$row['quantity']??null,'shipping_cost'=>$row['total_price']??null,'weight_oz'=>$row['weight_oz']??null,'dimensions_json'=>$this->parseDimensions($row),'status'=>$row['shipping_status_scraped']??null,'carrier'=>$row['shipping_carrier']??null,'tracking_number'=>$trackingNumber,'insurance_added'=>$this->detectInsuranceAdded($row),'signature_required'=>$this->detectSignatureRequired($row),'raw_payload'=>$row]);$created++;}
        Log::info('WhatnotScraper persistShipments complete',['show_id'=>$show->id,'created'=>$created,'updated'=>$updated,'skipped'=>$skipped]);return compact('created','updated','skipped');
    }

    private function parseDimensions(array $row):?array{$dims=array_filter(['length_in'=>$row['box_length_in']??null,'width_in'=>$row['box_width_in']??null,'height_in'=>$row['box_height_in']??null],fn($v)=>$v!==null);return !empty($dims)?$dims:null;}
    private function detectInsuranceAdded(array $row):bool{$text=($row['raw_text']??'').' '.implode(' ',$row);return(bool)preg_match('/insurance\s+added/i',$text);}
    private function detectSignatureRequired(array $row):bool{$text=($row['raw_text']??'').' '.implode(' ',$row);return(bool)preg_match('/signature\s+required/i',$text);}

    private function mergeShipmentFields(WhatnotShowOrder $order,array $row):bool
    {
        $fields=array_filter(['shipment_weight_oz'=>$row['weight_oz']??null,'box_length_in'=>$row['box_length_in']??null,'box_width_in'=>$row['box_width_in']??null,'box_height_in'=>$row['box_height_in']??null,'shipping_carrier'=>$row['shipping_carrier']??null,'shipping_service'=>$row['shipping_service']??null,'shipping_status'=>$row['shipping_status_scraped']??null],fn($v)=>$v!==null&&$v!=='');if(empty($fields))return false;
        if(isset($fields['shipping_status'])){$rank=array_flip(array_keys(WhatnotShowOrder::shippingStatusLabels()));$incomingRank=$rank[$fields['shipping_status']]??0;$currentRank=$order->shipping_status?($rank[$order->shipping_status]??0):-1;if($incomingRank<$currentRank)unset($fields['shipping_status']);}
        if(empty($fields))return false;$fields['shipment_synced_at']=now();$order->update($fields);return true;
    }

    public function refreshShipmentsForShows(\Illuminate\Support\Collection $shows,?string $channelUsername=null,bool $debug=false):array
    {
        $sources=[];$byKey=[];foreach($shows as$show){$liveId=$this->extractLiveIdFromUrl($show->detail_url);if(!$liveId)continue;$sources[]=['live_id'=>$liveId,'show_key'=>$show->id];$byKey[$show->id]=$show;}$skippedShows=$shows->count()-count($sources);if(empty($sources))return['updated'=>0,'skipped_shows'=>$skippedShows];
        try{$shipmentsByShow=$this->fetchShipmentsForShows($sources,$channelUsername,$debug);}catch(\Throwable$e){$message=$e->getMessage();if(str_contains($message,'CHANNEL_SWITCH_')||str_contains($message,'CHANNEL_CONTEXT_MISMATCH')||str_contains($message,'CHANNEL_SWITCH_FAILED'))throw$e;Log::error('WhatnotScraper: shipments refresh failed — '.$message);return['updated'=>0,'skipped_shows'=>$shows->count()];}
        $updated=0;foreach($shipmentsByShow as$showKey=>$rows){$show=$byKey[$showKey]??null;if(!$show||empty($rows))continue;$orderRes=$this->persistShowOrders($show,$rows);$updated+=$orderRes['updated']??0;$shipmentRes=$this->persistShipments($show,$rows);$updated+=$shipmentRes['created']??0;}return['updated'=>$updated,'skipped_shows'=>$skippedShows];
    }

    public function fetchOrdersForShows(array $sources,?string $channelUsername=null,bool $debug=false,?callable $onProgress=null,bool $probe=false):array{return $this->runBatchScrape('orders-batch',$sources,$channelUsername,$debug,$onProgress,$probe);}
    public function fetchShipmentsForShows(array $sources,?string $channelUsername=null,bool $debug=false,?callable $onProgress=null):array{return $this->runBatchScrape('shipments-batch',$sources,$channelUsername,$debug,$onProgress);}
    public function fetchShipmentsFromLivePage(?string $channelUsername=null,bool $debug=false,?callable $onProgress=null):array{return $this->runSimpleScrape('shipments-live',$channelUsername,$debug,$onProgress);}

    private function runBatchScrape(string $mode,array $sources,?string $channelUsername,bool $debug,?callable $onProgress=null,bool $probe=false):array
    {
        if(empty($sources))return[];$srcFile=tempnam(sys_get_temp_dir(),'wn-'.$mode.'-').'.json';file_put_contents($srcFile,json_encode(array_values($sources)));$env=$this->baseEnv($debug);$env['WHATNOT_MODE']=$mode;$env['WHATNOT_ORDER_SOURCES_FILE']=$srcFile;if($probe && $mode==='orders-batch')$env['WHATNOT_ORDER_PROBE_MAX_PAGES']='2';if($channelUsername)$env['WHATNOT_CHANNEL_NAME']=$channelUsername;
        $timeout=max(1200,300+count($sources)*30);
        try{$process=$this->makeProcess($env,timeout:$timeout);$this->withBrowserLock(function()use($process,$onProgress){$onProgress?$this->streamProcess($process,$onProgress):$process->run();},waitSeconds:$timeout);$stderr=trim($process->getErrorOutput());$stdout=trim($process->getOutput());if($stderr){Log::channel('stack')->warning("WhatnotScraper {$mode} stderr",['output'=>$stderr]);if($debug)fwrite(STDERR,$stderr."\n");}$this->throwForExitCode((int)$process->getExitCode(),$stderr,$process->getCommandLine());if(!$process->isSuccessful())throw new \RuntimeException("Whatnot {$mode} scraper failed: ".($stderr?:"Scraper exited with code {$process->getExitCode()}"));if(empty($stdout))return[];$data=json_decode($stdout,true);if(json_last_error()!==JSON_ERROR_NONE||!is_array($data))throw new \RuntimeException("Whatnot {$mode} scraper returned invalid JSON: ".json_last_error_msg());$map=[];foreach($data as$entry){$key=$entry['show_key']??null;if($key===null)continue;$map[$key]=$entry['orders']??[];}return$map;}finally{@unlink($srcFile);}
    }

    private function runSimpleScrape(string $mode,?string $channelUsername,bool $debug,?callable $onProgress=null):array
    {
        $env=$this->baseEnv($debug);$env['WHATNOT_MODE']=$mode;if($channelUsername)$env['WHATNOT_CHANNEL_NAME']=$channelUsername;$timeout=3600;$process=$this->makeProcess($env,timeout:$timeout);$this->withBrowserLock(function()use($process,$onProgress){$onProgress?$this->streamProcess($process,$onProgress):$process->run();},waitSeconds:$timeout);$stderr=trim($process->getErrorOutput());$stdout=trim($process->getOutput());if($stderr){Log::channel('stack')->warning("WhatnotScraper {$mode} stderr",['output'=>$stderr]);if($debug)fwrite(STDERR,$stderr."\n");}$this->throwForExitCode((int)$process->getExitCode(),$stderr,$process->getCommandLine());if(!$process->isSuccessful())throw new \RuntimeException("Whatnot {$mode} scraper failed: ".($stderr?:"Scraper exited with code {$process->getExitCode()}"));if(empty($stdout))return[];$data=json_decode($stdout,true);if(json_last_error()!==JSON_ERROR_NONE||!is_array($data))throw new \RuntimeException("Whatnot {$mode} scraper returned invalid JSON: ".json_last_error_msg());$map=[];foreach($data as$entry){$key=$entry['live_id']??null;if($key!==null)$map[$key]=$entry['orders']??[];}return$map;
    }

    public function fetchLedger(string $from,string $to,?string $channelUsername=null,bool $debug=false):array
    {
        $env=$this->baseEnv($debug);$env['WHATNOT_MODE']='ledger';$env['WHATNOT_LEDGER_FROM']=$from;$env['WHATNOT_LEDGER_TO']=$to;if($channelUsername)$env['WHATNOT_CHANNEL_NAME']=$channelUsername;$process=$this->makeProcess($env,timeout:900);$this->withBrowserLock(fn()=>$process->run());$stderr=trim($process->getErrorOutput());$stdout=trim($process->getOutput());if($stderr){Log::channel('stack')->warning('WhatnotScraper ledger stderr',['output'=>$stderr]);if($debug)fwrite(STDERR,$stderr."\n");}$this->throwForExitCode((int)$process->getExitCode(),$stderr,$process->getCommandLine());if(!$process->isSuccessful())throw new \RuntimeException('Whatnot ledger scraper failed: '.($stderr?:"Scraper exited with code {$process->getExitCode()}"));if(empty($stdout))return[];$data=json_decode($stdout,true);if(json_last_error()!==JSON_ERROR_NONE||!is_array($data))throw new \RuntimeException('Whatnot ledger scraper returned invalid JSON: '.json_last_error_msg());return$data;
    }

    public function importLedger(?WhatnotChannel $channel,string $from,string $to,bool $debug=false):array
    {
        $cursor=Carbon::parse($from)->startOfDay();$end=Carbon::parse($to)->startOfDay();$created=0;$skipped=0;$windows=0;while($cursor->lte($end)){$wEnd=(clone$cursor)->addDays(30);if($wEnd->gt($end))$wEnd=clone$end;$windows++;$rows=$this->fetchLedger($cursor->toDateString(),$wEnd->toDateString(),$channel?->whatnot_username,$debug);foreach($rows as$row){if($this->persistLedgerRow($channel,$row))$created++;else$skipped++;}$cursor=(clone$wEnd)->addDay();}Log::info('WhatnotScraper importLedger complete',['channel'=>$channel?->name,'from'=>$from,'to'=>$to,'created'=>$created,'skipped'=>$skipped,'windows'=>$windows]);return compact('created','skipped','windows');
    }

    private function persistLedgerRow(?WhatnotChannel $channel,array $row):bool
    {
        // API financial ledger owns transactions completed on/after the
        // configured cutover date. Keep historical scraper imports intact.
        $cutover = config('services.whatnot_seller.ledger_start');
        if (is_string($cutover) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $cutover)) {
            $completedRaw = $row['completed_date'] ?? $row['created_date'] ?? null;
            $completed = $this->parseWnDateTime(is_string($completedRaw) ? $completedRaw : null);
            // Unknown dates cannot be safely assigned to either source.
            if ($completed === null || Carbon::parse($completed)->gte(Carbon::parse($cutover)->startOfDay())) {
                return false;
            }
        }
        $amountRaw=$row['amount']??null;$amount=($amountRaw!==null&&$amountRaw!=='')?(float)str_replace(['$',',',' '],'',$amountRaw):null;$dedup=md5(implode('|',[$channel?->id??'',$row['order_id']??'',$row['listing_id']??'',$row['created_date']??'',$amountRaw??'',$row['transaction_type']??'']));if(WhatnotLedgerEntry::where('dedup_key',$dedup)->exists())return false;WhatnotLedgerEntry::create(['whatnot_channel_id'=>$channel?->id,'created_date'=>$this->parseWnDateTime($row['created_date']??null),'completed_date'=>$this->parseWnDateTime($row['completed_date']??null),'amount'=>$amount,'listing_id'=>$row['listing_id']??null,'whatnot_order_id'=>$row['order_id']??null,'order_hash'=>$row['order_hash']??null,'message'=>$row['message']??null,'status'=>$row['status']??null,'transaction_type'=>$row['transaction_type']??null,'dedup_key'=>$dedup,'raw_data'=>$row]);return true;
    }
    private function parseWnDateTime(?string $s):?string{if(!$s)return null;try{return Carbon::parse($s)->toDateTimeString();}catch(\Throwable){return null;}}

    protected function makeProcess(array $env,int $timeout=180):Process
    {
        if ($deadline = config('vortex.whatnot.runtime_deadline')) {
            $remaining = (int) floor((float) $deadline - microtime(true));
            if ($remaining < 1) {
                throw new \RuntimeException('Overnight window ended; remaining work resumes next night.');
            }
            $timeout = min($timeout, $remaining);
        }
        if(!isset($env['PLAYWRIGHT_BROWSERS_PATH'])){$pwPath=config('vortex.whatnot.playwright_browsers_path');$env['PLAYWRIGHT_BROWSERS_PATH']=$pwPath?:'/opt/pw-browsers';}
        if(!isset($env['PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH'])){$explicit=config('vortex.whatnot.playwright_chromium_executable');if($explicit)$env['PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH']=$explicit;else{$marker=storage_path('chromium-path.txt');if(file_exists($marker)){$markerPath=trim(file_get_contents($marker));if($markerPath&&file_exists($markerPath))$env['PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH']=$markerPath;}}}
        if(!isset($env['WHATNOT_PROXY'])&&$proxy=config('vortex.whatnot.proxy'))$env['WHATNOT_PROXY']=$proxy;if(!isset($env['WHATNOT_HEADLESS'])&&($headless=config('vortex.whatnot.headless'))!==null)$env['WHATNOT_HEADLESS']=$headless?'true':'false';$env['WHATNOT_BROWSER_BACKEND']=(string)config('vortex.whatnot.browser_backend','local');$env['STEEL_BASE_URL']=(string)config('vortex.whatnot.steel_base_url','http://127.0.0.1:3000');$process=new Process($this->commandLine($env),null,$env);$process->setTimeout($timeout);return$process;
    }

    private function commandLine(array $env):array
    {
        $command=[$this->nodeBin,$this->scriptPath];$headed=($env['WHATNOT_HEADLESS']??'true')==='false';$display=$env['DISPLAY']??getenv('DISPLAY');$hasDisplay=$display!==false&&$display!=='';if(!$headed||$hasDisplay)return$command;$wrapper=base_path('scripts/with-xvfb.sh');if(!is_readable($wrapper))return$command;return['/bin/sh',$wrapper,...$command];
    }

    private function streamProcess(Process $process,callable $onProgress):void
    {
        $process->start();while($process->isRunning()){$process->checkTimeout();if($err=$process->getIncrementalErrorOutput())foreach(explode("\n",trim($err))as$line)if($line!=='')$onProgress($line);usleep(200_000);}if($err=$process->getIncrementalErrorOutput())foreach(explode("\n",trim($err))as$line)if($line!=='')$onProgress($line);
    }

    protected function withBrowserLock(callable $fn, ?int $waitSeconds = null)
    {
        $configuredWait = max(1, (int) config('vortex.whatnot.browser_lock_wait', 1200));
        $waitSeconds = $waitSeconds === null ? $configuredWait : min($waitSeconds, $configuredWait);
        $lock = \App\Support\WhatnotBrowserLock::make();
        if (!$lock->get()) {
            if ((bool) config('vortex.whatnot.browser_lock_fail_fast', false)) {
                throw new \RuntimeException('Shared Whatnot browser is already active; scheduled run will not wait or pile up.');
            }
            self::announceLockWait();
            // Monotonic time cannot be frozen by a business-date calculation
            // or moved backwards by a clock correction while a worker waits.
            $deadline = hrtime(true) + max(0, $waitSeconds) * 1_000_000_000;
            do {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('Timed out waiting for the shared Whatnot browser lock. Inspect the owner with php artisan whatnot:unlock before retrying.');
                }
                usleep(100_000);
            } while (!$lock->get());
        }
        try {
            return $fn();
        } finally {
            $lock->release();
        }
    }

    public static function announceLockWait():void
    {
        $holder=\App\Support\WhatnotBrowserLock::holder();$message=match(true){$holder===null=>'The browser lock looks free but could not be taken — another job took it in the same instant. Waiting.',$holder['host']!==gethostname()=>"The browser lock is held by PID {$holder['pid']} on {$holder['host']}.",$holder['alive']=>"Waiting for the shared browser lock — PID {$holder['pid']} is still scraping. This one will start when that finishes.",default=>"The browser lock holder PID {$holder['pid']} is stale; automatic recovery will run on the next acquisition."};Log::channel('stack')->warning('WhatnotScraper '.$message);if(PHP_SAPI==='cli'&&defined('STDERR'))fwrite(STDERR,"\n  ".$message."\n\n");
    }

    private function parseScrapedTimestamp(mixed $raw):Carbon{return \App\Support\BusinessTime::fromWhatnot($raw);}

    public function seedLiveIdFor(?WhatnotChannel $channel):?string
    {
        $uuid='/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i';

        // A live_id the last walk actively confirmed missing from Past,
        // Current AND Upcoming (not just "failed to import for some other
        // reason") can never become findable again by trying it a second
        // time — it is always the newest show/log entry on the next run too,
        // so nothing ever moves past it without this exclusion. A failure
        // for any other reason still names a real show worth reseeding from,
        // same as before.
        $avoidLiveIds=ShowIngestionLog::query()->where('source','whatnot')->where('status','failed')->where('error_message','Scraped row had no title or show_date — could not identify the show.')->when($channel,fn($q)=>$q->where('whatnot_channel_id',$channel->id))->latest('id')->limit(20)->pluck('raw_payload')->map(fn($payload)=>is_array($payload)?($payload['whatnot_live_id']??null):null)->filter()->all();

        $fromShows=Show::query()->when($channel,fn($q)=>$q->where('whatnot_channel_id',$channel->id))->whereNotNull('detail_url')->orderByDesc('show_date')->limit(20)->pluck('detail_url');foreach($fromShows as$url)if(preg_match($uuid,(string)$url,$m)&&!in_array($m[1],$avoidLiveIds,true))return$m[1];$onlyChannel=WhatnotChannel::count()===1;$fromLogs=ShowIngestionLog::query()->where('source','whatnot')->whereNotNull('raw_payload')->latest('id')->limit(50)->pluck('raw_payload');foreach($fromLogs as$payload){if(!is_array($payload))continue;$stamped=$payload['_channel_id']??null;$belongsHere=$stamped!==null?((int)$stamped===(int)$channel?->id):($onlyChannel||$channel===null);if($belongsHere&&preg_match($uuid,(string)($payload['detail_url']??''),$m)&&!in_array($m[1],$avoidLiveIds,true))return$m[1];}return null;
    }

    /** Import only active channels that the owner has included in imports. */
    public function importAllEnabledChannels(int $limit = 50, bool $debug = false, bool $withOrders = true, ?callable $onProgress = null): array
    {
        $totals = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'channels' => 0];
        foreach (WhatnotChannel::query()->where('status', 'active')->where('include_in_import', true)->orderBy('id')->get() as $channel) {
            $totals['channels']++;
            try {
                $result = $this->importShows($channel, $limit, $debug, $withOrders, $onProgress);
                foreach (['created', 'updated', 'skipped'] as $key) {
                    $totals[$key] += (int) ($result[$key] ?? 0);
                }
            } catch (\Throwable $e) {
                $message = "{$channel->name}: {$e->getMessage()}";
                $totals['errors'][] = $message;
                Log::error('Whatnot channel import failed', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
                if ($onProgress) $onProgress($message);
            }
        }
        return $totals;
    }

    public function importShows(?WhatnotChannel $channel=null,int $limit=50,bool $debug=false,bool $withOrders=true,?callable $onProgress=null,?string $seedLiveId=null):array
    {
        if($onProgress)$onProgress("Loading recent Seller Hub Past shows and their See Analytics links");try{$rows=$this->fetchShows($limit,$debug,$channel?->whatnot_username,$onProgress);}catch(\Throwable$e){ShowIngestionLog::create(['whatnot_channel_id'=>$channel?->id,'source'=>'whatnot','status'=>'failed','error_message'=>$e->getMessage(),'raw_payload'=>['channel'=>$channel?->name,'limit'=>$limit]]);throw$e;}$created=0;$updated=0;$skipped=0;if($onProgress)$onProgress(sprintf('Fetched %d show(s) from Whatnot — importing…',count($rows)));$orderTargets=[];
        foreach($rows as$row){$row['_channel_id']=$channel?->id;if(empty($row['title'])&&empty($row['show_date'])){$skipped++;ShowIngestionLog::create(['whatnot_channel_id'=>$channel?->id,'source'=>'whatnot','status'=>'failed','error_message'=>'Scraped row had no title or show_date — could not identify the show.','raw_payload'=>$row]);if($onProgress)$onProgress('Skipped: row had no title or show date');continue;}$lookupTitle=$row['title']?trim($row['title']):null;$lookupDate=$row['show_date']??null;if(!$lookupDate&&filled($row['show_date_raw']??null))try{$parsed=$this->parseScrapedTimestamp($row['show_date_raw']);$lookupDate=$parsed->toDateString();$row['show_date']=$lookupDate;$row['start_time']??=$parsed->format('H:i:s');}catch(\Throwable){}if(!$lookupTitle&&!$lookupDate){$skipped++;continue;}$urlLiveId=$this->extractLiveIdFromUrl($row['detail_url']??null);$rowLiveId=$row['whatnot_live_id']??$urlLiveId;
            if ($rowLiveId && $urlLiveId && strcasecmp($rowLiveId, $urlLiveId) !== 0) {
                $skipped++;
                ShowIngestionLog::create(['whatnot_channel_id'=>$channel?->id,'source'=>'whatnot','status'=>'failed','error_message'=>'Conflicting Whatnot live ID and detail URL; row not imported.','raw_payload'=>$row]);
                continue;
            }
            $existing=$this->findImportedShow($channel,$rowLiveId,$lookupTitle,$lookupDate);$payload=array_filter(['whatnot_channel_id'=>$channel?->id,'title'=>$lookupTitle,'show_date'=>$lookupDate,'start_time'=>$row['start_time']??null,'end_time'=>$row['end_time']??null,'show_duration'=>$row['show_duration']??null,'gross_revenue'=>$row['gross_revenue']??null,'whatnot_net'=>$row['whatnot_net']??null,'tips'=>$row['tips']??null,'units_sold'=>$row['units_sold']??null,'detail_url'=>$row['detail_url']??null,'completed_earnings'=>$row['completed_earnings']??null,'avg_order_value'=>$row['avg_order_value']??null,'giveaway_spend'=>$row['giveaway_spend']??null,'giveaways_count'=>$row['giveaways_count']??null,'buyers_count'=>$row['buyers_count']??null,'first_time_buyers'=>$row['first_time_buyers']??null,'returning_buyers'=>$row['returning_buyers']??null,'shares_count'=>$row['shares_count']??null,'max_concurrent_viewers'=>$row['max_concurrent_viewers']??null,'total_views'=>$row['total_views']??null,'avg_order_rating'=>$row['avg_order_rating']??null,'import_source'=>'auto_whatnot','whatnot_show_id'=>$rowLiveId&&!Show::where('whatnot_show_id',$rowLiveId)->exists()?strtolower($rowLiveId):null],fn($v)=>$v!==null);
            if($existing){$updateFields=array_intersect_key($payload,array_flip(['whatnot_show_id','gross_revenue','whatnot_net','tips','units_sold','show_duration','detail_url','start_time','end_time','completed_earnings','avg_order_value','giveaway_spend','giveaways_count','buyers_count','first_time_buyers','returning_buyers','shares_count','max_concurrent_viewers','total_views','avg_order_rating']));$updateFields=array_filter($updateFields,function($value,$field)use($existing){$current=$existing->{$field};if(is_numeric($current)&&is_numeric($value))return abs((float)$current-(float)$value)>0.0001;return (string)($current??'')!==(string)($value??'');},ARRAY_FILTER_USE_BOTH);if(\Illuminate\Support\Facades\Schema::hasColumn('shows','tips_verified_at')&&$existing->tips_verified_at)unset($updateFields['tips']);if($channel&&$existing->whatnot_channel_id&&(int)$existing->whatnot_channel_id!==(int)$channel->id)$updateFields['channel_attribution_suspect']=true;if(in_array($existing->status,['pending_approval','reconciled','closed'],true)){$changes=[];foreach(['gross_revenue','whatnot_net','tips','units_sold']as$field){if(!array_key_exists($field,$updateFields))continue;$old=(float)$existing->{$field};$new=(float)$updateFields[$field];if(abs($old-$new)>0.01)$changes[]="{$field}: {$old} → {$new}";}if(!empty($changes)){$updateFields['financials_revised_after_lock']=true;$updateFields['revision_notes']=trim(($existing->revision_notes?$existing->revision_notes."\n":'').now()->format('M j, Y g:ia').' — '.implode('; ',$changes));}}if(!empty($updateFields)){$existing->trackChanges($updateFields,'whatnot_import');$existing->update($updateFields);$updated++;ShowIngestionLog::create(['show_id'=>$existing->id,'whatnot_channel_id'=>$channel?->id??$existing->whatnot_channel_id,'source'=>'whatnot','status'=>'success','raw_payload'=>$row]);if($onProgress)$onProgress("Updated: \"{$existing->title}\" ({$lookupDate}) — ".implode(', ',array_keys($updateFields)));}else{$skipped++;if($onProgress)$onProgress("Unchanged: \"{$existing->title}\" ({$lookupDate}) — already up to date");}$showModel=$existing;if($showModel->streamers()->count()===0)$showModel->detectStreamers();}
            else{if(!$lookupDate){$skipped++;continue;}$status=($payload['units_sold']??0)>0?'mapping':'draft';
                // Another channel has a show with this title that day: keep both, but send this one to Review show channels in case it is the same stream.
                $twin=$channel&&$lookupTitle?Show::query()->where('title',$lookupTitle)->whereDate('show_date',$lookupDate)->whereNotNull('whatnot_channel_id')->where('whatnot_channel_id','!=',$channel->id)->exists():false;
                $show=Show::create(array_merge($payload,['status'=>$status,'created_by'=>auth()->id()],$twin?['channel_attribution_suspect'=>true]:[]));$show->detectStreamers();$created++;$showModel=$show;ShowIngestionLog::create(['show_id'=>$show->id,'whatnot_channel_id'=>$show->whatnot_channel_id??$channel?->id,'source'=>'whatnot','status'=>'success','raw_payload'=>$row]);if($onProgress)$onProgress("Created: \"{$show->title}\" ({$lookupDate})");}if($onProgress){$names=$showModel->streamers()->pluck('name')->implode(', ');if($names!=='')$onProgress("matched streamer: {$names}");}$this->ensureStreamerLogEntry($showModel);$liveId=$row['whatnot_live_id']??$this->extractLiveIdFromUrl($row['detail_url']??null);if($withOrders&&$liveId)$orderTargets[]=['show'=>$showModel,'live_id'=>$liveId];}
        if($onProgress)$onProgress("Shows done: {$created} created, {$updated} updated, {$skipped} skipped.");$ordersCreated=0;$shipmentsCreated=0;if($withOrders&&!empty($orderTargets)){if($onProgress)$onProgress(sprintf('Scraping orders for %d show(s)…',count($orderTargets)));$ordersCreated=$this->importOrdersForTargets($orderTargets,$channel?->whatnot_username,$debug,$onProgress);if($onProgress)$onProgress("Orders done: {$ordersCreated} order(s) created.");if($onProgress)$onProgress(sprintf('Scraping shipments for %d show(s)…',count($orderTargets)));$showsWithOrders=collect($orderTargets)->pluck('show')->unique('id');$shipmentResults=$this->refreshShipmentsForShows($showsWithOrders,$channel?->whatnot_username,$debug);$shipmentsCreated=$shipmentResults['updated']??0;if($onProgress)$onProgress("Shipments done: {$shipmentsCreated} shipment(s) imported.");}Log::info('WhatnotScraper import complete',['channel'=>$channel?->name,'created'=>$created,'updated'=>$updated,'skipped'=>$skipped,'orders_created'=>$ordersCreated,'shipments_created'=>$shipmentsCreated]);return compact('created','updated','skipped','ordersCreated','shipmentsCreated');
    }

    /**
     * The saved show a scraped row is, if there is one.
     *
     * Whatnot's live id is the same show whichever channel saw it. Without
     * one, a title and date only match on the channel being imported: two
     * channels often run shows with the same title on the same day, and
     * matching across channels folded one channel's show into the other's
     * (Vortex Shop shows ending up under Vortex Breaks). A date alone only
     * matches when exactly one show that day fits, and a match that already
     * carries a different live id is a different show.
     */
    private function findImportedShow(?WhatnotChannel $channel,?string $liveId,?string $title,?string $date):?Show
    {
        $liveId=$liveId?strtolower($liveId):null;
        if ($liveId) {
            // The canonical ID wins globally. A saved detail URL is not
            // authoritative when a different ID is already assigned, and
            // manual shows (including staged proposals) are never implicitly
            // linked from a URL.
            $byId = Show::query()->where('whatnot_show_id', $liveId)->first();
            if ($byId) return $byId;
            $byUrl = Show::query()->where('import_source', 'auto_whatnot')
                ->whereNull('whatnot_show_id')->where('detail_url', 'like', '%'.$liveId.'%')
                ->get()->filter(fn (Show $show) => strcasecmp($this->extractLiveIdFromUrl($show->detail_url) ?? '', $liveId) === 0)->values();
            if ($byUrl->count() === 1) return $byUrl->first();
            if ($byUrl->count() > 1) return null;
        }
        $query=Show::query()->where('import_source','auto_whatnot')->when($channel,fn($q)=>$q->where(fn($q)=>$q->where('whatnot_channel_id',$channel->id)->orWhereNull('whatnot_channel_id')));
        if($title&&$date)$query->where('title',$title)->whereDate('show_date',$date);elseif($title)$query->where('title',$title);else$query->whereDate('show_date',$date);
        $candidates=$query->orderBy('id')->get()->filter(function(Show $show)use($liveId){$existingId=$show->whatnot_show_id?:$this->extractLiveIdFromUrl($show->detail_url);return!$liveId||!$existingId||strcasecmp($existingId,$liveId)===0;})->values();
        if((!$title||$liveId)&&$candidates->count()!==1)return null;
        return$candidates->first();
    }

    private function ensureStreamerLogEntry(Show $show):void{$show->loadMissing('streamers');$streamer=$show->primaryStreamer();if(!$streamer)return;StreamerLogEntry::firstOrCreate(['show_id'=>$show->id],['streamer_id'=>$streamer->id,'status'=>'pending','gross_revenue'=>$show->gross_revenue]);}
    private function extractLiveIdFromUrl(?string $url):?string{if(!$url)return null;return preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i',$url,$m)?$m[1]:null;}

    private function importOrdersForTargets(array $targets,?string $channelUsername,bool $debug,?callable $onProgress=null):int
    {
        $sources=[];$byKey=[];foreach($targets as$t){$show=$t['show']??null;$liveId=$t['live_id']??null;if(!$show||!$liveId)continue;$sources[]=['live_id'=>$liveId,'show_key'=>$show->id];$byKey[$show->id]=$show;}if(empty($sources))return 0;
        try{$ordersByShow=$this->fetchOrdersForShows($sources,$channelUsername,$debug,$onProgress);}catch(\Throwable$e){$message=$e->getMessage();if(str_contains($message,'CHANNEL_SWITCH_')||str_contains($message,'CHANNEL_CONTEXT_MISMATCH')||str_contains($message,'CHANNEL_SWITCH_FAILED'))throw$e;Log::error('WhatnotScraper: batched order scrape failed — '.$message);return 0;}
        $created=0;foreach($ordersByShow as$key=>$rows){$show=$byKey[$key]??null;if(!$show)continue;try{$result=$this->persistShowOrders($show,$rows);$created+=$result['created']??0;}catch(\RuntimeException $e){if(!str_starts_with($e->getMessage(),'Order import stopped for show #'))throw $e;if($onProgress)$onProgress($e->getMessage());}}return$created;
    }

    protected function throwForExitCode(int $exitCode,string $stderr,?string $commandLine=null):void
    {
        if($exitCode===0)return;
        if (str_contains($stderr, 'ORDER_SOURCE_FILTER_COLLISION')) {
            throw new \RuntimeException('ORDER_SOURCE_FILTER_COLLISION: Whatnot returned overlapping orders for different shows. The order source filter failed verification; no import payload was returned.');
        }
        $diagnostics=implode("\n",array_slice(array_values(array_filter(explode("\n",$stderr),fn($l)=>trim($l)!=='')),0,80));if($diagnostics==='')$diagnostics="The scraper exited {$exitCode} without diagnostics. Command: ".($commandLine??'(not recorded)');if($exitCode===self::EXIT_AUTH_REQUIRED)throw new \App\Exceptions\WhatnotBlockedException("Whatnot returned an authentication/challenge page.\n".$diagnostics);if($exitCode===self::EXIT_RATE_LIMITED)throw new \App\Exceptions\WhatnotBlockedException("Whatnot is rate limiting this account. Wait and retry.\n\n".$diagnostics);if($exitCode===self::EXIT_SELECTOR_MISS)throw new \RuntimeException("Whatnot scraper: page selectors didn't match.\n\n".$diagnostics);
    }

    private function baseEnv(bool $debug=false):array{$tz=(string)config('vortex.whatnot.timezone','America/Chicago');$env=['WHATNOT_DEBUG'=>$debug?'1':'0','WHATNOT_TIMEZONE'=>$tz,'TZ'=>$tz];$email=config('vortex.whatnot.email');$password=config('vortex.whatnot.password');if($email)$env['WHATNOT_EMAIL']=$email;if($password)$env['WHATNOT_PASSWORD']=$password;if(($cookiesFile=getenv('WHATNOT_COOKIES_FILE'))!==false&&$cookiesFile!=='')$env['WHATNOT_COOKIES_FILE']=$cookiesFile;return$env;}
    private function resolveCredentials():array{$email=config('vortex.whatnot.email');$password=config('vortex.whatnot.password');if(!$email||!$password)throw new \RuntimeException('WHATNOT_EMAIL and WHATNOT_PASSWORD are not set. Add them to your .env file.');return[$email,$password];}

    // ── Saved sign-in ─────────────────────────────────────────────────────
    // `whatnot:login` and the System Health sign-in form depend on these.

    /** The file a cookie export is imported into (WHATNOT_COOKIES_FILE, else storage/whatnot-cookies.json). */
    public function cookiesFilePath(): string
    {
        return config('vortex.whatnot.cookies_file') ?: storage_path('whatnot-cookies.json');
    }

    /** Whether any saved sign-in exists — the imported file, or the live copy the scraper refreshes itself. */
    public function hasCookieFile(): bool
    {
        return is_file($this->cookiesFilePath())
            || (! config('vortex.whatnot.cookies_file') && is_file(storage_path('whatnot-live-cookies.json')));
    }

    /**
     * Open Seller Hub with the saved cookies (the scraper's cookie-test mode).
     *
     * @return array{ok: bool, url?: string}
     */
    public function testCookieAuth(): array
    {
        $env = $this->baseEnv();
        $env['WHATNOT_MODE'] = 'cookie-test';
        $process = $this->makeProcess($env, timeout: 180);
        $this->withBrowserLock(fn () => $process->run());
        $stderr = trim($process->getErrorOutput());
        $this->throwForExitCode((int) $process->getExitCode(), $stderr, $process->getCommandLine());
        if (! $process->isSuccessful()) {
            throw new \RuntimeException('Cookie test failed: '.($stderr ?: "Scraper exited with code {$process->getExitCode()}"));
        }
        $data = json_decode(trim($process->getOutput()), true);
        if (! is_array($data) || empty($data['ok'])) {
            throw new \RuntimeException('Cookie test could not confirm Seller Hub: '.trim($process->getOutput()));
        }

        return $data;
    }

    /** Sign in with WHATNOT_EMAIL/PASSWORD and save the session (dump-cookies mode). Returns the cookie count. */
    public function dumpSessionCookies(): int
    {
        $this->resolveCredentials();
        $env = $this->baseEnv();
        $env['WHATNOT_MODE'] = 'dump-cookies';
        $process = $this->makeProcess($env, timeout: 300);
        $this->withBrowserLock(fn () => $process->run());
        $stderr = trim($process->getErrorOutput());
        $this->throwForExitCode((int) $process->getExitCode(), $stderr, $process->getCommandLine());
        $cookies = json_decode(trim($process->getOutput()), true);
        if (! $process->isSuccessful() || ! is_array($cookies) || $cookies === []) {
            throw new \RuntimeException('Credential sign-in did not return cookies: '.($stderr ?: trim($process->getOutput())));
        }
        file_put_contents($this->cookiesFilePath(), json_encode($cookies, JSON_PRETTY_PRINT));

        return count($cookies);
    }
}
