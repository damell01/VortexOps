<?php
namespace App\Console\Commands;

use App\Services\AccountingProfitReport;
use App\Services\AccountingBusinessProfit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ReconcileAccountingWorkbook extends Command
{
    protected $signature = 'accounting:reconcile-workbook {business : Business ID} {workbook : Local VCX workbook path} {--year=2026} {--tolerance=0.01}';
    protected $description = 'Compare monthly accounting totals with cached VCX workbook values without modifying records';

    public function handle(): int
    {
        $id = (int) $this->argument('business');
        $year = (int) $this->option('year');
        $tolerance = (float) $this->option('tolerance');
        if (!DB::table('businesses')->where('id',$id)->exists() || $year < 2000 || $year > 2100 || $tolerance < 0 || !is_readable($this->argument('workbook'))) {
            $this->error('Valid business, year, tolerance and readable workbook required.');
            return self::FAILURE;
        }
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly('TotalsProfit Report');
        $book = $reader->load($this->argument('workbook'));
        $sheet = $book->getSheetByName('TotalsProfit Report');
        if (!$sheet || (int)$sheet->getCell('A6')->getValue() !== $year) {
            $this->error('Workbook sheet or reporting year does not match.');
            return self::FAILURE;
        }
        $from = "$year-01-01";
        $until = "$year-12-31";
        $rows = app(AccountingProfitReport::class)->between($id,$from,$until);
        $profit = app(AccountingBusinessProfit::class)->monthly($id,$from,$until,$rows);
        $metrics = ['B'=>'gross','C'=>'cost','D'=>'basis','E'=>'hours','F'=>'sales_hour','G'=>'business','H'=>'burden','I'=>'profit_hour','J'=>'margin'];
        $expenses = ['M'=>'covered_salaries','N'=>'other_salaries','O'=>'covered_expenses','P'=>'other_expenses','Q'=>'burden_balance','R'=>'profit'];
        $output = [];
        $differences = 0;
        $completed = 0;
        for ($month = 1; $month <= 12; $month++) {
            $key = sprintf('%04d-%02d',$year,$month);
            $row = $month+8;
            $actual = $rows->firstWhere('month',$key.' subtotal');
            $operating = $profit->firstWhere('month',$key);
            $cached = fn ($address) => $sheet->getCell($address)->getDataType() === 'f' ? $sheet->getCell($address)->getOldCalculatedValue() : $sheet->getCell($address)->getValue();
            if (!is_numeric($cached('B'.$row)) || !is_numeric($cached('E'.$row)) || (float)$cached('E'.$row)<=0) {
                $output[] = [$key,'All','—','—','—','Workbook incomplete'];
                continue;
            }
            $completed++;
            foreach ([$metrics,$expenses] as $index=>$mapping) {
                foreach ($mapping as $col=>$field) {
                    $expected = $cached($col.($row-$index));
                    $value = ($index ? $operating : $actual)?->$field;
                    if ($field === 'margin' && is_numeric($expected)) $expected = (float)$expected * 100;
                    $delta = is_numeric($expected) && is_numeric($value) ? round((float)$value-(float)$expected,4) : null;
                    $status = $delta === null ? 'Missing' : (abs($delta) <= $tolerance+0.0000001 ? 'Match' : 'Difference');
                    if ($status !== 'Match') $differences++;
                    $output[] = [$key,$field,is_numeric($expected)?$expected:'—',$value??'—',$delta??'—',$status];
                }
            }
        }
        $book->disconnectWorksheets();
        $this->table(['Month','Metric','Workbook','VortexOps','Difference','Status'],$output);
        $this->info("$differences missing or differing metrics. No records modified.");
        return $differences || !$completed ? self::FAILURE : self::SUCCESS;
    }
}
