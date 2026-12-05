<?php

namespace App\Http\Controllers;

use App\Models\InventoryItem;
use App\Services\InventoryExportService;
use Maatwebsite\Excel\Facades\Excel;

class InventoryExportController extends Controller
{
    public function inventory(InventoryExportService $service)
    {
        $this->authorize('viewAny', InventoryItem::class);

        $items = InventoryItem::with('stock.location')
            ->where('is_active', true)
            ->orderBy('sku')
            ->get();

        return Excel::download(
            new class($items) extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder implements \Maatwebsite\Excel\Concerns\FromCollection, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithCustomValueBinder {
                public function bindValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, mixed $value): bool
                {
                    if (is_string($value)) {
                        $cell->setValueExplicit($value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                        return true;
                    }
                    return parent::bindValue($cell, $value);
                }
            
            
                protected $items;

                public function __construct($items)
                {
                    $this->items = $items;
                }

                public function collection()
                {
                    return $this->items->map(fn ($item) => [
                        'SKU' => $item->sku,
                        'Name' => $item->name,
                        'Category' => $item->category ?? '—',
                        'Current Avg Cost' => $item->average_cost === null ? null : (float) $item->average_cost,
                        'Total Stock' => $item->stock->sum('quantity') ?? 0,
                        'Total Value' => (($item->stock->sum('quantity') ?? 0) * ($item->average_cost ?? 0)),
                        'Locations' => $item->stock->pluck('location.name')->unique()->join(', ') ?: '—',
                    ]);
                }

                public function headings(): array
                {
                    return ['SKU', 'Name', 'Category', 'Current Avg Cost', 'Total Stock', 'Total Value', 'Locations'];
                }
            },
            'inventory-report-' . now()->format('Y-m-d-His') . '.xlsx'
        );
    }

    public function pdf(InventoryExportService $service)
    {
        $this->authorize('viewAny', InventoryItem::class);

        $pdf = $service->exportToPdf();
        return $pdf->download('inventory-report-' . now()->format('Y-m-d-His') . '.pdf');
    }
}
