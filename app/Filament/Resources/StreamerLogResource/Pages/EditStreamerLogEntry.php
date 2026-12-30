<?php

namespace App\Filament\Resources\StreamerLogResource\Pages;

use App\Filament\Resources\StreamerLogResource;
use App\Models\StreamerLogEntry;
use App\Services\ShippingSurchargeService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\HtmlString;
use Illuminate\Database\Eloquent\Builder;

class EditStreamerLogEntry extends EditRecord
{
    protected static string $resource = StreamerLogResource::class;

    protected function resolveRecord($key): StreamerLogEntry
    {
        $record = StreamerLogEntry::with(['show.channel', 'streamer'])->findOrFail($key);

        // Verify user has access to this record (bypass channel context for viewing across channels)
        $user = auth()->user();
        if ($user?->isStreamer() && ! $user->isAdmin() && ! $user->isOwner() && ! $user->isShowSupervisor()) {
            // Streamers can only access their own logs (show supervisors read all)
            $streamerId = $user->streamer?->id;
            if ($record->streamer_id !== $streamerId) {
                abort(403);
            }
        }

        return $record;
    }

    /** Respect report access and lock rules on every save. */
    protected function beforeSave(): void
    {
        abort_if(StreamerLogResource::isLockedForCurrentUser($this->record), 403);
    }

    public function getView(): string
    {
        return 'filament.resources.streamer-log-resource.pages.edit-streamer-log-entry';
    }

    protected function getHeaderActions(): array
    {
        $user = auth()->user();
        $isStreamer = $user?->isStreamer() && !$user->isAdmin() && !$user->isShowSupervisor()
            && ! StreamerLogResource::supervisorViewingOthers($this->record);
        $isAdmin = $user?->isAdmin() || $user?->isOwner() || $user?->isShowSupervisor();

        $actions = [];

        if ($isStreamer) {
            $actions[] = Action::make('submit_report')
                ->label('Submit for Review')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->visible(fn () => !$this->record->isSubmitted() && $this->record->canStreamerEdit())
                ->modalHeading('End of Stream Checklist')
                ->modalDescription('Check every item before submitting for review. Once submitted, you have 2 hours to make changes.')
                ->modalWidth('lg')
                ->extraModalWindowAttributes(['class' => 'vx-end-checklist-modal'])
                ->modalSubmitActionLabel('Submit report')
                ->form([
                    \Filament\Forms\Components\CheckboxList::make('checklistSelections')
                        ->label('Required tasks')
                        ->options(\App\Support\EndOfStreamChecklist::ITEMS)
                        ->bulkToggleable()
                        ->columns(1)
                        ->required()
                        ->rules(['array', 'size:' . count(\App\Support\EndOfStreamChecklist::ITEMS)]),
                ])
                ->action(function (array $data) {
                    abort_if(StreamerLogResource::isLockedForCurrentUser($this->record), 403);
                    \App\Support\EndOfStreamChecklist::assertSelectedKeysComplete(is_array($data['checklistSelections'] ?? null) ? $data['checklistSelections'] : []);
                    $this->record->submitReport();

                    // Recipients: the report_submitted rule (admins and the owner by default).
                    \App\Services\Notifier::send('report_submitted', new \App\Notifications\VortexAlert(
                        event: 'report_submitted',
                        title: 'Streamer log submitted',
                        body: "{$this->record->streamer->name} submitted a log entry for {$this->record->show->title}",
                        links: ['Open report' => \App\Filament\Resources\StreamerLogResource::getUrl('edit', ['record' => $this->record])],
                    ));

                    Notification::make()
                        ->title('✓ Log submitted for review')
                        ->body('Admins will review and approve your submission. You have 2 hours to make changes.')
                        ->success()
                        ->send();
                    $this->refresh();
                });

            $actions[] = Action::make('request_edit')
                ->label('Request Edit Permission')
                ->icon('heroicon-o-pencil-square')
                ->color('warning')
                ->visible(fn () => $this->record->canRequestRevision())
                ->requiresConfirmation()
                ->modalHeading('Request Edit Permission')
                ->modalDescription('An admin will review your request. The report stays locked until reopened.')
                ->form([\Filament\Forms\Components\Textarea::make('reason')->label('What needs to change?')->rows(3)])
                ->action(function (array $data) {
                    abort_unless($this->record->canRequestRevision(), 422);
                    $this->record->requestRevision($data['reason'] ?? null);
                    \App\Services\Notifier::send('report_reopen_requested', new \App\Notifications\VortexAlert(
                        event: 'report_reopen_requested', title: 'A streamer wants to change a filed report',
                        body: ($this->record->show?->title ?: 'Report #' . $this->record->id) . ' — ' . ($this->record->revision_reason ?: 'No reason provided'),
                        tone: 'warning', links: ['Open report' => StreamerLogResource::getUrl('edit', ['record' => $this->record])],
                    ));
                    Notification::make()
                        ->title('Request sent')
                        ->body('An admin has been notified of your edit request.')
                        ->success()
                        ->send();
                });
        }

        if ($isAdmin) {
            $actions[] = Action::make('approve_report')
                ->label('Approve Report')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn () => $this->record->isSubmitted() && $this->record->approval_status !== 'approved')
                ->form([
                    \Filament\Forms\Components\Textarea::make('approval_notes')
                        ->label('Approval Notes (Optional)')
                        ->rows(3),
                ])
                ->action(function (array $data) {
                    $this->record->approveByAdmin();
                    $this->record->update(['approval_notes' => $data['approval_notes'] ?? null]);
                    Notification::make()
                        ->title('✓ Report approved')
                        ->body('This streamer log entry has been approved.')
                        ->success()
                        ->send();
                    $this->refresh();
                });

            $actions[] = Action::make('reject_report')
                ->label('Reject & Return')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn () => $this->record->isSubmitted() && $this->record->approval_status !== 'approved')
                ->form([
                    \Filament\Forms\Components\Textarea::make('approval_notes')
                        ->label('Rejection Reason (Required)')
                        ->required()
                        ->rows(3),
                ])
                ->action(function (array $data) {
                    $this->record->sendBackToStreamer($data['approval_notes']);
                    Notification::make()
                        ->title('Report rejected')
                        ->body('Report returned to streamer for revisions.')
                        ->warning()
                        ->send();

                    $this->refresh();
                });

