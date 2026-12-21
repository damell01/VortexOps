<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use App\Services\AccountingProfitReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Overview and per-streamer records of the accounting center. All figures are invented fixtures. */
class AccountingCenterTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.owner_email' => 'owner@example.com']);
        \App\Models\Setting::set('enabled_admin_modules', json_encode(['streams', 'payouts', 'reporting']));
        \App\Support\AdminModules::flushMemo();
        $this->business = Business::create(['name' => 'Center business']);
    }

    private function owner(): User
    {
        return User::where('email', 'owner@example.com')->first() ?? User::factory()->create(['email' => 'owner@example.com']);
    }

    private function accountant(?Business $business = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(User::ACCOUNTING_ROLE);
        $user->accountingBusinesses()->attach($business ?? $this->business);

        return $user;
    }

    /** A finalized profit-share show line: earnings, recorded cost, burden and hours on the payout. */
    private function show(Streamer $streamer, string $date, string $title, float $earnings, float $cost, float $burden, float $hours, float $payout, ?int $batch = null): Show
    {
        $show = Show::withoutEvents(fn () => Show::create([
            'title' => $title, 'show_date' => $date, 'status' => 'reconciled', 'is_operational' => true,
            'completed_earnings' => $earnings, 'whatnot_net' => $earnings, 'gross_revenue' => $earnings + 50,
            'show_duration' => (int) ($hours * 60),
        ]));
        $show->streamers()->attach($streamer, ['is_primary' => true]);
        $batch ??= DB::table('weekly_payout_batches')->insertGetId([
            'business_id' => $this->business->id, 'week_start' => $date, 'week_end' => $date, 'status' => 'finalized',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payouts')->insert([
            'streamer_id' => $streamer->id, 'show_id' => $show->id, 'weekly_payout_batch_id' => $batch,
            'payout_type' => 'profit_share', 'gross_show_revenue' => $earnings, 'product_cost' => $cost,
            'burden_amount' => $burden, 'hours_worked' => $hours, 'shipments_count' => 12,
            'calculated_payout' => $payout, 'loan_repayment_deducted' => 5, 'ledger_charges_deducted' => 2,
            'tips_included' => 0, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $show;
    }

    private function fixture(): array
    {
        $alpha = Streamer::create(['name' => 'Alpha Host', 'business_id' => $this->business->id]);
        $beta = Streamer::create(['name' => 'Beta Host', 'business_id' => $this->business->id]);
        $first = $this->show($alpha, '2026-11-03', 'Alpha opening night', 1000, 400, 100, 4, 50);
        $this->show($alpha, '2026-11-10', 'Alpha second show', 800, 300, 80, 3, 40);
        $this->show($beta, '2026-11-05', 'Beta only show', 600, 200, 60, 2, 30);

        return compact('alpha', 'beta', 'first');
    }

    private function url(array $query): string
    {
        return route('filament.admin.pages.accounting-reports', $query + ['business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30']);
    }

    public function test_overview_renders_business_totals_and_streamer_comparison(): void
    {
        ['alpha' => $alpha] = $this->fixture();

        $response = $this->actingAs($this->owner())->get($this->url(['report' => 'overview']))->assertOk()
            ->assertSee('Revenue breakdown')->assertSee('Streamer comparison')->assertSee('Profit / Loss by month')
            ->assertSee('Alpha Host')->assertSee('Beta Host');
        // Gross 2,400 − cost 900 − burden 240 = Net Rev 1,260; compensation 3 × (payout + 5 + 2) = 141; Bus Rev 1,119.
        $response->assertSee('$2,400.00')->assertSee('$1,260.00')->assertSee('$141.00')->assertSee('$1,119.00');
        $response->assertSee(route('filament.admin.pages.accounting-reports', ['report' => 'streamer', 'streamer' => $alpha->id, 'business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30']));

        $this->actingAs($this->accountant())->get($this->url(['report' => 'overview']))->assertOk()->assertSee('Alpha Host');
    }

    public function test_center_pages_are_refused_without_accounting_access(): void
    {
        ['alpha' => $alpha] = $this->fixture();
        $streamerUser = User::factory()->create();
        $streamerUser->assignRole(Role::findOrCreate('streamer', 'web'));
        $ordinary = User::factory()->create();
        $outsider = $this->accountant(Business::create(['name' => 'Other business']));

        foreach ([$streamerUser, $ordinary] as $user) {
            $this->actingAs($user)->get($this->url(['report' => 'overview']))->assertForbidden();
            $this->actingAs($user)->get($this->url(['report' => 'streamer', 'streamer' => $alpha->id]))->assertForbidden();
            $this->actingAs($user)->get(route('accounting.streamers.download', ['streamer' => $alpha->id, 'business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30']))->assertForbidden();
        }
        // An accountant of another business cannot open this business's overview or streamer records.
        $this->actingAs($outsider)->get($this->url(['report' => 'overview']))->assertForbidden();
        $this->actingAs($outsider)->get($this->url(['report' => 'streamer', 'streamer' => $alpha->id]))->assertForbidden();
        $this->actingAs($outsider)->get(route('accounting.streamers.download', ['streamer' => $alpha->id, 'business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30']))->assertForbidden();
        // Their own business has no record for this streamer.
        $this->actingAs($outsider)->get(route('filament.admin.pages.accounting-reports', ['report' => 'streamer', 'streamer' => $alpha->id, 'from' => '2026-11-01', 'until' => '2026-11-30']))->assertNotFound();
    }

    public function test_streamer_page_lists_only_that_streamers_records(): void
    {
        ['alpha' => $alpha, 'beta' => $beta] = $this->fixture();
        $loan = \App\Models\StreamerLoan::create(['streamer_id' => $beta->id, 'original_amount' => 70, 'remaining_balance' => 70, 'weekly_repayment' => 10, 'status' => 'active', 'label' => 'Beta advance']);

        foreach ([$this->owner(), $this->accountant()] as $user) {
            $this->actingAs($user)->get($this->url(['report' => 'streamer', 'streamer' => $alpha->id]))->assertOk()
                ->assertSee('Alpha opening night')->assertSee('Alpha second show')
                ->assertDontSee('Beta only show')->assertDontSee('Beta advance')
                ->assertSee('$1,800.00') // Alpha's Gross Rev only.
                ->assertDontSee('$2,400.00');
        }
        $this->actingAs($this->owner())->get($this->url(['report' => 'streamer', 'streamer' => $beta->id]))->assertOk()
            ->assertSee('Beta only show')->assertSee('Beta advance')->assertDontSee('Alpha opening night');

        $csv = $this->get(route('accounting.streamers.download', ['streamer' => $alpha->id, 'business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30']))
            ->assertOk()->streamedContent();
        $this->assertStringStartsWith('Date,Channel,Show,"Hours Streamed",Shipments,"Gross Rev","Product Cost","Burden Rate","Net Rev",Compensation,"Bus Rev",Status', $csv);
        $this->assertStringContainsString('Alpha opening night', $csv);
        $this->assertStringNotContainsString('Beta only show', $csv);
        $this->assertNotNull($loan);
    }

    public function test_streamer_index_lists_every_streamer_of_the_business(): void
    {
        $this->fixture();
        Streamer::create(['name' => 'Gamma No Shows', 'business_id' => $this->business->id]);
        Streamer::create(['name' => 'Elsewhere Host', 'business_id' => Business::create(['name' => 'Elsewhere'])->id]);

        $this->actingAs($this->owner())->get($this->url(['report' => 'streamer']))->assertOk()
            ->assertSee('Alpha Host')->assertSee('Beta Host')->assertSee('Gamma No Shows')->assertDontSee('Elsewhere Host');
    }

    public function test_show_breakdown_matches_the_figures_shown(): void
    {
        ['alpha' => $alpha, 'first' => $first] = $this->fixture();

        $this->actingAs($this->owner())->get($this->url(['report' => 'streamer', 'streamer' => $alpha->id, 'show' => $first->id]))->assertOk()
            ->assertSee('How this show was calculated')
            ->assertSee('Completed Whatnot earnings')
            ->assertSee('$1,000.00 − $400.00 − $100.00', false)
            ->assertSee('$50.00 + $5.00 + $2.00 − $0.00', false)
            ->assertSee('$500.00 − $57.00', false)
            ->assertSee('$443.00');

        // Every line's breakdown adds up to the workbook's own row for that streamer and month.
        $service = app(AccountingProfitReport::class);
        $lines = $service->lines($this->business->id, '2026-11-01', '2026-11-30');
        $rows = $service->between($this->business->id, '2026-11-01', '2026-11-30')->reject(fn ($row) => $row->streamer === 'Total');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $mine = $lines->where('streamer_id', $row->streamer_id);
            foreach (['gross' => 'gross_show_revenue', 'cost' => 'product_cost', 'burden' => 'burden_amount', 'basis' => 'net_revenue_basis', 'compensation' => 'compensation', 'business' => 'business', 'hours' => 'hours_worked'] as $column => $field) {
                $this->assertEqualsWithDelta($row->$column, $mine->sum($field), 0.001, $column);
            }
            foreach ($mine as $line) {
                $this->assertEqualsWithDelta($line->net_revenue_basis, $line->gross_show_revenue - $line->product_cost - $line->burden_amount, 0.001);
                $this->assertEqualsWithDelta($line->compensation, $line->direct->sum('amount'), 0.001);
                $this->assertEqualsWithDelta($line->business, $line->net_revenue_basis - $line->compensation, 0.001);
                $this->assertSame([], $line->incomplete);
            }
            // The documented rules hold for the row itself.
            foreach (AccountingProfitReport::FORMULAS as $column => $formula) {
                if (!isset($formula['terms'])) continue;
                $this->assertEqualsWithDelta($row->$column, collect($formula['terms'])->sum(fn ($term) => $term[0] * $row->{$term[1]}), 0.001, $column);
            }
        }
    }

    public function test_accounting_login_can_export_the_same_pay_components_and_streamer_lines(): void
    {
        ['alpha' => $alpha] = $this->fixture();
        $user = User::factory()->create();
        $user->assignRole(User::ACCOUNTING_ROLE);
        $user->accountingBusinesses()->attach($this->business);
        $this->actingAs($user);
        $url = fn ($sheet) => route('accounting.workbook', [
            'sheet' => $sheet, 'business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30',
        ]);
        $lines = $this->getJson($url('streamer'))->assertOk()->json('rows');
        $this->assertCount(3, $lines);
        $this->assertEquals($alpha->id, $lines[0]['streamer_id']);
        $this->assertEquals(443, $lines[0]['business']);
        $this->assertArrayNotHasKey('snapshot', $lines[0]);

        $pay = $this->getJson($url('payroll'))->assertOk()->json('rows.0');
        $file = tempnam(sys_get_temp_dir(), 'workbook');
        try {
            file_put_contents($file, $this->get($url('xlsx'))->assertOk()->streamedContent());
            $book = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($file);
            foreach (['Sales', 'Payroll', 'Loans', 'Streamer detail'] as $name) {
                $this->assertNotNull($book->getSheetByName($name));
            }
            $sheet = $book->getSheetByName('Payroll')->toArray(null, false, false);
            $row = array_combine($sheet[1], $sheet[2]);
            foreach (['Sales pay'=>'sales_pay', 'Tips'=>'tips_pay', 'Profit share'=>'profit_share_pay', 'Other pay'=>'other_pay'] as $label => $key) {
                $this->assertEquals($pay[$key], $row[$label]);
            }
            $this->assertEquals(57, $pay['profit_share_pay']);
        } finally {
            unlink($file);
        }
    }

    public function test_workbook_cell_formulas_reproduce_every_calculated_value(): void
    {
        $this->fixture();
        DB::table('accounting_monthly_expenses')->insert([
            'business_id' => $this->business->id, 'month' => '2026-11-01', 'covered_salaries' => 10, 'covered_expenses' => 20,
            'other_salaries' => 30, 'other_expenses' => 40, 'notes' => 'Fixture', 'updated_by' => $this->owner()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->owner());
        $checked = 0;
        foreach (['profit', 'expenses', 'payroll', 'sales'] as $sheet) {
            $json = $this->getJson(route('accounting.workbook', ['sheet' => $sheet, 'business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30']))
                ->assertOk()->json();
            $this->assertSame(\App\Http\Controllers\AccountingWorkbookController::formulas($sheet), $json['formulas']);
            $this->assertNotEmpty($json['rows']);
            foreach ($json['formulas'] as $key => $formula) {
                $this->assertNotEmpty($formula['rule'], "$sheet.$key has a rule");
                foreach ($json['rows'] as $row) {
                    if (! array_key_exists($key, $row) || $row[$key] === null) {
                        continue;
                    }
                    if (isset($formula['terms'])) {
                        $expected = array_sum(array_map(fn ($t) => $t[0] * (float) ($row[$t[1]] ?? 0), $formula['terms']));
                    } elseif (isset($formula['ratio'])) {
                        [$top, $bottom, $times] = $formula['ratio'];
                        if (empty($row[$bottom])) {
                            continue;
                        }
                        $expected = $row[$top] / $row[$bottom] * $times;
                    } elseif (isset($formula['pick'])) {
                        $expected = collect($formula['pick'])->map(fn ($k) => $row[$k] ?? null)->first(fn ($v) => $v !== null);
                    } else {
                        continue;
                    }
                    $this->assertEqualsWithDelta($expected, $row[$key], 0.01, "$sheet.$key follows its stated formula");
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(20, $checked);
    }

    public function test_csv_downloads_carry_only_the_worksheet_columns(): void
    {
        $this->fixture();
        $this->actingAs($this->accountant());
        $params = ['business' => $this->business->id, 'from' => '2026-11-01', 'until' => '2026-11-30'];

        $profit = $this->get(route('accounting.reports.download', ['report' => 'profit'] + $params))->assertOk()->streamedContent();
        $header = str_getcsv(strtok($profit, "\n"), escape: '');
        $this->assertContains('Bus Rev', $header);
        $this->assertNotContains('Recorded lines', $header);
        $this->assertNotContains('Incomplete lines', $header);
        $this->assertStringContainsString('Alpha Host', $profit);

        $payroll = $this->get(route('accounting.reports.download', ['report' => 'payroll'] + $params))->assertOk()->streamedContent();
        $header = str_getcsv(strtok($payroll, "\n"), escape: '');
        $this->assertContains('Recorded net payout', $header);
        $this->assertNotContains('Pay run', $header);
        $this->assertNotContains('Included tips', $header);

        // Excel keeps every column.
        $this->get(route('accounting.reports.download', ['report' => 'profit', 'format' => 'xlsx'] + $params))->assertOk()->assertDownload('accounting-profit.xlsx');
    }
}
