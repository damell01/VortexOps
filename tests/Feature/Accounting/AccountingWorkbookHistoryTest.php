<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\User;
use App\Services\AccountingWorkbookHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AccountingWorkbookHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_original_worksheets_are_read_without_creating_financial_records(): void
    {
        Storage::fake('accounting_history');
        $business=Business::create(['name'=>'Historical business']);
        $other=Business::create(['name'=>'Other history business']);
        $book=new Spreadsheet;
        $book->getActiveSheet()->setTitle('Streamer detail');
        $book->getActiveSheet()->setCellValue('A3','Pay period')->setCellValue('B3','Amount')->setCellValue('A4','December')->setCellValue('B4',125.25);
        $book->createSheet()->setTitle('Refunds')->setCellValue('A3','Amount')->setCellValue('A4',-10);
        $path=tempnam(sys_get_temp_dir(),'accounting-history-');
        try {
            (new Xlsx($book))->save($path);
            $history=app(AccountingWorkbookHistory::class);
            $before=\App\Models\Payout::count();
            $history->save($business->id,new UploadedFile($path,'history.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true));
            $this->assertCount(2,$history->metadata($business->id)['sheets']);
            $this->assertNull($history->metadata($other->id));
            $view=$history->view($business->id,'Streamer detail',1);
            $this->assertSame('December',$view['rows'][3]['values'][0]);
            $this->assertSame('125.25',$view['rows'][3]['values'][1]);
            $this->assertSame($before,\App\Models\Payout::count());
        } finally {
            @unlink($path);
            $book->disconnectWorksheets();
        }
    }

    public function test_accounting_user_cannot_open_another_business_historical_workbook_or_upload(): void
    {
        Storage::fake('accounting_history');
        $this->withoutVite();
        $business=Business::create(['name'=>'Assigned history']);
        $outside=Business::create(['name'=>'Outside history']);
        $user=User::factory()->create();
        $user->assignRole(User::ACCOUNTING_ROLE);
        $user->accountingBusinesses()->attach($business);
        $this->actingAs($user)->get(route('filament.admin.pages.accounting-reports',['history'=>1,'business'=>$outside->id]))->assertForbidden();
        $this->get(route('filament.admin.pages.accounting-reports',['history'=>1,'business'=>$business->id]))->assertOk()->assertSee('No historical workbook');
        $this->post(route('accounting.history.store'),['business'=>$business->id])->assertForbidden();
    }
}
