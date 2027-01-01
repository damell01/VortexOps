<?php

namespace Tests\Feature\Fulfillment;

use App\Filament\Pages\FulfillmentUsers;
use App\Models\Show;
use App\Models\User;
use App\Services\FulfillmentWorkerAccounts;
use App\Support\FulfillmentAccess;
use App\Support\FulfillmentNav;
use App\Support\NavVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FulfillmentUsersPageTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'fulfillment', 'fulfillment_admin', 'streamer', 'streamer_supervisor'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->enableAdminModules(['streams', 'fulfillment', 'inventory']);
        $this->manager = $this->user('fulfillment_admin');
        $this->actingAs($this->manager);
    }

    private function user(string ...$roles): User
    {
        $user = User::factory()->create();
        $user->assignRole($roles);

        return $user->fresh();
    }

    public function test_manager_directory_and_actions_are_scoped_to_fulfillment_only_accounts(): void
    {
        $worker = $this->user('fulfillment');
        $inactive = $this->user('fulfillment');
        $inactive->streamer()->update(['status' => 'inactive']);
        $directGrant = $this->user('fulfillment');
        $directGrant->givePermissionTo(Permission::findOrCreate('PrivateWorkerTest:DirectGrant', 'web'));
        $others = [$this->manager, $this->user('admin'), $this->user('streamer'), $this->user('fulfillment_admin'),
            $this->user('fulfillment', 'streamer'), $directGrant];
        $owner = User::factory()->create(['email' => config('app.owner_email') ?: 'dbellcreations@gmail.com']);
        $owner->assignRole('fulfillment');
        $others[] = $owner;

        $worker->update(['name' => 'Visible Packing Worker']);
        $inactive->update(['name' => 'Visible Inactive Worker']);
        $others[1]->update(['name' => 'Hidden Admin Account']);
        $others[2]->update(['name' => 'Hidden Streamer Account']);

        $this->assertContains('Users', array_column(FulfillmentNav::links(), 0));
        $this->get(FulfillmentUsers::getUrl())->assertOk();
        $page = Livewire::test(FulfillmentUsers::class)
            ->assertCanSeeTableRecords([$worker, $inactive])
            ->assertCanNotSeeTableRecords($others)
            ->callTableAction('downloadCsv')->assertFileDownloaded();
        $csv = base64_decode($page->effects['download']['content']);
        $this->assertStringContainsString('Visible Packing Worker', $csv);
        $this->assertStringContainsString('Visible Inactive Worker', $csv);
        $this->assertStringNotContainsString('Hidden Admin Account', $csv);
        $this->assertStringNotContainsString('Hidden Streamer Account', $csv);
        $page->callTableAction('reset_password', $worker, data: [
                'password' => 'Temporary-Test-Password!123', 'password_confirmation' => 'Temporary-Test-Password!123',
            ])->assertHasNoTableActionErrors();
        $this->assertTrue(Hash::check('Temporary-Test-Password!123', $worker->fresh()->password));
        $this->assertTrue($worker->fresh()->must_change_password);
        $this->assertSame(['fulfillment'], $worker->fresh()->getRoleNames()->all());
        $page->callTableAction('deactivate', $worker)->assertHasNoTableActionErrors();
        $this->assertTrue($worker->fresh()->isInactiveFulfillmentWorker());
        $page->callTableAction('reactivate', $worker->fresh())->assertHasNoTableActionErrors();
        $this->assertFalse($worker->fresh()->isInactiveFulfillmentWorker());
        $page->callTableAction('delete_worker', $worker->fresh())->assertHasNoTableActionErrors();
        $this->assertNull(User::find($worker->id));
        foreach ($others as $other) {
            $this->assertNotNull($other->fresh());
        }
    }

    public function test_service_rejects_forged_ids_and_reset_payloads_and_plain_workers_cannot_open_page(): void
    {
        $worker = $this->user('fulfillment');
        $mixed = $this->user('fulfillment', 'streamer');
        $admin = $this->user('admin');
        $owner = User::factory()->create(['email' => config('app.owner_email') ?: 'dbellcreations@gmail.com']);
        $owner->assignRole('fulfillment');
        $service = app(FulfillmentWorkerAccounts::class);
        $payload = ['password' => 'Fixture-Password-123!', 'password_confirmation' => 'Fixture-Password-123!'];
        foreach ([$this->manager, $mixed, $admin, $owner, $this->user('streamer'), $this->user('fulfillment_admin')] as $target) {
            $previous = $target->password;
            foreach ([
                fn () => $service->resetPassword($this->manager, $target->id, $payload),
                fn () => $service->setActive($this->manager, $target->id, false),
                fn () => $service->deleteWorker($this->manager, $target->id),
            ] as $action) {
                try {
                    $action();
                    $this->fail('Out-of-scope worker ID was accepted.');
                } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                    $this->assertNotNull($target->fresh());
                }
            }
            $this->assertSame($previous, $target->fresh()->password);
        }
        try {
            $service->resetPassword($this->manager, $worker->id, $payload + ['roles' => ['admin']]);
            $this->fail('Reset accepted a tampered role.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password', $e->errors());
        }
        foreach ([$worker, $this->user('streamer_supervisor'), $this->user('streamer')] as $outsider) {
            $this->actingAs($outsider)->get(FulfillmentUsers::getUrl())->assertForbidden();
            try {
                $service->resetPassword($outsider, $worker->id, $payload);
                $this->fail('Outsider reset a worker password.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->actingAs($this->manager);
        NavVisibility::setReadonlyForRole('fulfillment_admin', [FulfillmentUsers::class]);
        $this->assertTrue(FulfillmentUsers::canAccess());
        $this->assertFalse(FulfillmentAccess::canManageWorkerAccounts($this->manager));
        try {
            $service->deleteWorker($this->manager, $worker->id);
            $this->fail('Read-only grant deleted a worker.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_create_worker_from_directory_for_managers_and_reject_duplicate_emails(): void
    {
        foreach ([$this->manager, $this->user('admin')] as $index => $actor) {
            $this->actingAs($actor)->get(FulfillmentUsers::getUrl())->assertOk()->assertSee('Create user');
            $payload = [
                'name' => 'New Packing Worker '.$index, 'email' => 'packing'.$index.'@example.test',
                'password' => 'Test-Temporary-Password-123!', 'password_confirmation' => 'Test-Temporary-Password-123!',
            ];
            $page = Livewire::test(FulfillmentUsers::class)
                ->assertActionVisible('create_worker')
                ->callAction('create_worker', data: $payload)
                ->assertHasNoActionErrors();
            $worker = User::where('email', $payload['email'])->firstOrFail();
            $this->assertSame(['fulfillment'], $worker->getRoleNames()->all());
            $this->assertCount(0, $worker->permissions);
            $this->assertTrue($worker->must_change_password);
            $this->assertTrue(Hash::check($payload['password'], $worker->password));
            $this->assertSame('fulfillment', $worker->streamer->member_type);
            $this->assertSame('active', $worker->streamer->status);
            $page->assertCanSeeTableRecords([$worker])
                ->callAction('create_worker', data: array_replace($payload, ['email' => strtoupper($payload['email'])]))
                ->assertHasActionErrors(['email']);
            $this->assertSame(1, User::where('email', $payload['email'])->count());
        }
    }

    public function test_directory_create_cannot_grant_roles_or_bypass_read_only_or_worker_access(): void
    {
        $service = app(FulfillmentWorkerAccounts::class);
        $data = ['name' => 'Packing Fixture', 'email' => 'new-worker@example.test',
            'password' => 'Test-Temporary-Password-123!', 'password_confirmation' => 'Test-Temporary-Password-123!'];
        foreach ([['roles' => ['admin']], ['permissions' => ['*']], ['send_invite' => true], ['id' => $this->manager->id]] as $extra) {
            try {
                $service->createFromDirectory($this->manager, $data + $extra);
                $this->fail('Accepted an out-of-scope onboarding payload.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('email', $e->errors());
            }
        }
        try {
            $service->createFromDirectory($this->manager, array_replace($data, ['email' => strtoupper($this->manager->email)]));
            $this->fail('Allowed existing account escalation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }
        $worker = $this->user('fulfillment');
        $this->actingAs($worker)->get(FulfillmentUsers::getUrl())->assertForbidden();
        try {
            $service->createFromDirectory($worker, $data);
            $this->fail('Ordinary worker created a user.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->actingAs($this->manager);
        NavVisibility::setReadonlyForRole('fulfillment_admin', [FulfillmentUsers::class]);
        Livewire::test(FulfillmentUsers::class)->assertActionHidden('create_worker');
        try {
            $service->createFromDirectory($this->manager, $data);
            $this->fail('Read-only manager created a user.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
    }

    public function test_reserved_shows_and_timekeeping_history_cannot_be_lost(): void
    {
        $worker = $this->user('fulfillment');
        $service = app(FulfillmentWorkerAccounts::class);
        $show = Show::create(['title' => 'Reserved', 'show_date' => today()->addDay(),
            'status' => 'draft', 'is_operational' => true]);
        $show->fulfillmentUsers()->attach($worker->id);
        foreach ([fn () => $service->setActive($this->manager, $worker->id, false),
            fn () => $service->deleteWorker($this->manager, $worker->id)] as $action) {
            try {
                $action();
                $this->fail('Reserved assignment was removed indirectly.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('worker', $e->errors());
            }
        }
        $this->assertFalse($worker->fresh()->isInactiveFulfillmentWorker());
        $this->assertTrue($show->fulfillmentUsers()->whereKey($worker->id)->exists());
        $show->fulfillmentUsers()->detach($worker);
        \App\Models\TimeEntry::create(['user_id' => $worker->id, 'reason' => 'packing', 'source' => 'manual',
            'clocked_in_at' => now()->subHour(), 'clocked_out_at' => now(), 'status' => 'ok']);
        try {
            $service->deleteWorker($this->manager, $worker->id);
            $this->fail('Worker timekeeping history was deleted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Deactivate', $e->errors()['worker'][0]);
        }
        $service->setActive($this->manager, $worker->id, false);
        $this->assertTrue($worker->fresh()->isInactiveFulfillmentWorker());
        $this->assertDatabaseHas('time_entries', ['user_id' => $worker->id]);
    }
}
