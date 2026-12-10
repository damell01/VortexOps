<?php

namespace Tests\Feature\Payroll;

use App\Models\Streamer;
use App\Services\BusinessChannelNet;
use App\Services\CrossChannelPayoutReport;
use Database\Seeders\DevAcceptanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class DevAcceptanceSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dev_acceptance_seeder_is_guarded_and_idempotent(): void
    {
        // The real seed guard requires a named sandbox, not in-memory SQLite.
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Runs on the existing guarded loopback MySQL test connection.');
        }

        $original = getenv('VORTEX_DEV_FIXTURES');
        $previousUrl = config('app.url');
        $email = 'acceptance-collects@example.invalid';
        $class = ['--class' => DevAcceptanceSeeder::class, '--force' => true];

        try {
            config(['app.url' => 'https://dev.vortexops.tech']);
            putenv('VORTEX_DEV_FIXTURES');
            try {
                $this->artisan('db:seed', $class)->run();
                $this->fail('The seeder allowed execution without an explicit fixture opt-in.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Requires Dev URL', $error->getMessage());
            }
            $this->assertFalse(Streamer::where('email', $email)->exists());

            putenv('VORTEX_DEV_FIXTURES=YES');
            $this->artisan('db:seed', $class)->expectsOutputToContain('cross-channel draft total 275')->assertSuccessful();
            $streamer = Streamer::where('email', $email)->sole();
            $run = DB::table('weekly_payout_batches')->where('notes', 'DEV ACCEPTANCE v1 cross-channel')->sole();
            $from = (string) $run->week_start;
            $until = (string) $run->week_end;
            $service = app(CrossChannelPayoutReport::class);
            $rows = collect($service->forCollects($from, $until, 'draft'))->where('streamer_id', $streamer->id)->values();
            $this->assertCount(2, $rows);
            $this->assertEqualsWithDelta(275, $rows->sum('recorded_payout'), 0.001);
            $this->assertEqualsWithDelta(25, $rows->sum('included_tips'), 0.001);
            $this->assertFalse($rows->contains(fn (array $row) => BusinessChannelNet::isPairChannel($row['channel'])),
                'These synthetic channels are visible with All channels, not the real Breaks and Cards filter.');
            $this->assertCount(0, collect($service->forCollects($from, $until, 'closed'))->where('streamer_id', $streamer->id));

            $before = DB::table('marketplace_orders')->where('whatnot_order_id', 'like', 'dev-acceptance-market-%')->count();
            $this->assertSame(3, $before);
            $this->artisan('db:seed', $class)->expectsOutputToContain('Acceptance fixtures already exist')->assertSuccessful();
            $this->assertSame(1, Streamer::where('email', $email)->count());
            $this->assertSame($before, DB::table('marketplace_orders')->where('whatnot_order_id', 'like', 'dev-acceptance-market-%')->count());
        } finally {
            config(['app.url' => $previousUrl]);
            putenv($original === false ? 'VORTEX_DEV_FIXTURES' : 'VORTEX_DEV_FIXTURES='.$original);
        }
    }
}
