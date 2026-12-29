<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\App\Models\Setting::set('enabled_admin_modules', json_encode(array_keys(\App\Support\AdminModules::definitions())));
\App\Models\Setting::set('demo_mode', false);
$owner = \App\Models\User::factory()->create(['email'=>config('app.owner_email'), 'password'=>\Illuminate\Support\Facades\Hash::make('MockupTest123!'), 'must_change_password'=>false]);
$owner->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
$user = \App\Models\User::factory()->create(['name'=>'Brandon', 'buddy'=>'pikachu', 'email'=>'mockup-streamer@example.test', 'password'=>\Illuminate\Support\Facades\Hash::make('MockupTest123!'), 'must_change_password'=>false]);
$user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('streamer', 'web'));
$streamer=\App\Models\Streamer::updateOrCreate(['user_id'=>$user->id], ['name'=>'Brandon', 'user_id'=>$user->id, 'status'=>'active']);
$channel=\App\Models\WhatnotChannel::create(['name'=>'Vortex Breaks', 'status'=>'active']);
foreach ([-1,0,2] as $offset) {
    $show=\App\Models\Show::create(['title'=>$offset===2?'Friday Claims w/ Brandon':'Claims w/ Brandon', 'show_date'=>today()->addDays($offset), 'status'=>'draft', 'is_operational'=>true, 'created_by'=>$owner->id, 'whatnot_channel_id'=>$channel->id, 'gross_revenue'=>1500]);
    $show->streamers()->attach($streamer->id);
    if ($offset===-1) {
        $entry=\App\Models\StreamerLogEntry::create(['show_id'=>$show->id,'streamer_id'=>$streamer->id,'status'=>'pending']);
        \App\Models\StreamerLogItem::create(['streamer_log_entry_id'=>$entry->id,'item_name'=>'Gem 3 Box','quantity'=>2,'disposition'=>'sold']);
    }
}
file_put_contents(__DIR__.'/../../storage/mockup-owner.txt', $owner->email);

$assistant = \App\Models\User::factory()->create(['name'=>'Assistant Test', 'email'=>'mockup-assistant@example.test', 'password'=>\Illuminate\Support\Facades\Hash::make('MockupTest123!'), 'must_change_password'=>false]);
$assistant->assignRole(\Spatie\Permission\Models\Role::findOrCreate('streamer_assistant', 'web'));
$assistantProfile = \App\Models\Streamer::updateOrCreate(['user_id'=>$assistant->id], ['name'=>'Assistant Test', 'user_id'=>$assistant->id, 'member_type'=>'assistant', 'status'=>'active']);
$paidRun = \App\Models\WeeklyPayoutBatch::create(['week_start'=>today()->subWeek()->startOfWeek(), 'week_end'=>today()->subWeek()->endOfWeek(), 'status'=>'paid', 'created_by'=>$owner->id]);
foreach ([[$assistantProfile,125.25],[$streamer,9999.22]] as [$payee,$amount]) {
    \App\Models\Payout::create(['streamer_id'=>$payee->id, 'weekly_payout_batch_id'=>$paidRun->id, 'payout_type'=>'hourly', 'status'=>'paid', 'calculated_payout'=>$amount]);
}