            // The answer to a streamer asking for their report back. It used to
            // be invisible on an approved report, which is precisely where the
            // question gets asked — the edit window has long closed by then —
            // so the only way to grant one was Reject & Return: a fault on a
            // report nobody had faulted, and its stock un-posted with it.
            $actions[] = Action::make('reopen_for_edit')
                ->label(fn () => $this->record->hasPendingRevisionRequest() ? 'Approve Edit Request' : 'Reopen for Editing')
                ->icon('heroicon-o-lock-open')
                ->color('warning')
                ->badge(fn () => $this->record->hasPendingRevisionRequest() ? 'Requested' : null)
                ->visible(fn () => ! $this->record->canStreamerEdit() && $this->record->isSubmitted())
                ->requiresConfirmation()
                ->modalHeading(fn () => $this->record->hasPendingRevisionRequest() ? 'Approve this edit request' : 'Reopen for editing')
                ->modalDescription(fn () => trim(
                    ($this->record->revision_reason ? "They said: “{$this->record->revision_reason}”\n\n" : '')
                    . 'The report stays as filed and its stock stays posted — the streamer just gets the edit window back.'
                ))
                ->modalSubmitActionLabel('Reopen')
                ->action(function () {
                    $this->record->reopenForEditing();
                    Notification::make()
                        ->title('Report reopened')
                        ->body('The streamer can edit it again and has been told.')
                        ->success()
                        ->send();
                    $this->refresh();
                });

