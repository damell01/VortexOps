<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\Shows;
use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Models\User;
use App\Models\WhatnotChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StreamerSelfSchedulingTest extends TestCase
{
    use RefreshDatabase;

    public function test_streamer_can_add_a_manual_show_for_their_own_channel_and_profile_only(): void
    {
        $this->withoutVite();
        $this->enableAdminModules();
        Role::findOrCreate('streamer', 'web');
        $user = User::factory()->create()->assignRole('streamer');
        $other = User::factory()->create()->assignRole('streamer');
        $channel = WhatnotChannel::create(['name' => 'Own channel', 'whatnot_username' => 'own', 'status' => 'active']);
        $foreign = WhatnotChannel::create(['name' => 'Other channel', 'whatnot_username' => 'other', 'status' => 'active']);
        // Role assignment provisions the user's canonical streamer profile.
        // Configure that profile rather than adding a second payroll identity.
        $profile = $user->streamer()->firstOrFail();
        $profile->update(['name' => 'Own', 'whatnot_channel_id' => $channel->id, 'status' => 'active']);
        $otherProfile = $other->streamer()->firstOrFail();
        $otherProfile->update(['name' => 'Other', 'whatnot_channel_id' => $foreign->id, 'status' => 'active']);

        // Sign in after the profile exists, as the real login would load it.
        $this->actingAs($user->fresh());
        $this->assertEquals($profile->id, auth()->user()->streamer?->id);
        $page = Livewire::test(Shows::class)->assertOk();
        $this->assertTrue($page->instance()->canAddShow());
        $this->assertFalse(ShowResource::canCreate());
        $page->callAction('addShow', data: [
            'show_date' => now()->toDateString(),
            'title' => 'Unscheduled extra shift',
            'start_time' => \App\Support\BusinessTime::local()->format('H:i'),
            'whatnot_channel_id' => $foreign->id,
            'streamers' => [$otherProfile->id],
            'status' => 'closed',
            'whatnot_show_id' => 'forged',
        ])->assertHasNoActionErrors();

        $show = Show::where('title', 'Unscheduled extra shift')->firstOrFail();
        $this->assertEquals($channel->id, $show->whatnot_channel_id);
        $this->assertEquals($user->id, $show->created_by);
        $this->assertSame('manual', $show->import_source);
        $this->assertSame('draft', $show->status);
        $this->assertNull($show->whatnot_show_id);
        $this->assertEquals([$profile->id], $show->streamers()->pluck('streamers.id')->all());
        $this->assertEquals($profile->id, $show->primaryStreamer()?->id);
        $this->assertFalse(ShowResource::canEdit($show));
        $this->assertNull($show->streamerLogEntry);
        $page->assertRedirect(\App\Filament\Pages\EndOfStreamForm::getUrl(['showId' => $show->id], panel: 'admin'));
        // Follow the redirect in a separate request: avoid reusing Livewire's
        // prior component auth model and assert the existing report policy.
        $this->actingAs($user->fresh());
        $this->assertEquals($profile->id, auth()->user()->streamer?->id);
        $this->assertTrue(\App\Filament\Pages\EndOfStreamForm::canAccess());
        $report = Livewire::test(\App\Filament\Pages\EndOfStreamForm::class, ['showId' => (string) $show->id])->assertOk();
        $this->assertNull($report->instance()->reportBlockedReason());
        $this->assertEquals($profile->id, $report->instance()->logEntry()->streamer_id);
        $this->assertFalse($report->instance()->logEntry()->isSubmitted());
        Livewire::test(\App\Livewire\StreamerHome::class)->assertSee('Add show')->assertSee('Unscheduled extra shift');

        $this->actingAs($other);
        $this->assertFalse(ShowResource::getEloquentQuery()->whereKey($show->id)->exists());
        $this->assertFalse(ShowResource::canEdit($show));

        $this->actingAs($user);
        $profile->update(['status' => 'inactive']);
        $this->assertFalse($page->instance()->canAddShow());
    }
}
