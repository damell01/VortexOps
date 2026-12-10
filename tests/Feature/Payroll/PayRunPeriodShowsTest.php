<?php

namespace Tests\Feature\Payroll;

use App\Filament\Resources\WeeklyPayoutBatchResource\Pages\ViewWeeklyPayoutBatch;
use App\Models\{Business, Payout, Show, Streamer, User, WeeklyPayoutBatch, WhatnotChannel};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PayRunPeriodShowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_utc_payroll_boundary_keeps_local_show_dates(): void
    {
        config(['vortex.whatnot.timezone' => 'America/Chicago']);
        $owner = User::factory()->create();
        $channel = WhatnotChannel::create(['name' => 'UTC test', 'status' => 'active']);
        foreach ([['Nov 23 evening', '2026-11-23', '18:15:00'], ['Nov 30 evening', '2026-11-30', '18:15:00'], ['Nov 30 daytime', '2026-11-30', '12:00:00']] as $i => [$title, $date, $time]) {
            Show::create(['title' => $title, 'show_date' => $date, 'start_time' => $time, 'whatnot_show_id' => (string) \Illuminate\Support\Str::uuid(), 'whatnot_channel_id' => $channel->id, 'created_by' => $owner->id, 'status' => 'draft']);
        }
        $this->assertEqualsCanonicalizing(['Nov 23 evening', 'Nov 30 daytime'], Show::inPayrollPeriod('2026-11-24', '2026-11-30')->pluck('title')->all());
        $show = Show::where('title', 'Nov 23 evening')->firstOrFail();
        $this->assertSame('2026-11-23', $show->show_date->toDateString());
        $this->assertSame('2026-11-24', $show->payrollDate());
    }

    public function test_business_period_shows_without_reports_are_visible_without_creating_pay(): void
    {
        $this->enableAdminModules();
        $owner = User::factory()->create(['email' => config('app.owner_email')]);
        $this->actingAs($owner);
        $business = Business::create(['name' => 'Period Business']);
        $other = Business::create(['name' => 'Different Business']);
        $person = Streamer::create(['name' => 'Period Host', 'business_id' => $business->id, 'status' => 'active']);
        $outsider = Streamer::create(['name' => 'Other Host', 'business_id' => $other->id, 'status' => 'active']);
        $channel = WhatnotChannel::create(['name' => 'Period Channel', 'status' => 'active']);
        foreach ([['Opening boundary', '2026-10-20', $person], ['Closing boundary', '2026-10-26', $person], ['Before period', '2026-10-19', $person], ['After period', '2026-10-27', $person], ['Other business show', '2026-10-22', $outsider]] as [$title, $date, $host]) {
            $show = Show::create(['title' => $title, 'show_date' => $date, 'whatnot_channel_id' => $channel->id, 'created_by' => $owner->id, 'status' => 'draft']);
            $show->streamers()->attach($host);
        }
        $run = WeeklyPayoutBatch::create(['business_id' => $business->id, 'week_start' => '2026-10-20', 'week_end' => '2026-10-26', 'status' => 'draft', 'created_by' => $owner->id]);
        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->id])
            ->assertSee('Shows in this period')->assertSee('Opening boundary')->assertSee('Closing boundary')
            ->assertSee('Period Host')->assertSee('Needs report')->assertSee('No pay lines yet')
            ->assertDontSee('Before period')->assertDontSee('After period')->assertDontSee('Other business show')
            ->assertDontSee('Ready to finalize');
        $this->assertSame(0, Payout::count());
        $run->update(['status' => 'finalized']);
        Livewire::test(ViewWeeklyPayoutBatch::class, ['record' => $run->id])->assertDontSee('Shows in this period');
    }
}
