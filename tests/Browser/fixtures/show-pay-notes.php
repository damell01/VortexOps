<?php
// Standalone browser fixture; never run against a real app database.
require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Business;
use App\Models\Show;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Services\PayoutService;
use App\Support\BusinessTime;
use App\Support\PaymentStructure;

// Laravel's standalone exception handler renders exceptions but can exit 0.
// Make every fixture precondition fail the CI preparation step instead.
set_exception_handler(static function (\Throwable $failure): void {
    fwrite(STDERR, 'Synthetic fixture failed: '.$failure->getMessage().PHP_EOL);
    exit(1);
});

if (getenv('GITHUB_ACTIONS') !== 'true' || ! app()->environment('testing')
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== getenv('RUNNER_TEMP').'/show-pay-browser.sqlite') {
    throw new RuntimeException('Refusing to seed outside the isolated browser CI database.');
}

$owner = User::where('email', 'owner@example.test')->firstOrFail();
auth()->login($owner);
$streamerUser = User::factory()->create(['email' => 'streamer-pay@example.test', 'name' => 'Synthetic streamer']);
$streamerUser->assignRole('streamer');
$business = Business::where('short_name', 'Estill')->firstOrFail();
$channel = WhatnotChannel::create(['name' => 'Synthetic browser channel', 'status' => 'active']);
PaymentStructure::saveDefaults('streamer', [
    'payout_type' => 'sales_split', 'payout_cadence' => 'weekly', 'house_cut_percentage' => 20,
    'sales_split_basis' => 'net', 'include_tips' => true,
], $business->id);
// assignRole() synchronizes the user's existing payroll identity. Configure
// that profile, rather than creating another with the same user_id.
$streamer = $streamerUser->streamer()->firstOrFail();
$streamer->update([
    'name' => 'Synthetic shift share', 'member_type' => 'streamer', 'streamer_type' => 'in_house', 'status' => 'active',
    'business_id' => $business->id, 'compensation_override_fields' => [],
]);
if ($streamerUser->streamer()->count() !== 1) {
    throw new RuntimeException('Synthetic login must have exactly one payroll identity.');
}
PaymentStructure::saveOverrides($streamer, [
    'payout_type' => 'shift_share', 'hourly_rate' => 20, 'pwe_rate' => 1, 'label_rate' => 2,
    'payout_percentage' => 10, 'burden_rate_type' => 'flat', 'burden_rate_value' => 50, 'include_tips' => false,
]);
$streamer = $streamer->fresh();
$service = app(PayoutService::class);
foreach (['Synthetic wages only' => true, 'Synthetic combined estimate' => false] as $title => $wageOnly) {
    $show = Show::create([
        'whatnot_channel_id' => $channel->id, 'title' => $title,
        'show_date' => BusinessTime::local()->toDateString(), 'gross_revenue' => 1200,
        'whatnot_net' => 1000, 'tips' => 0, 'status' => 'reconciled', 'is_operational' => true, 'created_by' => $owner->id,
    ]);
    $show->streamers()->attach($streamer->id, ['is_primary' => true]);
    StreamerLogEntry::create([
        'show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'admin_approved',
        'hours_streamed' => 4, 'submitted_at' => now(), 'product_cost' => 300, 'pwe_count' => null, 'label_count' => null, 'number_of_shipments' => 7,
    ]);
    foreach ([['s1', 'Plain White Envelope'], ['s1', 'USPS Ground Advantage'], ['s2', 'Plain White Envelope'], ['s3', null]] as [$id, $shippingService]) {
        $show->shipments()->create(['status' => 'label_created', 'raw_payload' => array_filter(['shipment_id' => $title.$id, 'shipping_service' => $shippingService])]);
    }
    $lines = collect($service->calculateForShow($show->fresh('streamers')))->keyBy('payout_type');
    $wage = $lines['show_hours'];
    if (abs((float) $wage->calculated_payout - 85.00) > .001 ||
        abs((float) $lines['shift_share']->calculated_payout - 56.50) > .001) {
        throw new RuntimeException('Synthetic payout calculation changed.');
    }
    // Only this fixture's wage is treated as saved paid evidence; the share stays
    // draft/unbatched. No pay-run, payment, reconciliation or live-data action.
    if ($wageOnly) {
        \App\Models\Payout::whereKey($wage->id)->update(['status' => 'paid']);
    }
}
auth()->logout();
auth()->login($streamerUser->fresh());
$widget = new \App\Filament\Widgets\StreamerPayPeriodWidget;
$resolvedStreamer = auth()->user()->streamer;
if (! $resolvedStreamer || $resolvedStreamer->id !== $streamer->id || ! $widget::canView()) {
    throw new RuntimeException('Synthetic login does not resolve to the expected streamer widget.');
}
$estimate = $widget->estimate();
if (! $estimate) {
    throw new RuntimeException('Synthetic authenticated widget returned no estimate.');
}
$rows = collect($estimate['rows'])->keyBy('title');
echo 'Synthetic widget period: '.$estimate['label'].'; rows: '.json_encode($rows->map(fn ($row) => ['amount' => $row['amount'], 'state' => $row['state']])->all(), JSON_THROW_ON_ERROR).PHP_EOL;
foreach (['Synthetic wages only' => 85.00, 'Synthetic combined estimate' => 141.50] as $title => $amount) {
    if (abs((float) ($rows[$title]['amount'] ?? 0) - $amount) > .001) {
        throw new RuntimeException("Missing fixture row or unexpected total: $title");
    }
}
echo "Synthetic pay widget fixtures ready.\n";
