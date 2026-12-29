<?php

namespace Tests\Unit;

use App\Support\SharedWeeklyBurdenPlan;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SharedWeeklyBurdenPlanTest extends TestCase
{
    private function show(string $start, string $end, string $date, int $id, int $member): array
    {
        return ['period_start' => $start, 'period_end' => $end, 'show_date' => $date, 'show_id' => $id, 'streamer_id' => $member];
    }

    private function plan(array $shows, array $locked = [], int $amount = 25000, int $max = 4, int $cap = 100000): array
    {
        return SharedWeeklyBurdenPlan::allocate($shows, $locked, '2026-06-01', $amount, $max, $cap, 2);
    }

    public function test_workbook_payday_month_caps_shared_members_even_across_show_months(): void
    {
        // Five Thursday paydays in July 2026. The June show belongs to the
        // July 2 payday. Input order, member and channel ordering cannot
        // move the allowance onto the second or third show.
        $rows = [
            $this->show('2026-06-24', '2026-06-30', '2026-06-24', 11, 1),
            $this->show('2026-06-24', '2026-06-30', '2026-06-24', 12, 2),
            $this->show('2026-06-24', '2026-06-30', '2026-06-25', 1, 2),
            $this->show('2026-07-01', '2026-07-07', '2026-07-01', 21, 2),
            $this->show('2026-07-08', '2026-07-14', '2026-07-08', 31, 1),
            $this->show('2026-07-15', '2026-07-21', '2026-07-15', 41, 2),
            $this->show('2026-07-22', '2026-07-28', '2026-07-22', 51, 1),
            $this->show('2026-07-29', '2026-08-04', '2026-07-29', 61, 2),
        ];
        $plan = $this->plan(array_reverse($rows));

        $this->assertSame([11, 21, 31, 41, 61], array_column($plan, 'show_id'));
        $this->assertSame(['2026-07-02', '2026-07-09', '2026-07-16', '2026-07-23', '2026-08-06'], array_column($plan, 'payday'));
        $this->assertSame(100000, array_sum(array_column(array_slice($plan, 0, 4), 'amount_cents')));
        $this->assertSame($plan, $this->plan($rows));
    }

    public function test_empty_weeks_do_not_consume_cap_and_historical_reservation_is_immutable(): void
    {
        $closed = [
            'period_start' => '2026-07-15', 'period_end' => '2026-07-21',
            'payday' => '2026-07-23', 'show_id' => 8, 'streamer_id' => 1,
            'amount_cents' => 25000,
        ];
        $rows = [
            $this->show('2026-07-15', '2026-07-21', '2026-07-15', 7, 2),
            $this->show('2026-07-22', '2026-07-28', '2026-07-22', 9, 1),
        ];
        $plan = $this->plan($rows, [$closed]);

        $this->assertSame([8, 9], array_column($plan, 'show_id'));
        $this->assertTrue($plan[0]['locked']);
        $this->assertFalse($plan[1]['locked']);
        $this->assertSame(50000, array_sum(array_column($plan, 'amount_cents')));
    }

    public function test_cap_is_an_amount_as_well_as_a_count_and_never_prorates(): void
    {
        $rows = [
            $this->show('2026-07-01', '2026-07-07', '2026-07-01', 1, 1),
            $this->show('2026-07-08', '2026-07-14', '2026-07-08', 2, 2),
            $this->show('2026-07-15', '2026-07-21', '2026-07-15', 3, 1),
        ];
        $plan = $this->plan($rows, [], 40000);

        $this->assertSame([1, 2], array_column($plan, 'show_id'));
        $this->assertSame(80000, array_sum(array_column($plan, 'amount_cents')));
    }

    public function test_activation_does_not_backfill_existing_partial_week(): void
    {
        $rows = [
            $this->show('2026-05-27', '2026-06-02', '2026-06-01', 1, 1),
            $this->show('2026-06-03', '2026-06-09', '2026-06-03', 2, 1),
        ];
        $this->assertSame([2], array_column($this->plan($rows), 'show_id'));
    }

    public function test_overlapping_periods_are_not_allocated_twice(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->plan([
            $this->show('2026-07-01', '2026-07-07', '2026-07-01', 1, 1),
            $this->show('2026-07-07', '2026-07-13', '2026-07-07', 2, 2),
        ]);
    }

    public function test_finalized_zero_cap_decision_cannot_consume_a_newly_increased_cap(): void
    {
        $locked = [
            ['period_start'=>'2026-07-01','period_end'=>'2026-07-07','payday'=>'2026-07-09',
                'show_id'=>10,'streamer_id'=>1,'amount_cents'=>25000],
            ['period_start'=>'2026-07-08','period_end'=>'2026-07-14','payday'=>'2026-07-16',
                'show_id'=>20,'streamer_id'=>2,'amount_cents'=>0],
        ];
        $shows = [
            $this->show('2026-07-08','2026-07-14','2026-07-08',19,1),
            $this->show('2026-07-15','2026-07-21','2026-07-15',30,2),
        ];
        $plan = $this->plan($shows, $locked, 25000, 2, 50000);
        $this->assertSame([10,20,30], array_column($plan,'show_id'));
        $this->assertSame([25000,0,25000], array_column($plan,'amount_cents'));
        $this->assertSame([true,true,false],array_column($plan,'locked'));
    }
}
