<?php

namespace App\Filament\Resources\ShowResource\Pages;

use App\Filament\Resources\DeductionRequestResource;
use App\Filament\Resources\ShipmentResource;
use App\Filament\Resources\ShowResource;
use App\Filament\Widgets\ShowActivityWidget;
use App\Services\ManualWhatnotShowLink;
use App\Services\WhatnotShowMergePreflight;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewShow extends ViewRecord
{
    protected static string $resource = ShowResource::class;
    protected string $view = 'filament.resources.show-resource.pages.view-show-workspace';

    public function getView(): string
    {
        return auth()->user()?->isStreamerAssistant()
            ? 'filament.resources.show-resource.pages.view-show-assistant'
            : parent::getView();
    }

    protected function resolveRecord(int|string $key): \App\Models\Show
    {
        if (auth()->user()?->isStreamerAssistant()) {
            return ShowResource::getEloquentQuery()->findOrFail($key);
        }
        return \App\Models\Show::with([
            'streamers', 'channel', 'fulfillmentUsers',
            'latestDeductionRequest.lines.inventoryItem',
            'streamerLogEntry.streamer', 'shipments', 'payouts.batch',
        ])->findOrFail($key);
    }

    protected function getHeaderWidgets(): array { return []; }

    protected function getFooterWidgets(): array
    {
        $user = auth()->user();

        return ($user?->isAdmin() || $user?->isOwner())
            ? [ShowActivityWidget::class]
            : [];
    }

    protected function getHeaderActions(): array
    {
        $user = auth()->user();
        $isAdmin = (bool) ($user?->isAdmin() || $user?->isOwner());
        $isAssignedStreamer = (bool) ($user?->isStreamer() && $user->streamer && $this->record->streamers->contains('id', $user->streamer->id));

        $shipments = Action::make('shipments')
            ->label(fn () => 'Shipments (' . $this->record->shipments->count() . ')')
            ->icon('heroicon-o-truck')->color('info')
            ->url(fn () => ShipmentResource::getUrl('index', ['show' => $this->record->id]));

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
            Action::make('reviewWhatnotMerge')
                ->label('Review Whatnot match')
                ->icon('heroicon-o-shield-check')
                ->visible(fn () => ManualWhatnotShowLink::canStage($this->record)
                    && (bool) data_get($this->record->raw_import_payload, '_manual_whatnot_review.show_id'))
                ->modalHeading('Whatnot match: reconciliation blocked')
                ->modalDescription(fn () => app(WhatnotShowMergePreflight::class)->description($this->record))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),
            Action::make('clearWhatnotMatch')
                ->label('Clear proposed Whatnot match')
                ->icon('heroicon-o-x-mark')
                ->visible(fn () => ManualWhatnotShowLink::canStage($this->record)
                    && (bool) data_get($this->record->raw_import_payload, '_manual_whatnot_review.show_id'))
                ->requiresConfirmation()
                ->modalDescription('Remove only the proposed match. Both shows and all reports, inventory, payroll and imported data remain unchanged.')
                ->action(function (): void {
                    app(ManualWhatnotShowLink::class)->clear($this->record);
                    $this->record->refresh();
                    Notification::make()->title('Proposed Whatnot match cleared')->success()->send();
                }),
            Action::make('show_report')
                ->label(function (): string {
                    $log = $this->record->streamerLogEntry;
                    if ($log?->status === 'changes_requested') return 'Fix Show Report';
                    if ($log?->submitted_at) return 'View Show Report';
                    if ($log?->items()->exists()) return 'Resume Show Report';
                    return 'Start Show Report';
                })
                ->icon('heroicon-o-clipboard-document-list')->color('primary')
                ->visible(fn (): bool => (bool) $this->record->is_operational && ! in_array($this->record->status, ['cancelled'], true) && ($isAdmin || $isAssignedStreamer))
                ->url(fn () => \App\Filament\Pages\EndOfStreamForm::getUrl(['showId' => $this->record->id])),

            $shipments->visible(fn (): bool => $isAssignedStreamer && ! $isAdmin),

            ActionGroup::make([
                Action::make('shipments_admin')->label(fn () => 'Shipments (' . $this->record->shipments->count() . ')')->icon('heroicon-o-truck')
                    ->url(fn () => ShipmentResource::getUrl('index', ['show' => $this->record->id])),
                Action::make('edit_show')->label('Edit Show')->icon('heroicon-o-pencil-square')->url(fn () => ShowResource::getUrl('edit', ['record' => $this->record])),
                Action::make('inventory_breakdown')->label('Inventory Breakdown')->icon('heroicon-o-chart-bar-square')->url(fn () => ShowResource::getUrl('inventory', ['record' => $this->record])),
                Action::make('review_approval')->label('Review Approval')->icon('heroicon-o-clipboard-document-check')
                    ->visible(fn (): bool => in_array($this->record->status, ['pending_approval', 'reconciled', 'closed'], true))
                    ->url(fn () => DeductionRequestResource::getUrl('index', ['tableFilters[show_id][value]' => $this->record->id])),
                Action::make('workflow_mode')
                    ->label(fn (): string => (bool) $this->record->is_operational ? 'Mark as Historical' : 'Restore to Workflow')
                    ->icon(fn (): string => (bool) $this->record->is_operational ? 'heroicon-o-archive-box' : 'heroicon-o-arrow-path')
                    ->color(fn (): string => (bool) $this->record->is_operational ? 'gray' : 'success')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => (bool) $this->record->is_operational ? 'Remove this show from operational work?' : 'Restore this show to the live workflow?')
                    ->modalDescription(fn (): string => (bool) $this->record->is_operational
                        ? 'The show and imported data stay available for reporting, but it will stop creating streamer-report, fulfillment, and payroll work.'
                        : 'The show will again participate in streamer-report, fulfillment, and payroll workflow checks.')
                    ->action(function (): void {
                        $this->record->is_operational = ! (bool) $this->record->is_operational;
                        $this->record->save();
                        Notification::make()
                            ->title($this->record->is_operational ? 'Show restored to workflow' : 'Show marked historical')
                            ->success()
                            ->send();
                    }),
                Action::make('detect_streamer')->label(fn () => $this->record->streamers->isEmpty() ? 'Detect Streamer' : 'Re-detect Streamer')->icon('heroicon-o-user-circle')
                    ->visible(fn (): bool => (bool) $this->record->is_operational && ! in_array($this->record->status, ['cancelled', 'closed'], true))
                    ->action(function (): void {
                        $suggestions = $this->record->detectStreamers();
                        $notice = Notification::make()->title(empty($suggestions) ? 'No streamer detected' : 'Streamer detected');
                        if (empty($suggestions)) {
                            $notice->warning();
                        } else {
                            $notice->body('Matched: ' . collect($suggestions)->pluck('streamer_name')->join(', '))->success();
                        }
                        $notice->send();
                        $this->record->load('streamers');
                    }),
                Action::make('export_pdf')->label('Export P&L PDF')->icon('heroicon-o-document-arrow-down')->url(fn () => route('export.show-pl-pdf', ['show' => $this->record->id]))->openUrlInNewTab(),
                Action::make('close_show')->label('Close Show')->icon('heroicon-o-lock-closed')->visible(fn (): bool => $this->record->status === 'reconciled')->requiresConfirmation()->action(fn () => $this->record->update(['status' => 'closed'])),
                Action::make('cancel_show')->label('Cancel Show')->icon('heroicon-o-x-circle')->color('danger')->visible(fn (): bool => ! in_array($this->record->status, ['closed', 'cancelled'], true))->requiresConfirmation()->action(fn () => $this->record->update(['status' => 'cancelled'])),
            ])->label('More')->icon('heroicon-o-ellipsis-horizontal')->button()->color('gray')->visible(fn (): bool => $isAdmin),
        ];
    }
}
