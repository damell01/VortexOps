<?php

namespace App\Filament\Resources\PalletResource\Pages;

use App\Filament\Resources\PalletResource;
use App\Services\PalletCorrectionService;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\DB;

class EditPallet extends EditRecord
{
    private ?int $pendingDestinationId = null;
    protected static string $resource = PalletResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // A pallet can have line-specific locations. Use the first mapped
        // destination as the starting choice; saving the Location tab applies
        // the selected destination to every mapped line.
        $data['receive_location_id'] = $this->record->lines()
            ->whereNotNull('inventory_location_id')
            ->value('inventory_location_id');

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingDestinationId = isset($data['receive_location_id'])
            ? (int) $data['receive_location_id']
            : null;

        unset($data['receive_location_id']);

        return $data;
    }

    protected function afterSave(): void
    {
        $destinationId = $this->pendingDestinationId;

        if ($destinationId) {
            $destination = \App\Models\InventoryLocation::visibleTo()->find($destinationId);

            if (! $destination) {
                Notification::make()->title('That inventory location is not available to your account')->danger()->send();

                return;
            }

            try {
                DB::transaction(function () use ($destination): void {
                    $service = app(PalletCorrectionService::class);

                    foreach ($this->record->lines()->with(['inventoryItem', 'location'])->get() as $line) {
                        if ($line->inventory_item_id && $line->inventory_location_id && (int) $line->inventory_location_id !== (int) $destination->id) {
                            $service->moveToLocation($line, $destination, 'Moved from pallet ' . $this->record->displayName());
                        }
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                Notification::make()->title('Could not transfer pallet inventory')->body($e->getMessage())->danger()->persistent()->send();

                return;
            }
        }

        // Persisting lives in PalletAttachmentService so the pallet's own page
        // can take uploads without duplicating this.
        app(\App\Services\PalletAttachmentService::class)
            ->attach($this->record, $this->data['new_attachments'] ?? []);
    }
}
