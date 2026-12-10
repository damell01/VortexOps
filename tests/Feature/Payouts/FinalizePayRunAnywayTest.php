<?php

namespace Tests\Feature\Payouts;

use App\Filament\Resources\WeeklyPayoutBatchResource\Pages\ViewWeeklyPayoutBatch;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use App\Models\WhatnotChannel;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A pay run can be closed over open warnings, with a reason recorded on it. */
class FinalizePayRunAnywayTest extends TestCase
{
    use RefreshDatabase;

    private WeeklyPayoutBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('streamer', 'web');

        $day = BusinessTime::local();
        $this->batch = WeeklyPayoutBatch::create(['week_start' => $day->copy()->startOfWeek()->toDateString(), 'week_end' => $day->copy()->endOfWeek()->toDateString(), 'status' => 'draft']);
        $channel = WhatnotChannel::create(['name' => 'Anyway', 'status' => 'active']);
        $streamer = Streamer::create(['name' => 'Butler', 'status' => 'active', 'payout_type' => 'profit_share', 'payout_percentage' => 10, 'user_id' => User::factory()->create()->id]);
        // No show report was ever filed: the readiness check flags it.
        $show = Show::create(['whatnot_channel_id' => $channel->id, 'title' => 'VINTAGE RESTOCK! w/Butler', 'show_date' => $day->toDateString(), 'status' => 'mapping', 'is_operational' => true]);
        $show->streamers()->attach($streamer->id);
        Payout::create(['weekly_payout_batch_id' => $this->batch->id, 'show_id' => $show->id, 'streamer_id' => $streamer->id, 'payout_type' => 'profit_share', 'calculated_payout' => 180, 'status' => 'draft']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    public function test_an_admin_finalizes_over_warnings_and_the_reason_is_kept_on_the_run(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $this->batch->getRouteKey()])
            ->assertActionHidden('finalize')
            ->assertActionVisible('finalize_anyway')
            ->callAction('finalize_anyway', ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);

        $this->assertSame('draft', $this->batch->fresh()->status, 'nothing happens without a reason');

        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $this->batch->getRouteKey()])
            ->callAction('finalize_anyway', ['reason' => 'Butler confirmed no product was used'])
            ->assertHasNoActionErrors();

        $batch = $this->batch->fresh();
        $this->assertSame('finalized', $batch->status);
        $this->assertStringContainsString('Butler confirmed no product was used', (string) $batch->notes);
        $this->assertStringContainsString('VINTAGE RESTOCK! w/Butler', (string) $batch->notes, 'the open warnings are listed');
        $this->assertSame(['approved'], $batch->payouts()->pluck('status')->unique()->values()->all());
        $this->assertEquals(180, (float) $batch->payouts()->value('calculated_payout'), 'amounts are locked as they stood');
    }

    public function test_a_streamer_cannot_reach_it(): void
    {
        $user = User::factory()->create();
        $user->assignRole('streamer');
        $this->actingAs($user);

        $status = $this->get(\App\Filament\Resources\WeeklyPayoutBatchResource::getUrl('view', ['record' => $this->batch]))->status();
        $this->assertContains($status, [403, 404], 'the pay run page is closed to streamers');
        $this->assertSame('draft', $this->batch->fresh()->status);
    }
}
