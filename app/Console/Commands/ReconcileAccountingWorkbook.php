<?php
namespace App\Console\Commands;

use App\Services\AccountingProfitReport;
use App\Services\AccountingBusinessProfit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ReconcileAccountingWorkbook extends Command
{
    protected $signature = 'accounting:reconcile-workbook {business : Business ID} {workbook : Local VCX workbook path} {--year=2026} {--month=* : Expected month in YYYY-MM format; repeat to require all selected months} {--tolerance=0.01}';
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
        $requested = array_values(array_unique($this->option('month')));
        foreach ($requested as $month) {
            if (!preg_match('/^'.preg_quote((string) $year, '/').'-(0[1-9]|1[0-2])$/D', $month)) {
                $this->error('Use --month=YYYY-MM within the selected --year.');
                return self::FAILURE;
            }
        }
        sort($requested);
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly('TotalsProfit Report');
        $book = $reader->load($this->argument('workbook'));
        $sheet = $book->getSheetByName('TotalsProfit Report');
        if (!$sheet || (int)$sheet->getCell('A6')->getValue() !== $year) {
            $this->error('Workbook sheet or reporting year does not match.');
            return self::FAILURE;
        }
        $from = $requested ? $requested[0].'-01' : "$year-01-01";
        $last = $requested ? $requested[array_key_last($requested)] : "$year-12";
        $until = (new \DateTimeImmutable($last.'-01'))->format('Y-m-t');
        $rows = app(AccountingProfitReport::class)->between($id,$from,$until);
        $profit = app(AccountingBusinessProfit::class)->monthly($id,$from,$until,$rows);
        $metrics = ['B'=>'gross','C'=>'cost','D'=>'basis','E'=>'hours','F'=>'sales_hour','G'=>'business','H'=>'burden','I'=>'profit_hour','J'=>'margin'];
        $expenses = ['M'=>'covered_salaries','N'=>'other_salaries','O'=>'covered_expenses','P'=>'other_expenses','Q'=>'burden_balance','R'=>'profit'];
        $output = [];
        $differences = 0;
        $matched = $different = $skipped = $zeroHours = [];
        for ($month = 1; $month <= 12; $month++) {
            $key = sprintf('%04d-%02d',$year,$month);
            if ($requested && !in_array($key, $requested, true)) continue;
            $row = $month+8;
            $actual = $rows->firstWhere('month',$key.' subtotal');
            $operating = $profit->firstWhere('month',$key);
            $cached = fn ($address) => $sheet->getCell($address)->getDataType() === 'f' ? $sheet->getCell($address)->getOldCalculatedValue() : $sheet->getCell($address)->getValue();
            $gross = $cached('B'.$row);
            $hours = $cached('E'.$row);
            if (!is_numeric($gross) || !is_numeric($hours) || (float)$hours <= 0) {
                $skipped[] = $key;
                $hasZeroHours = is_numeric($gross) && is_numeric($hours) && (float)$hours === 0.0;
                if ($hasZeroHours) $zeroHours[] = $key;
                $reason = $hasZeroHours
                    ? 'Zero hours: monthly expenses need separate review'
                    : 'Workbook incomplete: expected numeric gross and positive hours';
                $output[] = [$key,'All','—','—','—',$reason];
                continue;
            }
            $before = $differences;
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
            if ($differences === $before) $matched[] = $key;
            else $different[] = $key;
        }
        $book->disconnectWorksheets();
        $this->table(['Month','Metric','Workbook','VortexOps','Difference','Status'],$output);
        $list = static fn (array $months): string => $months ? implode(', ', $months) : 'none';
        $this->line('Matched months: '.$list($matched));
        $this->line('Different or missing metrics in months: '.$list($different));
        $this->line('Skipped months: '.$list($skipped));
        if ($zeroHours) {
            $this->warn('Zero hours; review monthly expenses separately: '.$list($zeroHours));
        }
        if (!$requested && $skipped) {
            $this->warn('Partial comparison only. Repeat --month to require every expected closed month.');
        }
        $this->info("$differences missing or differing metrics. No records modified.");
        return $differences || !$matched || ($requested && $skipped) ? self::FAILURE : self::SUCCESS;
    }
}
