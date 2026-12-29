<?php

namespace App\Exports;

use App\Models\Payout;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PayoutsExport extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder implements \Maatwebsite\Excel\Concerns\WithCustomValueBinder, FromCollection, WithHeadings, WithMapping, WithStyles, ShouldAutoSize
{
    public function __construct(private Collection $payouts) {}

    public function bindValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }

    public function collection(): Collection
    {
        return $this->payouts;
    }

    public function headings(): array
    {
        return [
            'Show Date', 'Show Title', 'Streamer', 'Payout Type',
            'Base Pay (after any owner fee)', 'Included Tips', 'Posted Loan / Ledger Deductions (signed)', 'Recorded Pay',
            'Routing Bank Label', 'Status', 'Notes',
        ];
    }

    public function map($payout): array
    {
        // Payouts stores the recorded amount, which already includes tips and
        // reflects any posted deductions. The old virtual attributes were not
        // present on the model, exporting misleading zero amounts.
        $net = (float) $payout->calculated_payout;
        $tips = (float) $payout->tips_included;
        $deductions = round((float) $payout->loan_repayment_deducted + (float) $payout->ledger_charges_deducted, 2);

        return [
            $payout->show?->show_date?->format('Y-m-d'),
            $payout->show?->title,
            $payout->streamer?->name,
            $payout->payout_type,
            round($net + $deductions - $tips, 2),
            $tips,
            $deductions,
            $net,
            $payout->routing_bank_label,
            $payout->status,
            $payout->calculation_notes,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
