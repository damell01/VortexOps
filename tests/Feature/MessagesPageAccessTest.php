<?php

namespace Tests\Feature;

use App\Filament\Pages\Messages;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MessagesPageAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_access_follows_team_rollout_switch(): void
    {
        $worker = User::factory()->create();
        Role::findOrCreate('fulfillment', 'web');
        $worker->assignRole('fulfillment');
        $this->actingAs($worker);
        config(['chatify-preview.available'=>true,'chatify-preview.enabled'=>false,'chatify-preview.team_enabled'=>false]);
        $this->assertFalse(Messages::canAccess());
        config(['chatify-preview.team_enabled'=>true]);
        $this->assertTrue(Messages::canAccess());
        config(['chatify-preview.available'=>false]);
        $this->assertFalse(Messages::canAccess());
    }

    public function test_accounting_and_guests_cannot_open_messages(): void
    {
        config(['chatify-preview.available'=>true,'chatify-preview.team_enabled'=>true]);
        $this->assertFalse(Messages::canAccess());
        $accountant = User::factory()->create();
        Role::findOrCreate('accounting','web');
        $accountant->assignRole('accounting');
        $this->actingAs($accountant);
        $this->assertFalse(Messages::canAccess());
    }
}