$worker = \App\Models\User::factory()->create(['name'=>'Packing Test', 'email'=>'mockup-packer@example.test', 'password'=>\Illuminate\Support\Facades\Hash::make('MockupTest123!'), 'must_change_password'=>false]);
$worker->assignRole(\Spatie\Permission\Models\Role::findOrCreate('fulfillment', 'web'));
$worker->streamer()->update(['status'=>'active']);
$otherWorker = \App\Models\User::factory()->create(['name'=>'Other Packing Test']);
$otherWorker->assignRole(\Spatie\Permission\Models\Role::findOrCreate('fulfillment', 'web'));
$otherWorker->streamer()->update(['status'=>'active']);
foreach ([
    ['Finished sign-off fixture', -2, $otherWorker, 'completed'],
    ['Packing now fixture', -1, $worker, 'packing'],
    ['Assigned packing fixture', -1, $worker, 'ready'],
    ['Pool packing fixture', -1, null, 'ready'],
    ['Other worker private fixture', -1, $otherWorker, 'ready'],
    ['Extra pool card 1', -1, null, 'ready'],
    ['Extra pool card 2', -1, null, 'ready'],
    ['Extra pool card 3', -1, null, 'ready'],
    ['Extra pool card 4', -1, null, 'ready'],
    ['Extra pool card 5', -1, null, 'ready'],
    ['Extra pool card 6', -1, null, 'ready'],
] as [$title,$offset,$assignee,$status]) {
    $show=\App\Models\Show::create(['title'=>$title,'show_date'=>today()->addDays($offset),'status'=>'reconciled','is_operational'=>true,'created_by'=>$owner->id,'whatnot_channel_id'=>$channel->id,'fulfillment_ended_at'=>now()->subHour()]);
    $show->streamers()->attach($streamer->id);
    if ($assignee) $show->fulfillmentUsers()->attach($assignee->id);
    foreach ([1,2] as $n) {
        $order=\App\Models\WhatnotShowOrder::create(['show_id'=>$show->id,'buyer_username'=>'fixture'.$n,'whatnot_order_id'=>'PACK-'.$show->id.'-'.$n,'item_name'=>'Pack','quantity'=>1,'total_price'=>5,'status'=>'completed','show_date'=>$show->show_date]);
        \App\Models\Shipment::create(['show_id'=>$show->id,'whatnot_order_id'=>$order->id,'buyer_username'=>'fixture'.$n,'item_count'=>1,'status'=>'label_created']);
    }
    $run=app(\App\Services\FulfillmentQueue::class)->ensureRun($show->fresh(),$owner->id);
    if ($status==='packing') $run->update(['status'=>'packing','started_at'=>now()->subMinutes(20),'completed_packages'=>1]);
    if ($status==='completed') {
        $service=app(\App\Services\FulfillmentRunService::class);
        $service->start($show, null, $assignee);
        $service->confirmDone($run->id, $assignee);
    }
}
$upcoming=\App\Models\Show::create(['title'=>'Upcoming packing fixture','show_date'=>today()->addDay(),'start_time'=>'12:00:00','end_time'=>'14:00:00','status'=>'draft','is_operational'=>true,'created_by'=>$owner->id,'whatnot_channel_id'=>$channel->id]);
$upcoming->streamers()->attach($streamer->id);
$upcoming->fulfillmentUsers()->attach($worker->id);

$overviewDate = today()->day === today()->daysInMonth ? today()->subDay() : today()->addDay();
foreach (range(1, 18) as $i) {
    \App\Models\Show::create(['title'=>'Overview row '.sprintf('%02d', $i), 'show_date'=>today(), 'status'=>'draft', 'created_by'=>$owner->id, 'whatnot_channel_id'=>$channel->id])->forceFill(['is_operational'=>false])->saveQuietly();
}
\App\Models\Show::create(['title'=>'Overview selected other day', 'show_date'=>$overviewDate, 'status'=>'draft', 'created_by'=>$owner->id, 'whatnot_channel_id'=>$channel->id])->forceFill(['is_operational'=>false])->saveQuietly();
file_put_contents(__DIR__.'/../../storage/mockup-overview-date.txt', $overviewDate->toDateString());


// Actual fulfillment-manager account for the scoped onboarding browser checks.
$packingManager = \App\Models\User::factory()->create([
    'name'=>'Packing Manager Fixture',
    'email'=>'mockup-fulfillment-admin@example.test',
    'password'=>\Illuminate\Support\Facades\Hash::make('MockupTest123!'),
    'must_change_password'=>false,
]);
$packingManager->assignRole(\Spatie\Permission\Models\Role::findOrCreate('fulfillment_admin','web'));
