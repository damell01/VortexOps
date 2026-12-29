<?php

namespace Tests\Feature\Payroll;

use App\Filament\Pages\PaymentStructures;
use App\Models\Business;
use App\Models\Setting;
use App\Models\Streamer;
use App\Models\User;
use App\Support\InventoryRepurchaseTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SharedWeeklyBurdenActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.owner_email' => 'owner@test.com']);
        $this->actingAs(User::factory()->create(['email' => 'owner@test.com']));
        $this->travelTo(now()->setDate(2026, 12, 29)->setTime(12, 0));
        Setting::set('payroll_week_start_day', '3');
    }

    private function group(bool $mixed = false): array
    {
        $vcx = Business::where('short_name','VCX')->firstOrFail();
        $estill = Business::where('short_name','Estill')->firstOrFail();
        $members = [];
        foreach ([$vcx->id, $mixed ? $estill->id : $vcx->id] as $i => $business) {
            $members[] = Streamer::create([
                'name' => 'Shared member '.($i + 1), 'business_id' => $business,
                'status' => 'active', 'member_type' => 'streamer', 'streamer_type' => 'in_house',
                'compensation_override_fields' => [],
            ]);
        }
        Setting::set(InventoryRepurchaseTransfer::IDS, json_encode(array_map(fn ($member) => $member->id, $members)));
        return $members;
    }

    private function save(Streamer $member, string $date = '2027-01-06')
    {
        return Livewire::test(PaymentStructures::class)->call('editMember', $member->id)
            ->set('member_burden_addback_enabled', true)
            ->set('member_burden_effective_from', $date)
            ->set('member_burden_addback_amount', 250)
            ->set('member_burden_monthly_cap', 1000)
            ->set('member_burden_addback_max', 4)
            ->set('member_burden_payday_offset', 2)
            ->call('saveMemberOverrides');
    }

    public function test_a_single_recipient_is_saved_then_second_recipient_is_rejected(): void
    {
        [$a,$b] = $this->group();
        $this->save($a)->assertHasNoErrors();
        $stored = json_decode((string) Setting::get('payroll_addback_streamer_'.$a->id), true);
        $this->assertSame('2027-01-06', $stored['weekly_effective_from']);
        $this->save($b)->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$b->id));
    }

    public function test_mixed_business_group_is_rejected_before_setting_write(): void
    {
        [$a] = $this->group(true);
        $this->save($a)->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$a->id));
    }

    public function test_partial_week_activation_is_rejected_before_setting_write(): void
    {
        [$a] = $this->group();
        $this->save($a, '2027-01-07')->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$a->id));
    }

    public function test_current_complete_open_week_can_be_activated_but_missing_prior_draft_cannot(): void
    {
        [$a] = $this->group();
        $this->save($a, '2026-12-16')->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$a->id));
        $this->save($a, '2026-12-23')->assertHasNoErrors();
        $stored = json_decode((string) Setting::get('payroll_addback_streamer_'.$a->id), true);
        $this->assertSame('2026-12-23', $stored['weekly_effective_from']);
    }

    public function test_earlier_existing_weekly_draft_can_be_activated(): void
    {
        [$a] = $this->group();
        $draft = \App\Models\WeeklyPayoutBatch::create([
            'business_id' => $a->business_id, 'week_start' => '2026-12-16', 'week_end' => '2026-12-22',
            'status' => 'draft', 'created_by' => auth()->id(),
        ]);
        $this->save($a, '2026-12-16')->assertHasNoErrors();
        $stored = json_decode((string) Setting::get('payroll_addback_streamer_'.$a->id), true);
        $this->assertSame('2026-12-16', $stored['weekly_effective_from']);
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_earlier_closed_week_is_not_eligible_even_without_payouts(): void
    {
        [$a] = $this->group();
        $run = \App\Models\WeeklyPayoutBatch::create([
            'business_id' => $a->business_id, 'week_start' => '2026-12-16', 'week_end' => '2026-12-22',
            'status' => 'paid', 'created_by' => auth()->id(),
        ]);
        $this->save($a, '2026-12-16')->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$a->id));
        $this->assertSame('paid', $run->fresh()->status);
    }

    public function test_earlier_draft_with_finalized_group_share_is_rejected(): void
    {
        [$a] = $this->group();
        \App\Models\WeeklyPayoutBatch::create([
            'business_id' => $a->business_id, 'kind' => 'wages',
            'week_start' => '2026-12-16', 'week_end' => '2026-12-22', 'status' => 'draft', 'created_by' => auth()->id(),
        ]);
        $share = \App\Models\WeeklyPayoutBatch::create([
            'business_id' => $a->business_id, 'kind' => 'share',
            'week_start' => '2026-12-16', 'week_end' => '2026-12-22', 'status' => 'finalized', 'created_by' => auth()->id(),
        ]);
        \App\Models\Payout::create([
            'weekly_payout_batch_id' => $share->id, 'streamer_id' => $a->id,
            'payout_type' => 'shift_share', 'calculated_payout' => 100, 'status' => 'approved',
        ]);
        $this->save($a, '2026-12-16')->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$a->id));
        $this->assertSame('finalized', $share->fresh()->status);
    }

    public function test_current_week_with_closed_group_payment_cannot_be_activated(): void
    {
        [$a] = $this->group();
        $run = \App\Models\WeeklyPayoutBatch::create([
            'business_id' => $a->business_id, 'week_start' => '2026-12-23', 'week_end' => '2026-12-29',
            'status' => 'finalized', 'created_by' => auth()->id(),
        ]);
        \App\Models\Payout::create([
            'weekly_payout_batch_id' => $run->id, 'streamer_id' => $a->id,
            'payout_type' => 'flat_rate', 'calculated_payout' => 100, 'status' => 'approved',
        ]);
        $this->save($a, '2026-12-23')->assertHasErrors(['member_burden_effective_from']);
        $this->assertNull(Setting::get('payroll_addback_streamer_'.$a->id));
    }
}
