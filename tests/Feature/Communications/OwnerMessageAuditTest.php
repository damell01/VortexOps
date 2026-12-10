<?php

namespace Tests\Feature\Communications;

use App\Filament\Pages\OwnerMessageAudit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerMessageAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_open_audit_and_other_users_cannot(): void
    {
        $this->enableAdminModules();
        $owner = User::factory()->create(['email' => config('app.owner_email') ?: 'dbellcreations@gmail.com']);
        $this->actingAs($owner);
        $this->assertTrue(OwnerMessageAudit::canAccess());
        Livewire::test(OwnerMessageAudit::class)->assertSee('Owner-only message review')->assertSee('No matching messages');
        $this->actingAs(User::factory()->create());
        $this->assertFalse(OwnerMessageAudit::canAccess());
        Livewire::test(OwnerMessageAudit::class)->assertForbidden();
    }
}
