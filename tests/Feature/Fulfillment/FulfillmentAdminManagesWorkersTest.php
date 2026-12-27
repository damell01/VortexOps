<?php

namespace Tests\Feature\Fulfillment;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Support\NavVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A fulfillment admin adds and removes the fulfillment workers they run, and nobody else. */
class FulfillmentAdminManagesWorkersTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'fulfillment', 'fulfillment_admin', 'streamer'] as $role) Role::findOrCreate($role, 'web');
        $this->manager = User::factory()->create();
        $this->manager->assignRole('fulfillment_admin');
        $this->actingAs($this->manager);
        NavVisibility::flushMemo();
    }

    private function user(string ...$roles): User
    {
        $user = User::factory()->create();
        $user->assignRole($roles);

        return $user->fresh();
    }

    public function test_a_fulfillment_admin_can_remove_a_fulfillment_worker(): void
    {
        $worker = $this->user('fulfillment');

        $this->assertTrue(UserResource::canDelete($worker));
        Livewire::test(ListUsers::class)->callTableAction('delete', $worker)->assertHasNoErrors();
        $this->assertNull(User::find($worker->id));
    }

    public function test_but_never_themselves_a_streamer_or_another_admin(): void
    {
        $this->assertFalse(UserResource::canDelete($this->manager));
        $this->assertFalse(UserResource::canDelete($this->user('streamer')));
        $this->assertFalse(UserResource::canDelete($this->user('fulfillment', 'streamer')));
        $this->assertFalse(UserResource::canDelete($this->user('fulfillment_admin')));
        $this->assertFalse(UserResource::canDelete($this->user('admin')));
    }

    public function test_a_worker_with_packing_history_is_kept_and_deactivated_instead(): void
    {
        $worker = $this->user('fulfillment');
        $show = \App\Models\Show::create(['title' => 'Packed Show', 'show_date' => today()->subDay()->toDateString(), 'status' => 'reconciled', 'is_operational' => true]);
        $station = DB::table('fulfillment_stations')->insertGetId(['name' => 'S1', 'active' => true, 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $run = DB::table('fulfillment_runs')->insertGetId(['show_id' => $show->id, 'station_id' => $station, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('fulfillment_run_packers')->insert(['run_id' => $run, 'user_id' => $worker->id]);

        $this->assertStringContainsString('Deactivate', (string) UserResource::workerStillBusy($worker));
        Livewire::test(ListUsers::class)->callTableAction('delete', $worker);
        $this->assertNotNull(User::find($worker->id), 'history keeps the account');
    }
}
