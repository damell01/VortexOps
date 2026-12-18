<?php

namespace App\Services;

use App\Models\Business;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use ZipArchive;

/** An immutable, private source workbook. It never creates live accounting transactions. */
final class AccountingWorkbookHistory
{
    public const PAGE_SIZE = 75;

    public function businesses(User $user)
    {
        return ($user->isAccounting() ? $user->accountingBusinesses() : Business::query())
            ->orderBy('businesses.name')->pluck('businesses.name','businesses.id');
    }

    public function save(int $business, UploadedFile $file): void
    {
        // Bound compressed and expanded file size before passing XML to the reader.
        $zip = new ZipArchive;
        if ($zip->open($file->getRealPath()) !== true) {
            throw ValidationException::withMessages(['workbook'=>'Choose a valid Excel workbook.']);
        }
        $expanded = 0;
        for ($i=0; $i<$zip->numFiles; $i++) $expanded += (int) ($zip->statIndex($i)['size'] ?? 0);
        $valid = $zip->numFiles <= 2000 && $expanded <= 100 * 1024 * 1024 && $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();
        if (!$valid) throw ValidationException::withMessages(['workbook'=>'This workbook is not a supported Excel file or is too large.']);
        try {
            $sheets = (new Xlsx)->listWorksheetInfo($file->getRealPath());
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['workbook'=>'This Excel workbook could not be read.']);
        }
        if (!$sheets || count($sheets)>150 || collect($sheets)->contains(fn($s)=>$s['totalColumns']>180 || $s['totalRows']>100000)) {
            throw ValidationException::withMessages(['workbook'=>'The workbook exceeds the historical viewer limits.']);
        }
        $disk = Storage::disk('accounting_history');
        $id = (string) Str::uuid();
        $path = $business.'/'.$id.'.xlsx';
        $disk->putFileAs((string)$business,$file,$id.'.xlsx');
        $metadata = ['id'=>$id,'name'=>basename($file->getClientOriginalName()),'uploaded_at'=>now()->toIso8601String(),'sheets'=>$sheets];
        // Keep the previous original when a newer snapshot is uploaded.
        $disk->put($business.'/'.$id.'.json',json_encode($metadata,JSON_THROW_ON_ERROR));
        $disk->put($business.'/current.json',json_encode($metadata,JSON_THROW_ON_ERROR));
    }

    public function metadata(int $business): ?array
    {
        $disk = Storage::disk('accounting_history');
        $path = $business.'/current.json';
        return $disk->exists($path) ? json_decode($disk->get($path),true,512,JSON_THROW_ON_ERROR) : null;
    }

    public function view(int $business, ?string $sheet, int $page): array
    {
        $metadata = $this->metadata($business);
        if (!$metadata) return ['metadata'=>null,'sheet'=>null,'rows'=>[],'columns'=>[],'page'=>1,'lastPage'=>1];
        $info = collect($metadata['sheets'])->firstWhere('worksheetName',$sheet) ?? $metadata['sheets'][0];
        $sheet = $info['worksheetName'];
        $lastPage = max(1,(int)ceil(max(0,$info['totalRows']-3)/self::PAGE_SIZE));
        $page=max(1,min($lastPage,$page));
        $first = 4+($page-1)*self::PAGE_SIZE;
        $last = min($info['totalRows'],$first+self::PAGE_SIZE-1);
        $reader = new Xlsx;
        $reader->setLoadSheetsOnly($sheet);
        $reader->setReadFilter(new class($first,$last) implements IReadFilter {
            public function __construct(private int $first,private int $last) {}
            public function readCell(string $columnAddress,int $row,string $worksheetName=''): bool
            {
                return $row<=3 || ($row >= $this->first && $row <= $this->last);
            }
        });
        $book = $reader->load(Storage::disk('accounting_history')->path($business.'/'.$metadata['id'].'.xlsx'));
        try {
            $worksheet = $book->getSheet(0);
            $columns = array_map(fn($i)=>Coordinate::stringFromColumnIndex($i),range(1,max(1,$info['totalColumns'])));
            $rows = [];
            foreach (array_merge(range(1,min(3,max(1,$info['totalRows']))),$last >= $first ? range($first,$last):[]) as $number) {
                $values=[];
                foreach ($columns as $column) {
                    $address=$column.$number;
                    if (!$worksheet->cellExists($address)) { $values[]=''; continue; }
                    $cell=$worksheet->getCell($address);
                    // Use saved formula results only; never evaluate workbook formulas or linked files.
                    $value=$cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                    if ($value===null) $values[]='';
                    elseif (is_numeric($value) && !is_string($value)) $values[]=(string)NumberFormat::toFormattedString($value,$cell->getStyle()->getNumberFormat()->getFormatCode());
                    else $values[]=(string)$value;
                }
                $rows[]=['number'=>$number,'values'=>$values];
            }
        } finally {
            $book->disconnectWorksheets();
        }
        return compact('metadata','sheet','columns','rows','page','lastPage');
    }
}
