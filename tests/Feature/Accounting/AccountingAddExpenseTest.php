<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Quick "Add expense" entry on the Expenses page. All figures are invented fixtures. */
class AccountingAddExpenseTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.owner_email' => 'owner@example.com']);
        $this->business = Business::create(['name' => 'Expense business']);
    }

    private function owner(): User
    {
        return User::where('email', 'owner@example.com')->first() ?? User::factory()->create(['email' => 'owner@example.com']);
    }

    private function record(): object
    {
        return DB::table('accounting_monthly_expenses')->where('business_id', $this->business->id)->where('month', '2026-11-01')->first();
    }

    public function test_expenses_page_offers_add_expense(): void
    {
        $this->actingAs($this->owner())->get(route('filament.admin.pages.accounting-expenses'))
            ->assertOk()->assertSee('+ Add expense')->assertSee(route('accounting.expenses.add'), false)->assertSee('Salaries Included');
    }

    public function test_add_expense_creates_the_month_through_existing_validation(): void
    {
        $this->actingAs($this->owner())->post(route('accounting.expenses.add'), [
            'business_id' => $this->business->id, 'month' => '2026-11', 'category' => 'other_expenses',
            'description' => 'Packing tape', 'amount' => '12.50',
        ])->assertRedirect(route('filament.admin.pages.accounting-expenses', ['business' => $this->business->id, 'month' => '2026-11']))
            ->assertSessionHas('status', 'Expense added to November 2026.');

        $row = $this->record();
        $this->assertEquals(12.5, $row->other_expenses);
        $this->assertEquals(0, $row->covered_salaries);
        // MySQL stores JSON object keys in its own order. Keep strict
        // values/types and list cardinality without depending on key order.
        $items = json_decode($row->items, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $items);
        ksort($items[0]);
        $this->assertSame(['amount' => '12.50', 'category' => 'other_expenses', 'description' => 'Packing tape'], $items[0]);
        $this->assertSame('Expense added from the Expenses page', $row->notes);
        $this->assertSame($this->owner()->id, (int) $row->updated_by);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'accounting', 'description' => 'Monthly expense totals updated']);
    }

    public function test_add_expense_keeps_existing_entries_mapping_and_notes(): void
    {
        $owner = $this->owner();
        DB::table('accounting_monthly_expenses')->insert([
            'business_id' => $this->business->id, 'month' => '2026-11-01', 'covered_salaries' => 100, 'covered_expenses' => 0,
            'other_salaries' => 0, 'other_expenses' => 25, 'notes' => 'Original entry', 'updated_by' => $owner->id,
            'payroll_selection' => json_encode(['hourly' => 'covered_salaries']),
        ]);

        $this->actingAs($owner)->post(route('accounting.expenses.add'), [
            'business_id' => $this->business->id, 'month' => '2026-11', 'category' => 'covered_expenses',
            'description' => 'Studio lights', 'amount' => '40', 'note' => 'Invoice 7',
        ])->assertRedirect();

        $row = $this->record();
        $this->assertEquals(100, $row->covered_salaries);
        $this->assertEquals(40, $row->covered_expenses);
        $this->assertEquals(25, $row->other_expenses);
        $this->assertCount(3, json_decode($row->items, true));
        $this->assertStringContainsString('(previously recorded total)', $row->items);
        $this->assertSame("Original entry\nInvoice 7", $row->notes);
        $this->assertSame(['hourly' => 'covered_salaries'], json_decode($row->payroll_selection, true));

        // A second entry adds to the itemized month without touching the others.
        $this->post(route('accounting.expenses.add'), [
            'business_id' => $this->business->id, 'month' => '2026-11', 'category' => 'covered_expenses',
            'description' => 'Backdrop', 'amount' => '10.25',
        ])->assertRedirect();
        $this->assertEquals(50.25, $this->record()->covered_expenses);
        $this->assertCount(4, json_decode($this->record()->items, true));
    }

    public function test_add_expense_rejects_invalid_input(): void
    {
        $this->actingAs($this->owner())->from(route('filament.admin.pages.accounting-expenses'))->post(route('accounting.expenses.add'), [
            'business_id' => $this->business->id, 'month' => 'November', 'category' => 'snacks', 'description' => '', 'amount' => '-3',
        ])->assertRedirect(route('filament.admin.pages.accounting-expenses'))
            ->assertSessionHasErrorsIn('quick', ['month', 'category', 'description', 'amount']);
        $this->assertDatabaseCount('accounting_monthly_expenses', 0);
    }

    public function test_add_expense_is_refused_without_expense_access(): void
    {
        $payload = ['business_id' => $this->business->id, 'month' => '2026-11', 'category' => 'other_expenses', 'description' => 'Tape', 'amount' => '1'];
        $this->actingAs(User::factory()->create())->post(route('accounting.expenses.add'), $payload)->assertForbidden();

        $accountant = User::factory()->create();
        $accountant->assignRole(User::ACCOUNTING_ROLE);
        $accountant->accountingBusinesses()->attach($this->business);
        $response = $this->actingAs($accountant)->post(route('accounting.expenses.add'), $payload);
        $this->assertContains($response->status(), [302, 403]);
        $this->assertDatabaseCount('accounting_monthly_expenses', 0);
    }
}
