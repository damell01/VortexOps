<?php

namespace App\Filament\Resources\ShowResource\Pages;

use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Services\ManualWhatnotShowLink;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditShow extends EditRecord
{
    protected static string $resource = ShowResource::class;

    public function getView(): string
    {
        return 'filament.resources.show-resource.pages.edit-show';
    }

    protected function resolveRecord(int|string $key): Show
    {
        return Show::with([
            'streamers',
            'channel',
            'payouts.streamer',
        ])->findOrFail($key);
    }

    protected function afterSave(): void
    {
        $this->record->ensurePrimaryStreamer();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('linkWhatnotShow')
                ->label(fn () => data_get($this->record->raw_import_payload, '_manual_whatnot_review.show_id') ? 'Whatnot match — needs merge review' : 'Link to Whatnot')
                ->icon('heroicon-o-link')
                ->visible(fn () => ManualWhatnotShowLink::canStage($this->record))
                ->modalHeading('Select the matching Whatnot show')
                ->modalDescription('Choose a show already imported from this channel. If it has not appeared yet, wait for the normal Whatnot sync and reopen this list. A selected match is retained for merge review; no report, payroll or inventory record is moved.')
                ->fillForm(fn () => ['candidate_id' => data_get($this->record->raw_import_payload, '_manual_whatnot_review.show_id')])
                ->schema([
                    Select::make('candidate_id')->label('Imported Whatnot show')->searchable()->required()
                        ->options(fn () => ManualWhatnotShowLink::options($this->record))
                        ->getSearchResultsUsing(fn (string $search) => ManualWhatnotShowLink::options($this->record, $search))
                        ->getOptionLabelUsing(fn ($value) => ManualWhatnotShowLink::optionLabel($this->record, (int) $value)),
                    Checkbox::make('confirmed')->label('I verified that both records represent the same stream.')->rule('accepted'),
                ])
                ->action(function (array $data): void {
                    app(ManualWhatnotShowLink::class)->stage($this->record, (int) $data['candidate_id'], (bool) ($data['confirmed'] ?? false));
                    $this->record->refresh();
                    Notification::make()->title('Whatnot match needs merge review')->body('Both records and all their history are unchanged.')->success()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
