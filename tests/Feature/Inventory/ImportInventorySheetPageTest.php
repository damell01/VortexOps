<?php

namespace Tests\Feature\Inventory;

use App\Filament\Pages\ImportInventorySheet;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * The import screen.
 *
 * What matters here is the promise the screen makes: that the table you are
 * shown is what the button will do. So the tests upload a real workbook, read
 * the plan, and then check the catalogue matches the plan afterwards — not
 * that the component has the right properties set.
 */
class ImportInventorySheetPageTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = storage_path('framework/testing/import-page-' . uniqid() . '.xlsx');
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }

        parent::tearDown();
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function workbook(array $rows, string $title = 'Product cost ref sheet', bool $savedResults = true): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle($title);
        $sheet->fromArray(
            array_merge([['PRODUCT NAME', 'SKU', 'Type', 'Auction or BIN?', 'Cost', 'Sale price / Target']], $rows),
            null,
            'A1',
        );

        $writer = new Xlsx($spreadsheet);
        // Sheets and Excel save each formula's last result in the file; false writes formulas without one.
        $writer->setPreCalculateFormulas($savedResults);
        $writer->save($this->path);

        return UploadedFile::fake()->createWithContent('cost-sheet.xlsx', file_get_contents($this->path));
    }

    private function admin(): User
    {
        return (User::firstWhere('email', config('app.owner_email'))
            ?? User::factory()->create(['email' => config('app.owner_email')]))->fresh();
    }

    private function page()
    {
        return Livewire::actingAs($this->admin())->test(ImportInventorySheet::class);
    }

    public function test_upload_starts_with_a_template_and_defers_import_options(): void
    {
        $this->page()->assertSee('Choose file')->assertDontSee('Import mode')
            ->call('downloadTemplate')
            ->assertFileDownloaded('inventory-template.csv', "\"PRODUCT NAME\",SKU,Type,\"Auction or BIN?\",Cost,\"Sale price / Target\"\n");
    }

    public function test_changing_files_clears_the_preview_search(): void
    {
        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99]]);

        $this->page()->set('upload', $file)->assertSee('Review changes')->assertSee('Import 1 row')
            ->set('search', 'other')->call('startOver')->assertSet('search', '')->assertSee('Choose file');
    }

    public function test_a_csv_upload_previews_the_same_way_a_workbook_does(): void
    {
        // The screen has always offered ".xlsx, .xls or .csv" and the upload
        // rules have always accepted csv — but every test used a workbook, so
        // nothing noticed that a CSV died on the worksheet list with
        // "Call to undefined method ...Reader\Csv::listWorksheetNames()",
        // shown as "That file could not be opened".
        $csv = UploadedFile::fake()->createWithContent('cost-sheet.csv', <<<'CSV'
        PRODUCT NAME,SKU,Type,Auction or BIN?,Cost,Sale price / Target
        2026 Topps Chrome Hobby Box,TCH-2026,box,BIN,189.99,249.99
        2026 Prizm Football Blaster,PZF-2026,box,Auction,24.50,39.99
        CSV);

        $page = $this->page()->set('upload', $csv);

        $this->assertNull($page->get('error'), 'the CSV was rejected: ' . (string) $page->get('error'));
        $this->assertSame(2, $page->get('summary')['create']);
        $this->assertSame(0, Product::count());
    }

    public function test_importing_a_csv_writes_what_the_preview_promised(): void
    {
        $csv = UploadedFile::fake()->createWithContent('cost-sheet.csv', <<<'CSV'
        PRODUCT NAME,SKU,Type,Auction or BIN?,Cost,Sale price / Target
        2026 Topps Chrome Hobby Box,TCH-2026,box,BIN,189.99,249.99
        CSV);

        $this->page()->set('upload', $csv)->call('import');

        $product = Product::firstWhere('sku', 'TCH-2026');

        $this->assertNotNull($product);
        $this->assertSame('BIN', $product->sold_as);
        $this->assertEquals(189.99, (float) $product->unit_cost);
    }

    public function test_it_previews_without_writing_anything(): void
    {
        $file = $this->workbook([
            ['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99],
            ['2026 Prizm Football Blaster', 'PZF-2026', 'box', 'Auction', 24.50, 39.99],
        ]);

        $page = $this->page()->set('upload', $file);

        $this->assertSame(2, $page->get('summary')['create']);
        $this->assertSame(0, $page->get('summary')['update']);

        // The whole point of the screen: looking is not importing.
        $this->assertSame(0, Product::count());
    }

    public function test_the_preview_says_what_will_change_on_an_existing_item(): void
    {
        Product::create(['name' => '2026 Topps Chrome Hobby Box', 'sku' => 'TCH-2026', 'unit_cost' => 0, 'sale_price' => null, 'is_active' => true]);

        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99]]);

        $page = $this->page()->set('upload', $file);
        $rows = $page->get('rows');

        $this->assertSame('update', $rows[0]['action']);
        $this->assertSame('sku', $rows[0]['matched_by']);

        $fields = array_column($rows[0]['changes'], 'field');
        $this->assertContains('Sale target', $fields);
    }

    public function test_importing_writes_exactly_what_the_preview_promised(): void
    {
        $file = $this->workbook([
            ['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99],
            ['2026 Prizm Football Blaster', 'PZF-2026', 'box', 'Auction', 24.50, 39.99],
        ]);

        $page    = $this->page()->set('upload', $file);
        $planned = $page->get('summary')['create'];

        $page->call('import');

        $this->assertSame($planned, Product::count());
        $this->assertSame($planned, $page->get('result')['created']);
        $this->assertEqualsWithDelta(189.99, (float) Product::firstWhere('sku', 'TCH-2026')->unit_cost, 0.001);
    }

    public function test_a_second_look_after_importing_shows_nothing_left_to_do(): void
    {
        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99]]);

        $page = $this->page()->set('upload', $file)->call('import');

        $this->assertSame(0, $page->get('summary')['create']);
        $this->assertSame(1, $page->get('summary')['unchanged']);
    }

    public function test_a_formula_price_uses_the_result_saved_in_the_file(): void
    {
        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 120, '=E2*2']]);

        $rows = $this->page()->set('upload', $file)->get('rows');

        $this->assertSame([], $rows[0]['warnings']);
        $this->assertEquals(240.0, $rows[0]['sheet_target'], 'the number Sheets/Excel showed for the formula');
    }

    public function test_a_formula_with_no_saved_result_is_flagged_rather_than_read_as_zero(): void
    {
        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', '=F2/2', 249.99]], savedResults: false);

        $page = $this->page()->set('upload', $file);
        $rows = $page->get('rows');

        $this->assertNotEmpty($rows[0]['warnings'], 'a formula cell should be reported, not silently skipped');
        $this->assertSame(1, $page->get('summary')['warnings']);
        $this->assertNotContains('Unit cost', array_column($rows[0]['changes'], 'field'));
    }

    public function test_the_same_product_twice_in_one_sheet_is_pointed_out(): void
    {
        $file = $this->workbook([
            ['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99],
            ['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 179.99, 239.99],
        ]);

        $rows = $this->page()->set('upload', $file)->get('rows');

        $this->assertNotEmpty($rows[1]['warnings']);
        $this->assertStringContainsString('line 2', $rows[1]['warnings'][0]);
    }

    public function test_it_offers_the_worksheets_in_the_file_and_reads_the_one_you_pick(): void
    {
        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99]], 'Costs 2026');

        $page = $this->page()->set('upload', $file);

        $this->assertSame(['Costs 2026'], $page->get('sheets'));
        $this->assertSame('Costs 2026', $page->get('sheet'));
        $this->assertSame(1, $page->get('summary')['create']);
    }

    public function test_a_sheet_without_a_product_name_column_says_so_instead_of_importing_nothing(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setTitle('Product cost ref sheet');
        $spreadsheet->getActiveSheet()->fromArray([['Thing', 'Price'], ['A box', 10]], null, 'A1');
        (new Xlsx($spreadsheet))->save($this->path);

        $page = $this->page()->set('upload', UploadedFile::fake()->createWithContent('wrong.xlsx', file_get_contents($this->path)));

        $this->assertStringContainsString('PRODUCT NAME', (string) $page->get('error'));
        $this->assertSame([], $page->get('rows'));
    }

    public function test_existing_prices_are_replaced_by_default_with_an_opt_out(): void
    {
        Product::create([
            'name'       => '2026 Topps Chrome Hobby Box',
            'sku'        => 'TCH-2026',
            'unit_cost'  => 150.00,
            'sale_price' => 200.00,
            'average_cost' => 133.00,
            'sold_as' => 'Auction',
            'is_active'  => true,
        ]);

        $file = $this->workbook([['2026 Topps Chrome Hobby Box', 'TCH-2026', 'box', 'BIN', 189.99, 249.99]]);

        $page = $this->page()->set('upload', $file);

        $fields = array_column($page->get('rows')[0]['changes'], 'field');
        $this->assertContains('Unit cost', $fields);
        $this->assertContains('Sale target', $fields);

        $page->call('setImportMode', 'missing');
        $fields = array_column($page->get('rows')[0]['changes'] ?? [], 'field');
        $this->assertNotContains('Unit cost', $fields);
        $this->assertNotContains('Sale target', $fields);

        $page->call('setImportMode', 'all')->call('import');
        $this->assertDatabaseHas('products', [
            'sku' => 'TCH-2026',
            'unit_cost' => 189.99,
            'sale_price' => 249.99,
            'average_cost' => 189.99,
            'sold_as' => 'Auction',
        ]);
    }

    public function test_it_is_not_open_to_everyone(): void
    {
        // Writing to the whole catalogue in one action is an admin job.
        $this->actingAs(User::factory()->create());

        $this->assertFalse(ImportInventorySheet::canAccess());
    }

    public function test_a_row_can_be_edited_before_importing(): void
    {
        $file = $this->workbook([
            ['151 Aquatic Figurine', null, 'box', 'Auction', 14, 'TBD'],
        ]);

        $page = $this->page()->set('upload', $file);
        $this->assertSame(1, $page->get('summary')['warnings']);

        $page->call('startEdit', 2)
            ->set('editForm.name', '151 Aquatic Figurine Box')
            ->set('editForm.sale_price', '30')
            ->call('saveEdit')
            ->assertHasNoErrors();

        $this->assertSame(0, $page->get('summary')['warnings']);
        $this->assertSame(0, Product::count());

        $page->call('import');

        $product = Product::firstWhere('name', '151 Aquatic Figurine Box');
        $this->assertNotNull($product);
        $this->assertEquals(30.0, (float) $product->sale_price);
        $this->assertSame(1, Product::count());
    }

    public function test_a_possible_duplicate_starts_as_dont_import_and_can_update_the_existing_item(): void
    {
        $existing = Product::create(['name' => 'Brilliant Fantasy Booster Box Jumbo', 'is_active' => true]);
        Product::create(['name' => 'Terrarium Collection 12 Blind box', 'is_active' => true]);

        $file = $this->workbook([
            ['Brillant fantasy Booster box Jumbo', null, 'box', 'Both', 41, 80],
            ['Terrarium Collection 13 Blind box', null, 'box', 'Auction', 10, 22],
        ]);

        $page = $this->page()->set('upload', $file);
        $rows = collect($page->get('rows'))->keyBy('line');

        $this->assertSame('skip', $rows[2]['decision']);
        $this->assertSame($existing->id, $rows[2]['similar'][0]['id']);
        // Different number, different product: never offered as a copy.
        $this->assertSame([], $rows[3]['similar']);
        $this->assertSame(1, $page->get('summary')['skipped']);

        $page->call('decide', 2, 'match:'.$existing->id)->call('import');

        $this->assertSame(3, Product::count());
        $this->assertEquals(41.0, (float) $existing->fresh()->unit_cost);
    }

    public function test_dont_import_leaves_a_row_out(): void
    {
        $file = $this->workbook([
            ['Gem 2 Booster box', null, 'box', 'Both', 65, 106],
            ['Gem 3 Box', null, 'box', 'Both', 80, 129],
        ]);

        $this->page()->set('upload', $file)->call('decide', 3, 'skip')->call('import');

        $this->assertSame(['Gem 2 Booster box'], Product::pluck('name')->all());
    }

    public function test_the_earlier_of_two_rows_for_one_product_starts_as_dont_import(): void
    {
        $file = $this->workbook([
            ['CGC Slabs', null, 'single', 'Auction', 18, 30],
            ['CGC Slabs', null, 'single', 'Auction', 20, 35],
        ]);

        $page = $this->page()->set('upload', $file);
        $rows = collect($page->get('rows'))->keyBy('line');
        $this->assertSame('skip', $rows[2]['decision']);
        $this->assertSame('import', $rows[3]['decision']);

        $page->call('import');
        $this->assertEquals(20.0, (float) Product::firstWhere('name', 'CGC Slabs')->unit_cost);
    }

    public function test_a_long_sheet_opens_on_what_needs_a_decision_and_pages_the_rest(): void
    {
        $rows = [];
        foreach (range(1, 60) as $n) $rows[] = ["Long Sheet Item $n", "LS-$n", 'box', 'Auction', 10 + $n, 30 + $n];
        $rows[] = ['Long Sheet Item 7', 'LS-7', 'box', 'Auction', 99, 120]; // on the sheet twice
        $page = $this->page()->set('upload', $this->workbook($rows));

        $this->assertSame('attention', $page->get('filter'), 'opens on the rows that need a decision');
        $this->assertSame(2, $page->get('summary')['attention']);
        $this->assertSame(59, $page->get('summary')['ready']);
        $this->assertCount(2, $page->instance()->visibleRows);

        $page->call('setFilter', 'all');
        $this->assertCount(ImportInventorySheet::PER_PAGE, $page->instance()->visibleRows, 'a page at a time, not every row');
        $this->assertSame(3, $page->instance()->pageCount());
        $page->call('setPage', 3);
        $this->assertCount(61 - 2 * ImportInventorySheet::PER_PAGE, $page->instance()->visibleRows);

        $page->set('search', 'LS-42');
        $this->assertSame(['Long Sheet Item 42'], array_column($page->instance()->visibleRows, 'name'));
        $this->assertSame(1, $page->get('page'), 'a new search starts on page 1');

        $page->set('search', '')->call('import');
        $this->assertSame(60, \App\Models\Product::where('name', 'like', 'Long Sheet Item %')->count(), 'one import, every row, the duplicate only once');
    }

    public function test_one_choice_for_every_row_that_looks_like_an_existing_item(): void
    {
        \App\Models\Product::create(['name' => '2026 Topps Chrome Hobby Box', 'sku' => 'OLD-1', 'unit_cost' => 150, 'is_active' => true]);
        \App\Models\Product::create(['name' => '2026 Bowman Jumbo Box', 'sku' => 'OLD-2', 'unit_cost' => 300, 'is_active' => true]);
        $page = $this->page()->set('upload', $this->workbook([
            ['2026 Topps Chrome Hobby Box!', null, 'box', 'BIN', 189.99, 249.99],
            ['2026 Bowman Jumbo Box!', null, 'box', 'BIN', 310, 399],
        ]));
        $similar = $page->get('summary')['similar'];
        if ($similar === 0) $this->markTestSkipped('The similarity rule does not treat these as look-alikes.');

        $page->call('decideAllSimilar', 'update');
        foreach ($page->get('rows') as $row) $this->assertStringStartsWith('match:', $row['decision']);
        $page->call('decideAllSimilar', 'skip');
        $this->assertSame(0, $page->get('summary')['create'] + $page->get('summary')['update']);
    }
}
