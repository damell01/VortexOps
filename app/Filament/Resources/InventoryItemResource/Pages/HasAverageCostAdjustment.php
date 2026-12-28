<?php

namespace App\Filament\Resources\InventoryItemResource\Pages;

use App\Filament\Resources\InventoryItemResource;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;

trait HasAverageCostAdjustment
{
    public function canAdjustAverageCost(): bool
    {
        return \App\Services\InventoryAverageCostAdjustment::canAdjustVisibleStock($this->record);
    }

    public function averageCostAdjustmentPreview(): array
    {
        return app(\App\Services\InventoryAverageCostAdjustment::class)->preview($this->record);
    }

    protected function adjustAverageCostAction(): Action
    {
        return Action::make('adjust_average_cost')
                ->label('Adjust Average Cost')->icon('heroicon-o-calculator')->color('warning')
                ->visible(fn () => $this->canAdjustAverageCost())
                ->modalHeading('Adjust average cost')
                ->modalWidth('lg')
                ->modalDescription('Revalues the stock currently on hand, not the stock count or selling price. Active lot costs are corrected; historical movements are not rewritten. For sold-out items, saves the cost reference. A note is optional; before/after values are recorded.')
                ->modalSubmitActionLabel('Apply cost correction')
                ->fillForm(function (): array {
                    $preview = $this->averageCostAdjustmentPreview();
                    return ['new_cost' => $preview['cost'], 'expected_cost' => $preview['cost'], 'expected_quantity' => $preview['quantity']];
                })
                ->form([
                    \Filament\Forms\Components\Hidden::make('expected_cost'),
                    \Filament\Forms\Components\Hidden::make('expected_quantity'),
                    TextInput::make('new_cost')->label('Corrected average cost')->numeric()->required()->minValue(0)->maxValue(999999.9999)->step(0.0001)->prefix('$')->live(debounce: 400)
                        ->helperText(function (Get $get): string {
                            $qty = (float) $get('expected_quantity');
                            $old = $get('expected_cost');
                            $new = $get('new_cost');
                            $prior = $old === null ? 'Unknown' : '$'.number_format((float) $old, 4);
                            return number_format($qty, 2).' units on hand · Current cost: '.$prior.' · Current value: '.($old === null ? 'Unknown' : '$'.number_format($qty * (float) $old, 2))
                                .' · New value: '.(is_numeric($new) ? '$'.number_format($qty * (float) $new, 2) : 'Enter a cost');
                        }),
                    Textarea::make('reason')->label('Note (optional)')->maxLength(500),
                ])
                ->action(function (array $data): void {
                    abort_unless($this->canAdjustAverageCost(), 403);
                    try {
                        $result = app(\App\Services\InventoryAverageCostAdjustment::class)->adjust(
                            $this->record, (float) $data['new_cost'], (string) ($data['reason'] ?? ''),
                            isset($data['expected_cost']) ? (float) $data['expected_cost'] : null, (float) $data['expected_quantity']
                        );
                        $this->record->refresh();
                        $this->afterAverageCostAdjustment();
                        Notification::make()->title('Average cost adjusted')->body('New average: $'.number_format($result['new_cost'], 4).'. Stock quantities are unchanged.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Cost not adjusted')->body($e->getMessage())->danger()->send();
                    }
                });
    }

    protected function restrictedAverageCostAdjustmentAction(): Action
    {
        return Action::make('adjust_restricted_average_cost')
            ->label('Correct SKU average cost')->icon('heroicon-o-calculator')->color('warning')
            ->visible(fn () => \App\Services\InventoryAverageCostAdjustment::canAdjustRestrictedStock($this->record))
            ->modalHeading('Correct SKU average cost')
            ->modalDescription('Changes the current average cost of this SKU across all locations. Restricted location counts and valuations stay private; historical receipt movements are not rewritten.')
            ->modalSubmitActionLabel('Apply cost correction')
            ->fillForm(fn () => [
                'snapshot_token' => app(\App\Services\InventoryAverageCostAdjustment::class)->restrictedPreviewToken($this->record),
            ])
            ->form([
                \Filament\Forms\Components\Hidden::make('snapshot_token')->required(),
                TextInput::make('new_cost')->label('Corrected average cost')->numeric()->required()->minValue(0)->maxValue(999999.9999)->step(0.0001)->prefix('
}
),
                Textarea::make('reason')->label('Note (optional)')->maxLength(500),
            ])
            ->action(function (array $data): void {
                try {
                    app(\App\Services\InventoryAverageCostAdjustment::class)->adjustRestricted(
                        $this->record, (float) $data['new_cost'], (string) ($data['reason'] ?? ''), $data['snapshot_token']
                    );
                    $this->record->refresh();
                    $this->afterAverageCostAdjustment();
                    Notification::make()->title('SKU average cost corrected')->body('Stock quantities and historical receipts are unchanged.')->success()->send();
                } catch (\RuntimeException $e) {
                    Notification::make()->title('Cost not adjusted')->body($e->getMessage())->danger()->send();
                }
            });
    }

    protected function afterAverageCostAdjustment(): void {}
}
