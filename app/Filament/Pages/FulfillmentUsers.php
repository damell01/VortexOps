<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\DownloadsTableCsv;
use App\Models\User;
use App\Services\FulfillmentWorkerAccounts;
use App\Support\FulfillmentAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Managers manage packing-worker accounts, never general roles or payroll settings. */
class FulfillmentUsers extends Page implements HasTable
{
    use InteractsWithTable, DownloadsTableCsv {
        downloadTableCsv as private downloadScopedTableCsv;
    }

    protected static ?string $title = 'Fulfillment Users';
    protected static ?string $slug = 'fulfillment-users';
    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return FulfillmentAccess::canViewWorkerAccounts(auth()->user());
    }

    public function getView(): string { return 'filament.pages.fulfillment-users'; }

    public function getSubheading(): ?string
    {
        return 'Manage packing staff, including inactive accounts. Other roles and payroll permissions are managed separately.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_worker')
                ->label('Create user')->icon('heroicon-o-user-plus')
                ->visible(fn () => FulfillmentAccess::canManageWorkerAccounts(auth()->user()))
                ->modalHeading('Create fulfillment user')
                ->modalDescription('Creates a packing-worker account only. Share the temporary password securely; the worker must change it at first sign-in. No email is sent.')
                ->modalSubmitActionLabel('Create user')
                ->schema([
                    TextInput::make('name')->label('Full name')->required()->maxLength(255),
                    TextInput::make('email')->email()->required()->maxLength(255)
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail): void {
                            $email = mb_strtolower(trim((string) $value));
                            $owner = mb_strtolower((string) (config('app.owner_email') ?: 'dbellcreations@gmail.com'));
                            if ($email === $owner || User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
                                $fail('This email is already in use or unavailable.');
                            }
                        }),
                    TextInput::make('password')->label('Temporary password')->password()->required()->minLength(8)->maxLength(255)->revealable(),
                    TextInput::make('password_confirmation')->label('Confirm temporary password')->password()->required()->maxLength(255)->same('password'),
                ])
                ->action(function (Action $action, array $data): void {
                    try {
                        app(FulfillmentWorkerAccounts::class)->createFromDirectory(auth()->user(), $data);
                    } catch (ValidationException $e) {
                        Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Could not create user.')->danger()->send();
                        $action->halt();
                    }
                    Notification::make()->title('Fulfillment user created')->body('They must change their temporary password at first sign-in.')->success()->send();
                    $this->resetTable();
                }),
            Action::make('back')
                ->label('Fulfillment Home')->icon('heroicon-o-arrow-left')->color('gray')
                ->url(fn () => FulfillmentHome::getUrl()),
            Action::make('schedule')
                ->label('Show Schedule')->icon('heroicon-o-calendar-days')->color('gray')
                ->url(fn () => FulfillmentHome::getUrl(['packing' => 'upcoming'])),
        ];
    }

    public function downloadTableCsv(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);

        return $this->downloadScopedTableCsv();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(app(FulfillmentWorkerAccounts::class)->workers(auth()->user()))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Worker')->weight('semibold')
                    ->searchable(['name', 'email'])->description(fn (User $record): string => $record->email)->sortable(),
                TextColumn::make('streamer.status')->label('Account status')->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('created_at')->label('Joined')->date('M j, Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('Account status')
                    ->options(['active' => 'Active', 'inactive' => 'Inactive'])
                    ->query(fn ($query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('streamer', fn ($profile) => $profile->where('status', $data['value'])) : $query),
            ])
            ->actions([
                Action::make('reset_password')->label('Reset password')
                    ->icon('heroicon-o-key')->color('gray')
                    ->visible(fn () => FulfillmentAccess::canManageWorkerAccounts(auth()->user()))
                    ->modalHeading(fn (User $record) => 'Reset password for '.$record->name)
                    ->modalDescription('Set a temporary password and share it securely with the worker. They will be signed out and must choose a new password when they next sign in.')
                    ->modalSubmitActionLabel('Reset password')
                    ->schema([
                        TextInput::make('password')->label('Temporary password')->password()->required()->minLength(8)->maxLength(255)->revealable(),
                        TextInput::make('password_confirmation')->label('Confirm temporary password')->password()->required()->maxLength(255),
                    ])
                    ->action(function (User $record, array $data) {
                        app(FulfillmentWorkerAccounts::class)->resetPassword(auth()->user(), $record->id, $data);
                        Notification::make()->title('Password reset')->body('The worker must choose a new password at sign-in.')->success()->send();
                    }),
                Action::make('deactivate')->label('Deactivate')->icon('heroicon-o-user-minus')->color('warning')
                    ->visible(fn (User $record) => FulfillmentAccess::canManageWorkerAccounts(auth()->user()) && $record->streamer->status !== 'inactive')
                    ->requiresConfirmation()->modalDescription('Stop this worker signing in, while preserving packing and payroll history. Release unfinished or reserved assignments first.')
                    ->action(fn (User $record) => $this->changeAccess($record, false)),
                Action::make('reactivate')->label('Reactivate')->icon('heroicon-o-user-plus')->color('success')
                    ->visible(fn (User $record) => FulfillmentAccess::canManageWorkerAccounts(auth()->user()) && $record->streamer->status === 'inactive')
                    ->requiresConfirmation()->modalDescription('Restore this worker’s access to the packing workspace.')
                    ->action(fn (User $record) => $this->changeAccess($record, true)),
                Action::make('delete_worker')->label('Delete account')->icon('heroicon-o-trash')->color('danger')
                    ->visible(fn () => FulfillmentAccess::canManageWorkerAccounts(auth()->user()))
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record) => 'Delete '.$record->name.'?')
                    ->modalDescription('Permanently remove an unused worker login. Workers with packing, shift, or timekeeping history must be deactivated instead.')
                    ->modalSubmitActionLabel('Delete account')
                    ->action(function (User $record) {
                        try {
                            app(FulfillmentWorkerAccounts::class)->deleteWorker(auth()->user(), $record->id);
                        } catch (ValidationException $e) {
                            Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Account cannot be deleted.')->danger()->send();
                            return;
                        }
                        Notification::make()->title('Worker account deleted')->success()->send();
                    }),
            ])
            ->bulkActions([])
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateIcon('heroicon-o-users')
            ->emptyStateHeading('No packing workers found');
    }

    private function changeAccess(User $record, bool $active): void
    {
        try {
            app(FulfillmentWorkerAccounts::class)->setActive(auth()->user(), $record->id, $active);
        } catch (ValidationException $e) {
            Notification::make()->title(collect($e->errors())->flatten()->first() ?: 'Account access could not be changed.')->danger()->send();
            return;
        }
        Notification::make()->title($active ? 'Worker reactivated' : 'Worker deactivated')->success()->send();
    }
}
