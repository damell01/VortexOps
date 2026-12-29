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
        foreach (['admin', 'fulfillment', 'fulfillment_admin', 'streamer', 'streamer_supervisor'] as $role) Role::findOrCreate($role, 'web');
        $this->manager = User::factory()->create();
        $this->manager->assignRole('fulfillment_admin');
        $this->actingAs($this->manager);
        NavVisibility::flushMemo();
        \App\Models\Setting::set('enabled_admin_modules', json_encode(['streams','fulfillment','inventory']));
        \App\Support\AdminModules::flushMemo();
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

    public function test_actual_fulfillment_admin_workspace_creates_only_a_worker_account(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Livewire::test(\App\Filament\Pages\FulfillmentHome::class)
            ->assertSee('Add fulfillment worker')
            ->callAction('addFulfillmentWorker', data: [
                'name' => 'Packing New Hire',
                'email' => 'NEW-HIRE@example.test',
                'password' => 'Fixture-Password-2026!',
                'send_invite' => false,
            ])->assertHasNoActionErrors();
        $worker = User::where('email','new-hire@example.test')->sole();
        $this->assertSame(['fulfillment'],$worker->getRoleNames()->all());
        $this->assertTrue($worker->must_change_password);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Fixture-Password-2026!', $worker->password));
        $this->assertSame('fulfillment',$worker->streamer->member_type);
        $this->assertSame('active',$worker->streamer->status);
        $this->assertNull($worker->streamer->business_id);
        $this->assertFalse($worker->isAdmin());
        $this->assertFalse($worker->accountingBusinesses()->exists());
        $this->assertFalse($worker->assistedStreamers()->exists());
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $this->assertDatabaseHas('activity_log',['description'=>'Fulfillment worker account created','subject_id'=>$worker->id]);
        // The worker has completed the mandatory password change.
        $worker->forceFill(['must_change_password'=>false])->save();
        Livewire::actingAs($worker)->test(\App\Filament\Pages\FulfillmentHome::class)
            ->assertSee('My Packing Workspace')->assertDontSee('Add fulfillment worker');
        // The financial helper is only a secondary filter; test real resource
        // access, not its contextual return value for a non-admin account.
        $this->assertFalse(UserResource::canAccess());
        $this->assertFalse(\App\Filament\Pages\Businesses::canAccess());
        $this->get(UserResource::getUrl('create'))->assertForbidden();
    }

    public function test_worker_invite_reuses_existing_one_time_invite_workflow(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Livewire::test(\App\Filament\Pages\FulfillmentHome::class)->callAction('addFulfillmentWorker', data: [
            'name'=>'Invite worker fixture','email'=>'invite-packer@example.test','send_invite'=>true,
        ])->assertHasNoActionErrors();
        $worker = User::where('email','invite-packer@example.test')->sole();
        $this->assertSame(['fulfillment'], $worker->getRoleNames()->all());
        $this->assertFalse($worker->must_change_password);
        \Illuminate\Support\Facades\Notification::assertSentTo($worker,\App\Notifications\AccountInviteNotification::class);
    }

    public function test_server_rejects_tampered_roles_and_outside_permissions(): void
    {
        $service = app(\App\Services\FulfillmentWorkerAccounts::class);
        $input = ['name'=>'Do not create','email'=>'denied-worker@example.test','send_invite'=>false];
        foreach (['roles'=>['admin'], 'accountingBusinesses'=>[1], 'business_id'=>1] as $field=>$value) {
            try {
                $service->create($this->manager,$input+[$field=>$value]);
                $this->fail('Privilege injection was accepted.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }

        foreach ([$this->user('fulfillment'),$this->user('streamer'),$this->user('streamer_supervisor')] as $outsider) {
            $this->assertFalse(\App\Support\FulfillmentAccess::canCreateWorker($outsider));
            try {
                $service->create($outsider,$input);
                $this->fail('Unauthorized user created an account.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403,$e->getStatusCode());
            }
        }
        $this->assertFalse(User::where('email',$input['email'])->exists());
    }

    public function test_existing_and_reserved_owner_email_are_not_repurposed(): void
    {
        $worker=$this->user('fulfillment');
        $service=app(\App\Services\FulfillmentWorkerAccounts::class);
        foreach ([strtoupper($worker->email), config('app.owner_email') ?: 'dbellcreations@gmail.com'] as $email) {
            try {
                $service->create($this->manager,['name'=>'Not an overwrite','email'=>$email]);
                $this->fail('Existing or reserved email accepted.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('email',$e->errors());
            }
        }
        $this->assertSame(['fulfillment'],$worker->fresh()->getRoleNames()->all());
    }

}
