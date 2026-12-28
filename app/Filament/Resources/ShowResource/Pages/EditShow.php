<?php

namespace App\Filament\Resources\ShowResource\Pages;

use App\Filament\Resources\ShowResource;
use App\Models\Show;
use App\Services\ManualWhatnotShowLink;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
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
                ->label(fn () => data_get($this->record->raw_import_payload, '_manual_whatnot_link') ? 'Pending Whatnot match' : 'Link to Whatnot')->icon('heroicon-o-link')
                ->visible(fn () => ManualWhatnotShowLink::canStage($this->record))
                ->modalHeading('Link this manual show to Whatnot')
                ->modalDescription('Enter the actual show link from this show’s Whatnot channel. The next import can link to this show without replacing its report. If the Whatnot show already exists in VortexOps, review the duplicate instead; nothing will be merged automatically.')
                ->fillForm(fn () => ['whatnot_url' => ($id = data_get($this->record->raw_import_payload, '_manual_whatnot_link')) ? 'https://www.whatnot.com/live/'.$id : null])
                ->schema([
                    TextInput::make('whatnot_url')->label('Whatnot show link')->required(),
                    Checkbox::make('confirmed')->label('I verified this is the same stream on this show’s Whatnot channel.')->rule('accepted'),
                ])
                ->action(function (array $data): void {
                    app(ManualWhatnotShowLink::class)->stage($this->record, $data['whatnot_url'], (bool) ($data['confirmed'] ?? false));
                    $this->record->refresh();

                    Notification::make()->title('Pending Whatnot match')->body('The next verified import for this channel can confirm the match.')->success()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
