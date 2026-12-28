<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\DashboardImproved;
use App\Livewire\ClockWidget;
use App\Models\Streamer;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StreamerDashboardClockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        foreach (['admin', 'streamer', User::SHOW_SUPERVISOR_ROLE] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function streamer(bool $supervisor = false): User
    {
        $user = User::factory()->create(['name' => 'Dashboard Clock Fixture', 'timezone' => 'UTC']);
        $user->assignRole('streamer');
        if ($supervisor) {
            $user->assignRole(User::SHOW_SUPERVISOR_ROLE);
        }
        Streamer::updateOrCreate(['user_id' => $user->id], ['name' => $user->name, 'status' => 'active']);
        return $user->fresh();
    }

    private function assertClockBefore(string $heading): void
    {
        $html = Livewire::test(DashboardImproved::class)->assertOk()->assertNoRedirect()->html();
        $clock = strpos($html, 'data-vx="clock-widget"');
        $hero = strpos($html, $heading);
        $this->assertNotFalse($clock);
        $this->assertNotFalse($hero);
        $this->assertLessThan($hero, $clock);
        $this->assertSame(1, substr_count($html, 'data-vx="clock-widget"'));
    }

    public function test_streamer_clock_appears_before_dashboard_content_and_retains_actions(): void
    {
        $user = $this->streamer();
        $this->actingAs($user);
        $this->assertClockBefore('<header class="vsh-hero">');

        $widget = Livewire::test(ClockWidget::class, ['compact' => true])
            ->assertSee('Clock in')
            ->call('clockIn')
            ->assertSee('Clock out');
        $this->assertDatabaseHas('time_entries', ['user_id' => $user->id, 'clocked_out_at' => null]);
        $this->assertClockBefore('<header class="vsh-hero">');

        $this->travel(10)->minutes();
        $widget->call('clockOut')->assertSee('Clock in');
        $this->assertSame(0, TimeEntry::query()->where('user_id', $user->id)->whereNull('clocked_out_at')->count());
        $this->assertClockBefore('<header class="vsh-hero">');
    }

    public function test_supervisor_streamer_has_own_clock_before_operations_dashboard(): void
    {
        $this->actingAs($this->streamer(true));
        $this->assertClockBefore('data-vx-page="admin-dashboard"');
    }
}
