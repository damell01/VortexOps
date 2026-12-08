<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Filament\Resources\InventoryItemResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditInventoryItem extends EditRecord
{
    use HasAverageCostAdjustment;

    protected function afterAverageCostAdjustment(): void
    {
        // Refresh only the calculated field; preserve unsaved product edits.
        $this->data['average_cost'] = $this->record->average_cost;
    }

    protected function handleRecordUpdate(\Illuminate\Database\Eloquent\Model $record, array $data): \Illuminate\Database\Eloquent\Model
    {
        if (InventoryItemResource::supervisorEditing()) {
            // Details only: whatever else a request carries is dropped here.
            return parent::handleRecordUpdate($record, array_intersect_key($data, array_flip(InventoryItemResource::SUPERVISOR_EDITABLE)));
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($record, $data) {
            $hasCost = array_key_exists('average_cost', $data);
            $cost = $data['average_cost'] ?? null;
            unset($data['average_cost']);
            if ($hasCost && $cost !== null && $cost !== '' &&
                ($record->average_cost === null || abs((float) $cost - (float) $record->average_cost) > 0.00005)) {
                $service = app(\App\Services\InventoryAverageCostAdjustment::class);
                try {
                    $preview = $service->preview($record);
                    $service->adjust($record, (float) $cost, '', $preview['cost'], $preview['quantity']);
                } catch (\RuntimeException $e) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['data.average_cost' => $e->getMessage()]);
                }
                $record->refresh();
            }
            return parent::handleRecordUpdate($record, $data);
        });
    }

    protected static string $resource = InventoryItemResource::class;

    /** Organize the edit screen into jump-to sections without changing save behavior. */
    public function form(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return $schema->components([
            \Filament\Schemas\Components\Tabs::make('Product editor')->tabs([
                \Filament\Schemas\Components\Tabs\Tab::make('Basic Info')
                    ->icon('heroicon-o-identification')
                    ->schema([InventoryItemResource::itemIdentificationSection()]),
                \Filament\Schemas\Components\Tabs\Tab::make('Pricing')
                    ->icon('heroicon-o-currency-dollar')
                    ->schema([InventoryItemResource::pricingSection()]),
                \Filament\Schemas\Components\Tabs\Tab::make('Product Details')
                    ->icon('heroicon-o-tag')
                    ->schema([InventoryItemResource::classificationSection(), InventoryItemResource::notesSection()]),
                \Filament\Schemas\Components\Tabs\Tab::make('Case / Container')
                    ->visible(fn () => ! InventoryItemResource::supervisorEditing())
                    ->icon('heroicon-o-cube')
                    ->schema([InventoryItemResource::containerSettingsSection()]),
                \Filament\Schemas\Components\Tabs\Tab::make('Stock')
                    ->visible(fn () => ! InventoryItemResource::supervisorEditing())
                    ->icon('heroicon-o-archive-box')
                    ->schema([InventoryItemResource::initialStockSection(), InventoryItemResource::stockByLocationSection()]),
            ])->columnSpanFull(),
        ]);
    }

    public function getView(): string
    {
        return 'filament.resources.inventory-item-resource.pages.edit-inventory-item';
    }

    public function getSubheading(): ?string
    {
        return 'Edit product details, barcode, case/container contents, sourcing, pricing, and reorder settings. Use Move or correct stock for quantity changes.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('view')
                ->label('View Item')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->url(fn () => InventoryItemResource::getUrl('view', ['record' => $this->record])),

            $this->adjustAverageCostAction(),

            Action::make('stock')
                ->hidden(fn () => InventoryItemResource::supervisorEditing())
                ->label('Move / Correct Stock')
                ->icon('heroicon-o-arrows-right-left')
                ->color('warning')
                ->url(fn () => InventoryItemResource::getUrl('stock', ['record' => $this->record])),

            InventoryItemResource::deleteItemAction(),
        ];
    }
}
