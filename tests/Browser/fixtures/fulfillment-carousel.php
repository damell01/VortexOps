<?php
// Synthetic fixtures only, in a fresh runner-local database.
require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (\Throwable $e): void {
    fwrite(STDERR, 'Synthetic fulfillment fixture failed: '.$e->getMessage().PHP_EOL);
    exit(1);
});
if (getenv('GITHUB_ACTIONS') !== 'true' || ! app()->environment('testing')
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== getenv('RUNNER_TEMP').'/fulfillment-carousel.sqlite') {
    throw new RuntimeException('Refusing to seed outside the isolated browser CI database.');
}
use App\Models\{User,Show,Setting,FulfillmentRun};
use App\Services\FulfillmentQueue;
use App\Support\AdminModules;
use Spatie\Permission\Models\Role;
Setting::set('enabled_admin_modules', json_encode(['streams','fulfillment','inventory']));
AdminModules::flushMemo();
foreach (['fulfillment','fulfillment_admin'] as $role) Role::findOrCreate($role,'web');
$manager = User::factory()->create(['name'=>'Synthetic floor manager','email'=>'carousel-manager@example.test']);
$manager->assignRole('fulfillment_admin');
auth()->login($manager);
foreach (['desktop','mobile'] as $project) {
    $worker = User::factory()->create(['name'=>'Synthetic '.$project.' worker','email'=>'carousel-'.$project.'@example.test']);
    $worker->assignRole('fulfillment');
    if (! \App\Support\FulfillmentAccess::isMember($worker->fresh())) throw new RuntimeException('Worker role fixture not active.');
    foreach (['assigned','pool A','pool B','pool C'] as $label) {
        $show=Show::create(['title'=>'Synthetic '.$project.' '.$label,'show_date'=>today()->subDays($label==='pool A' ? ($project==='desktop' ? 4 : 3) : 1)->toDateString(),
            'status'=>'reconciled','is_operational'=>true]);
        if ($label==='assigned') $show->fulfillmentUsers()->sync([$worker->id]);
        $show->forceFill(['fulfillment_ended_at'=>now()])->save();
        $run=app(FulfillmentQueue::class)->ensureRun($show->fresh(),$manager->id);
        if ($run->status!==FulfillmentRun::READY) throw new RuntimeException('Expected ready run.');
    }
}
// One separately assigned show genuinely goes through claim, start and
// completion in the isolated fixture; neither project's open pool is changed.
$reviewWorker = User::factory()->create(['name'=>'Synthetic review worker','email'=>'carousel-review@example.test']);
$reviewWorker->assignRole('fulfillment');
$reviewShow = Show::create(['title'=>'Synthetic completed show','show_date'=>today()->subDays(1)->toDateString(),'status'=>'reconciled','is_operational'=>true]);
$reviewShow->forceFill(['fulfillment_ended_at'=>now()])->save();
$reviewRun = app(FulfillmentQueue::class)->ensureRun($reviewShow->fresh(),$manager->id);
$service=app(\\App\\Services\\FulfillmentRunService::class);
$service->claimReadyRun($reviewRun->id,$reviewWorker);
$started=$service->start($reviewShow->fresh(),null,$reviewWorker);
$service->confirmDone($started,$reviewWorker);
if ($reviewRun->fresh()->status!==FulfillmentRun::COMPLETED) throw new RuntimeException('Expected completed review fixture.');
echo "Synthetic fulfillment carousel fixtures ready.\n";