            // Turning a request down is an answer too. Without it the only way
            // to clear one was to grant it.
            $actions[] = Action::make('decline_edit_request')
                ->label('Decline Edit Request')
                ->icon('heroicon-o-hand-raised')
                ->color('gray')
                ->visible(fn () => $this->record->hasPendingRevisionRequest())
                ->form([
                    \Filament\Forms\Components\Textarea::make('reason')
                        ->label('Why not? (the streamer sees this)')
                        ->rows(3)
                        ->required(),
                ])
                ->action(function (array $data) {
                    $this->record->declineRevisionRequest($data['reason']);
                    Notification::make()
                        ->title('Edit request declined')
                        ->body('The streamer has been told; the report stays as filed.')
                        ->success()
                        ->send();
                    $this->refresh();
                });
        }

        // A show supervisor can send someone else's submitted report back with
        // a note. Approving stays with admins: approval is what releases pay.
        if (StreamerLogResource::supervisorViewingOthers($this->record)) {
            $actions[] = Action::make('supervisor_send_back')
                ->label('Send back for changes')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->visible(fn () => $this->record->isSubmitted() && $this->record->approval_status !== 'approved')
                ->form([
                    \Filament\Forms\Components\Textarea::make('approval_notes')
                        ->label('What needs fixing (required)')
                        ->required()
                        ->rows(3),
                ])
                ->action(function (array $data) {
                    abort_unless(StreamerLogResource::supervisorViewingOthers($this->record)
                        && $this->record->isSubmitted() && $this->record->approval_status !== 'approved', 403);
                    $this->record->sendBackToStreamer($data['approval_notes']);
                    Notification::make()->title('Report sent back')->body('The streamer can edit it and submit again.')->warning()->send();
                    $this->refresh();
                });
        }

        return $actions;
    }

    public function getSubheading(): ?string
    {
        /** @var StreamerLogEntry $record */
        $record = $this->record;
        $isStreamer = auth()->user()?->isStreamer() && !auth()->user()?->isAdmin();

        if ($isStreamer) {
            if ($record->approval_status === 'rejected') {
                return '🔄 Admin requested changes. Please review the notes and make corrections, then resubmit.';
            }

            if (!$record->isSubmitted()) {
                return '📋 Add and edit your items. When done, submit for admin review using the button above.';
            }

            if (StreamerLogResource::isLockedForCurrentUser($record)) {
                $minutesLeft = $record->getMinutesUntilEditWindowCloses();
                if ($minutesLeft > 0) {
                    return "🔒 Submitted! You can still edit for {$minutesLeft} more minutes. After that, request edit permission from admins.";
                }
                return '🔒 Edit window closed. Request edit permission from admins if you need to make changes.';
            }

            if ($record->isSubmitted()) {
                $minutesLeft = $record->getMinutesUntilEditWindowCloses();
                if ($minutesLeft > 0) {
                    return "✓ Submitted! Edit window open for {$minutesLeft} more minutes.";
                }
            }
        }

        if ($record->status === 'pending') {
            $total = $record->show?->orders()->count() ?? 0;
            $mapped = $record->show?->orders()->whereNotNull('inventory_item_id')->count() ?? 0;

            $mappingProgress = $total > 0
                ? "{$mapped}/{$total} items mapped"
                : 'No items to map';

            return "Streamer submitted {$total} item(s). Review and approve.";
        }

        if ($record->status === 'streamer_reviewed') {
            return 'Awaiting admin review and approval of this streamer log entry.';
        }

        if ($record->status === 'admin_approved' && $record->needsFulfillmentReview()) {
            return 'Pending fulfillment team review of PWE/label counts.';
        }

        return null;
    }

    public function getHeadingHtml(): string
    {
        /** @var StreamerLogEntry $record */
        $record = $this->record;
        $show = $record->show;

        $progressData = match($record->status) {
            'pending' => [
                'current' => 1,
                'total' => 3,
                'steps' => ['Map Items', 'Fill Costs', 'Review'],
            ],
            'streamer_reviewed' => [
                'current' => 2,
                'total' => 3,
                'steps' => ['Map Items', 'Admin Review', 'Complete'],
            ],
            'admin_approved' => [
                'current' => 3,
                'total' => 3,
                'steps' => ['Map Items', 'Admin Review', 'Complete'],
            ],
            default => [
                'current' => 1,
                'total' => 3,
                'steps' => ['Map Items', 'Admin Review', 'Complete'],
            ],
        };

        $progressHtml = view('components.workflow-progress', $progressData)->render();

        return <<<HTML
            <div>
                <h1 class="text-3xl font-bold">{{ $show?->title ?? 'Streamer Log' }}</h1>
                <div class="mt-4">
                    {$progressHtml}
                </div>
            </div>
        HTML;
    }

    protected function afterSave(): void
    {
        /** @var StreamerLogEntry $record */
        $record = $this->record;

        // Auto-fill gross_revenue from the show if it wasn't set.
        if ($record->gross_revenue === null && $record->show) {
            $record->gross_revenue = $record->show->gross_revenue;
        }

        // Preserve the recorded amount when upstream earnings are not yet known.
        // A calculated zero is still a real result and must be saved.
        if ($record->product_cost !== null && ($calculated = $record->profitShareAmount()) !== null) {
            $record->profit_share_amount = $calculated;
        }
        $record->save();

        // Auto-create a shipping surcharge when packages over $500 are logged.
        if (($record->number_of_packages_over_500 ?? 0) > 0 && $record->show && $record->streamer) {
            app(ShippingSurchargeService::class)->createForShow(
                $record->show,
                $record->streamer,
                $record->number_of_packages_over_500,
                "Auto from streamer log #{$record->id}",
            );
        }
    }

    public function getBreadcrumbs(): array
    {
        $breadcrumbs = [
            route('filament.admin.resources.streamer-logs.index') => 'Streamer Logs',
        ];

        if ($this->record->show) {
            $breadcrumbs[null] = $this->record->show->title ?: 'Untitled Show';
        }

        return $breadcrumbs;
    }

    public function removeItem(int $orderId): void
    {
        $order = \App\Models\WhatnotShowOrder::find($orderId);
        if ($order && $order->show_id === $this->record->show_id) {
            $order->delete();
            Notification::make()
                ->title('Item removed')
                ->body('The item has been removed from this show.')
                ->info()
                ->send();
            $this->refresh();
        }
    }
}
