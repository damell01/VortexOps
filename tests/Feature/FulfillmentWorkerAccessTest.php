<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NotificationRouter;
use App\Support\FulfillmentAccess;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FulfillmentWorkerAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_deactivation_preserves_profile_but_removes_access_and_notifications(): void
    {
        $role = Role::findOrCreate('fulfillment','web');
        $worker = User::factory()->create();
        $worker->assignRole($role);
        $profile = $worker->streamer()->firstOrFail();
        $profile->update(['status'=>'active']);
        $this->assertTrue(FulfillmentAccess::isMember($worker));
        $this->assertTrue($worker->canAccessPanel(Panel::make()));
        $router = app(NotificationRouter::class);
        $this->assertTrue($router->recipientsFor('fulfillment_show_ready')->contains('id',$worker->id));
        $profile->update(['status'=>'inactive']);
        $worker->refresh();
        $this->assertTrue($worker->isInactiveFulfillmentWorker());
        $this->assertFalse(FulfillmentAccess::isMember($worker));
        $this->assertFalse($worker->canAccessPanel(Panel::make()));
        $this->assertFalse($router->recipientsFor('fulfillment_show_ready',[$worker])->contains('id',$worker->id));
        $this->assertSame([], $router->channelsFor('fulfillment_show_ready',$worker));
        $this->assertSame($profile->id,$worker->streamer()->firstOrFail()->id);
    }
}
