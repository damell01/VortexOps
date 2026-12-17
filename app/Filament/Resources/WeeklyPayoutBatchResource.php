<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasModuleAccess;
use App\Filament\Resources\WeeklyPayoutBatchResource\Pages;
use App\Filament\Resources\WeeklyPayoutBatchResource\RelationManagers;
use App\Models\WeeklyPayoutBatch;
use App\Services\PayoutService;
use App\Support\AdminModules;
use App\Support\StatusColor;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class WeeklyPayoutBatchResource extends Resource
{
    /** Secondary workspace tool: opened from its hub; direct access/permissions stay unchanged. */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    use HasModuleAccess;

    protected static string $moduleSlug  = 'payouts';

    protected static ?string $model = WeeklyPayoutBatch::class;

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-calendar-days';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Payroll';
    }

    public static function getNavigationSort(): ?int
    {
        return 2;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Cache::remember('nav_badge:payout_batches_draft', 60, fn () =>
            \App\Models\WeeklyPayoutBatch::where('status', 'draft')->count()
        );
        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'info';
    }

    public static function getModelLabel(): string
    {
        return 'Pay Run';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Pay Runs';
    }

    // Payroll Overview is the admin hub. Keep Pay Runs as the drill-down list
    // directly underneath it instead of making the raw batch resource the
    // primary payroll destination.
    public static function getNavigationLabel(): string
    {
        return 'Pay Runs';
    }

    protected static function passesModuleAccessCheck(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['week_start', 'status', 'notes'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return 'Pay Run — ' . $record->week_start?->format('M j, Y') . ($record->kind || $record->pay_run_type_name ? ' (' . $record->kindLabel() . ')' : '');
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return array_filter([
            'subtitle' => $record->week_end
                ? 'Ending ' . $record->week_end->format('M j, Y')
                : null,
            'status' => WeeklyPayoutBatchResource::statusLabelFor($record),
            'tone'   => match ($record->status) {
                'paid', 'finalized' => 'success',
                'submitted_to_adp'  => 'info',
                'draft'             => 'warning',
                default             => 'neutral',
            },
            'figure' => '$' . number_format((float) $record->total_payout, 2),
        ]);
    }

    protected static function statusLabelFor(\Illuminate\Database\Eloquent\Model $record): string
    {
        return WeeklyPayoutBatch::statusLabels()[$record->status] ?? $record->status;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['finalizedBy', 'business'])->inBusinessContext();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Pay Run Details')->columns(2)->columnSpanFull()->schema([
                DatePicker::make('week_start')
                    ->label('Period start')
                    ->helperText(fn () => 'Pay weeks normally start on '.\App\Support\PaySchedule::startDayName().'. Change the start day for future runs under Rates & Adjustments.')
                    ->required()
                    ->rule(fn (?WeeklyPayoutBatch $record, \Filament\Schemas\Components\Utilities\Get $get) => function (string $attribute, $value, \Closure $fail) use ($record, $get) {
                        if (! $value || ! $get('week_end')) {
                            return;
                        }
                        $overlap = WeeklyPayoutBatch::overlapping(
                            \Carbon\Carbon::parse($value)->toDateString(),
                            \Carbon\Carbon::parse($get('week_end'))->toDateString(),
                            $record?->id,
                            $record?->business_id,
                            $record?->kind,
                        );
                        if ($overlap) {
                            $fail('These dates overlap Pay Run #'.$overlap->id.' ('.$overlap->week_start->format('M j').' – '.$overlap->week_end->format('M j, Y').').');
                        }
                    }),

                DatePicker::make('week_end')
                    ->label('Period end')
                    ->required()
                    ->afterOrEqual('week_start'),

                Textarea::make('notes')
                    ->rows(2)
                    ->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->extraAttributes(['class' => 'vx-finance-table vx-payrun-compact'])
            ->heading('Pay Run History')
            ->description('Custom payroll runs, newest first.')
            ->emptyStateHeading('No pay runs')
            ->emptyStateDescription('Create a pay run for any dates, paying wages, profit share, or both.')
            ->emptyStateIcon('heroicon-o-queue-list')
            ->columns([
                TextColumn::make('week_end')
                    ->label('Pay Period')
                    ->state(fn (WeeklyPayoutBatch $record) => ($record->week_start?->format('M j') ?? '—') . ' – ' . ($record->week_end?->format('M j, Y') ?? '—'))
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('week_end', $direction)),

                TextColumn::make('kind')
                    ->label('Pays')
                    ->badge()
                    ->state(fn (WeeklyPayoutBatch $record) => $record->kindLabel())
                    ->color(fn (WeeklyPayoutBatch $record) => match ($record->kind) { 'share' => 'success', 'wages' => 'info', default => 'gray' }),

                TextColumn::make('business.name')
                    ->label('Business')
                    ->badge()
                    ->default('All businesses')
                    ->color(fn (WeeklyPayoutBatch $record) => $record->business_id ? 'primary' : 'gray')
                    ->visible(fn () => \App\Support\BusinessContext::available()->isNotEmpty() && ! \App\Support\BusinessContext::isScoped()),

                TextColumn::make('payouts_count')
                    ->counts('payouts')
                    ->label('Entries'),

                TextColumn::make('total_payout')
                    ->label('Total Payroll')
                    ->money('USD')
                    ->weight('bold'),

                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => WeeklyPayoutBatch::statusLabels()[$state] ?? $state)
                    ->color(fn ($state) => StatusColor::for($state)),

                TextColumn::make('finalizedBy.name')
                    ->label('Finalized By')
                    ->default('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('finalized_at')
                    ->label('Finalized')
                    ->dateTime('M j, Y g:i A')
                    ->default('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->striped()
            ->recordUrl(fn (WeeklyPayoutBatch $record) => static::getUrl('view', ['record' => $record]))
            ->persistFiltersInSession()
            ->paginationPageOptions(\App\Support\MobileTablePagination::options([10, 25, 50]))
            ->defaultPaginationPageOption(\App\Support\MobileTablePagination::defaultPageSize(25))
            ->deferLoading()
            ->defaultSort('week_start', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(WeeklyPayoutBatch::statusLabels()),
                SelectFilter::make('business_id')
                    ->label('Business')
                    ->relationship('business', 'name')
                    ->visible(fn () => ! \App\Support\BusinessContext::isScoped()),
            ])
            ->actions([
                \Filament\Actions\ActionGroup::make([
                    \Filament\Actions\EditAction::make()->visible(fn ($record) => $record->status === 'draft'),
                    \Filament\Actions\DeleteAction::make()->visible(fn ($record) => $record->status === 'draft'),
                ])->label('Actions')->icon('heroicon-o-ellipsis-horizontal')->color('gray')->button(),
                Action::make('undo_finalization')
                    ->label('Undo')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->button()
                    ->visible(fn (WeeklyPayoutBatch $record) => $record->status === 'finalized' && $record->canUndoFinalization(auth()->user()))
                    ->requiresConfirmation()
                    ->modalHeading('Reopen finalized pay run')
                    ->modalDescription('Return this run to draft for corrections. Existing financial postings are handled by the payroll correction workflow.')
                    ->schema([Textarea::make('reason')->label('Reason for reopening')->required()->maxLength(1000)->rows(2)])
                    ->action(function (WeeklyPayoutBatch $record, array $data): void {
                        try {
                            app(PayoutService::class)->undoFinalization($record, $data['reason']);
                            Notification::make()->title('Pay run reopened as draft')->success()->send();
                        } catch (\RuntimeException $exception) {
                            Notification::make()->title('Could not reopen pay run')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                ViewAction::make()->label(fn (WeeklyPayoutBatch $record) => match ($record->status) {
                    'draft' => 'Review & finalize',
                    'finalized' => 'Submit to ADP',
                    'submitted_to_adp' => 'Mark paid',
                    default => 'View',
                })->button()->color('primary'),
            ]);
    }

    public static function getRelationManagers(): array
    {
        return [
            RelationManagers\PayoutsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListWeeklyPayoutBatches::route('/'),
            'create' => Pages\CreateWeeklyPayoutBatch::route('/create'),
            'view'   => Pages\ViewWeeklyPayoutBatch::route('/{record}'),
            'edit'   => Pages\EditWeeklyPayoutBatch::route('/{record}/edit'),
        ];
    }
}
