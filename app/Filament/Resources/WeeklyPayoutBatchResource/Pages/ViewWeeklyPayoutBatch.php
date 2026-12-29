<?php

namespace App\Filament\Resources\WeeklyPayoutBatchResource\Pages;

use App\Filament\Pages\PayrollOverview;
use App\Filament\Resources\WeeklyPayoutBatchResource;
use App\Models\WeeklyPayoutBatch;
use App\Services\AdpExportService;
use App\Services\PayRunAutomationService;
use App\Services\PayRunReadinessService;
use App\Services\PayoutService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ViewWeeklyPayoutBatch extends ViewRecord
{
    protected static string $resource = WeeklyPayoutBatchResource::class;
    protected string $view = 'filament.resources.weekly-payout-batch-resource.pages.view-pay-run-workspace';

    public int $peoplePage = 1;
    public string $peopleSearch = '';
    public const PEOPLE_PER_PAGE = 8;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Charges approved since the draft was built show up when it is opened.
        if ($this->record->status === 'draft') {
            try {
                app(\App\Services\PayRunLedgerChargeService::class)->sync($this->record);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function updatedPeopleSearch(): void
    {
        $this->peoplePage = 1;
    }

    public function previousPeoplePage(): void
    {
        $this->peoplePage = max(1, $this->peoplePage - 1);
    }

    public function nextPeoplePage(int $lastPage): void
    {
        $this->peoplePage = min(max(1, $lastPage), $this->peoplePage + 1);
    }

    public int $showsPage = 1;

    public function previousShowsPage(): void
    {
        $this->showsPage = max(1, $this->showsPage - 1);
    }

    public function nextShowsPage(): void
    {
        $this->showsPage++;
    }

    public function periodShows(): ?\Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $run = $this->record;
        if ($run->status !== 'draft' || $run->kind === 'other') {
            return null;
        }

        return \App\Models\Show::query()
            ->inPayrollPeriod($run->week_start, $run->week_end)
            ->where('status', '!=', 'cancelled')
            ->whereHas('streamers', fn ($q) => $q->when($run->business_id, fn ($q) => $q->where('business_id', $run->business_id)))
            ->with(['streamers' => fn ($q) => $q->when($run->business_id, fn ($q) => $q->where('business_id', $run->business_id)), 'streamerLogEntry', 'channel'])
            ->orderBy('show_date')->orderBy('id')
            ->paginate(12, ['*'], 'showsPage', max(1, $this->showsPage));
    }

    public function periodShowStatus(\App\Models\Show $show): string
    {
        if ($this->record->payouts->contains('show_id', $show->id)) {
            return 'Included in pay';
        }
        if (! $show->is_operational) {
            return 'Historical — outside payroll';
        }
        $report = $show->streamerLogEntry;
        if ($report?->status === 'changes_requested') {
            return 'Changes requested';
        }
        if (! $report?->submitted_at && $report?->status !== 'admin_approved') {
            return 'Needs report';
        }
        if ($report->status !== 'admin_approved' && $report->approval_status !== 'approved') {
            return 'Needs approval';
        }
        return 'Pending payroll review';
    }

    public function getTitle(): string
    {
        $start = $this->record->week_start?->format('M j');
        $end = $this->record->week_end?->format('M j, Y');
        $business = $this->record->business_id ? $this->record->businessLabel() : null;
        $kind = $this->record->kind ? ' · ' . $this->record->kindLabel() : '';
        return $start && $end ? "Pay Run · {$start}–{$end}" : 'Pay Run';
    }

    public function getSubheading(): ?string
    {
        $status = WeeklyPayoutBatch::statusLabels()[$this->record->status] ?? ucfirst((string) $this->record->status);
        $entries = $this->record->payouts()->count();
        $total = '$' . number_format((float) $this->record->total_payout, 2);
        return ($this->record->business_id ? $this->record->businessLabel() . " · " : "") . ($this->record->kind ? $this->record->kindLabel() . " · " : "") . "{$status} · {$entries} payout " . ($entries === 1 ? 'entry' : 'entries') . " · {$total} total";
    }

    public function assistantAndTipSummary(): array
    {
        $summary = app(\App\Services\AssistantPayrollSummary::class);
        return [
            'assistants' => $summary->hours($this->record->week_start->toDateString(), $this->record->week_end->toDateString())->all(),
            'tip_channels' => $this->tipsByChannel(),
        ];
    }

    /**
     * Ledger tips per channel over the run's dates, for the run's business
     * (every business for a run from before businesses). Channels are shared,
     * so another business's tips never show on this run.
     *
     * @return list<array{channel: string, net: int}>
     */
    private function tipsByChannel(): array
    {
        $report = app(\App\Services\LedgerTipReport::class)->between(
            $this->record->week_start->toDateString(),
            $this->record->week_end->toDateString(),
            'all',
            $this->record->business_id ? (string) $this->record->business_id : 'all',
            false,
        );

        return collect($report['rows'])
            ->groupBy('channel')
            ->map(fn ($rows, $channel) => ['channel' => $channel, 'net' => (int) $rows->sum('net')])
            ->sortBy('channel')
            ->values()
            ->all();
    }

    /**
     * Verified tips for the people on this run only: a streamer who is not
     * on the run (another business, or not paid here) is left out.
     *
     * @return list<array{streamer_id:int,streamer:string,business_id:mixed,entries:int,credits:int,debits:int,net:int}>
     */
    public function runStreamerTips(): array
    {
        $onRun = $this->record->payouts()->whereNotNull('streamer_id')->distinct()->pluck('streamer_id')->map(fn ($id) => (int) $id)->all();
        $rows = app(\App\Services\LedgerTipReport::class)->byStreamer(
            $this->record->week_start->toDateString(),
            $this->record->week_end->toDateString(),
            'all',
            $this->record->business_id ? (string) $this->record->business_id : 'all',
            false,
        );

        return array_values(array_filter($rows, fn ($row) => in_array((int) $row['streamer_id'], $onRun, true)));
    }

    /** Whatnot net on this run's business's shows in the period, per channel. */
    public function businessNet(): array
    {
        $businessId = $this->record->business_id ?: \App\Services\BusinessChannelNet::vcxId();

        return app(\App\Services\BusinessChannelNet::class)->between($businessId,
            $this->record->week_start->toDateString(), $this->record->week_end->toDateString());
    }

    /**
     * VCX's Vortex Breaks + Vortex Cards Whatnot net for this run's dates,
     * shown on VCX pay runs. Only the two pair channels are listed.
     */
    public function vcxPairNet(): ?array
    {
        $vcxId = \App\Services\BusinessChannelNet::vcxId();
        if (! $vcxId) return null;
        $net = app(\App\Services\BusinessChannelNet::class)->between($vcxId,
            $this->record->week_start->toDateString(), $this->record->week_end->toDateString());
        $net['channels'] = array_values(array_filter($net['channels'],
            fn ($c) => \App\Services\BusinessChannelNet::isPairChannel($c['channel'])));

        return $net;
    }

    /**
     * Every ledger charge behind the business card's channel chargebacks, in
     * a popup with a channel filter. Opened with { channel: 'Vortex Cards' }
     * to start on one channel.
     */
    public function channelChargebacksAction(): Action
    {
        return Action::make('channelChargebacks')->label('Ledger chargebacks')->icon('heroicon-o-receipt-refund')
            ->modalHeading(fn () => ($this->businessNet()['business'] ?? 'Business').' · ledger chargebacks')
            ->modalDescription(fn () => 'Approved charges on shows hosted '.$this->record->week_start?->format('M j').' – '.$this->record->week_end?->format('M j').'. They come off the channel, not anyone\'s pay.')
            ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(function (array $arguments) {
                $businessId = $this->record->business_id ?: \App\Services\BusinessChannelNet::vcxId();
                $lines = app(\App\Services\BusinessChannelNet::class)->chargebackLines($businessId,
                    $this->record->week_start->toDateString(), $this->record->week_end->toDateString());

                return view('filament.resources.weekly-payout-batch-resource.pages.ledger-chargebacks-modal', [
                    'lines' => array_map(fn ($l) => $l + ['group' => $l['channel']], $lines),
                    'channel' => (string) ($arguments['channel'] ?? ''),
                    'allLabel' => 'All channels',
                    'emptyText' => 'No ledger chargebacks on this business\'s shows in this period.',
                ]);
            });
    }

    /**
     * Every ledger chargeback on this run (Estill), by streamer: what each
     * will have withheld, what moves to the next run, what was removed.
     * Opened with { streamer: 'Name' } to start on one person.
     */
    public function runChargebacksAction(): Action
    {
        return Action::make('runChargebacks')->label('Ledger chargebacks')->icon('heroicon-o-receipt-refund')
            ->modalHeading('Ledger chargebacks on this pay run')
            // Edit / Remove open on top of this list, which stays open behind them.
            ->registerModalActions([$this->editLedgerChargeAction(), $this->removeLedgerChargeAction()])
            ->modalDescription(fn () => $this->record->status === 'draft'
                ? 'Approved charges dated '.$this->record->week_start?->format('M j').' – '.$this->record->week_end?->format('M j').', plus any carried from an earlier run. Edit, remove or restore any of them here.'
                : 'What this run withheld for ledger chargebacks.')
            ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(function (array $arguments) {
                $run = $this->record;
                $rows = app(\App\Services\PayRunLedgerChargeService::class)->rows($run);
                $rows->loadMissing(['streamer:id,name', 'show.channel:id,name']);
                $plan = $run->status === 'draft' ? (app(\App\Services\PayoutService::class)->previewFinalization($run)['ledger_plan'] ?? []) : [];
                $carriedIds = collect($plan)->pluck('carried')->flatten()->all();
                $labels = \App\Services\LedgerChargeReport::LABELS;
                $canManage = $this->canManageLedgerCharges();

                $lines = $rows->map(function ($row) use ($carriedIds, $labels, $canManage) {
                    $entry = $row->ledgerEntry;
                    [$status, $tone] = match (true) {
                        $row->status === 'removed' => ['Removed', null],
                        $row->status === 'deducted' => ['Withheld', 'ok'],
                        $row->status === 'carried' || in_array($row->id, $carriedIds, true) => ['Next run', 'warn'],
                        (float) $row->amount < 0 => ['Gives back', 'ok'],
                        default => ['Will deduct', 'bad'],
                    };
                    $name = $row->streamer?->name ?? 'Unassigned';

                    return [
                        'id' => $row->id,
                        'group' => $name,
                        'streamer' => $name,
                        'channel' => $row->show?->channel?->name,
                        'date' => $entry?->created_date?->toDateString(),
                        'show' => $row->show?->title ?: ($entry?->transaction_type ?: 'Ledger charge'),
                        'category' => $labels[$row->category] ?? ucfirst((string) $row->category),
                        'type' => $row->show ? $entry?->transaction_type : null,
                        'message' => trim(($entry?->message ?? '').($row->reason ? ' — '.$row->reason : '')) ?: null,
                        'order' => $entry?->whatnot_order_id,
                        'amount' => round((float) ($row->status === 'deducted' ? $row->deducted_amount : $row->amount), 2),
                        'status' => $status,
                        'tone' => $tone,
                        'off' => $row->status === 'removed',
                        'can' => $canManage && in_array($row->status, ['pending', 'removed'], true),
                    ];
                })->values()->all();

                return view('filament.resources.weekly-payout-batch-resource.pages.ledger-chargebacks-modal', [
                    'lines' => $lines,
                    'channel' => (string) ($arguments['streamer'] ?? ''),
                    'allLabel' => 'Everyone',
                    'emptyText' => 'No ledger chargebacks on this pay run.',
                ]);
            });
    }

    /**
     * The pay run's history, newest first: what was done to it (finalized,
     * exported, chargebacks edited, inputs edited, overrides) and every change
     * to a pay amount on it, with who did it.
     *
     * @return list<array{when: \Illuminate\Support\Carbon, who: ?string, title: string, detail: ?string, tone: string}>
     */
    /** Friendly names for the things people do to a pay run. */
    private const HISTORY_LABELS = [
        'Payout manually overridden in Pay Run' => ['Pay amount changed', 'heroicon-m-pencil-square', 'info'],
        'Show payroll inputs edited from draft pay run' => ['Show inputs edited', 'heroicon-m-adjustments-horizontal', 'info'],
        'Draft loan deductions updated' => ['Loan deductions changed', 'heroicon-m-banknotes', 'info'],
        'Other payment added' => ['Other payment added', 'heroicon-m-plus-circle', 'ok'],
        'Pay change carried onto this run' => ['Pay change carried in', 'heroicon-m-arrow-uturn-right', 'info'],
        'Ledger chargeback edited' => ['Chargeback edited', 'heroicon-m-pencil-square', 'accent'],
        'Ledger chargeback removed' => ['Chargeback removed', 'heroicon-m-x-circle', 'warn'],
        'Ledger chargeback restored' => ['Chargeback restored', 'heroicon-m-arrow-path', 'accent'],
        'Pay Run finalized with open warnings' => ['Finalized with open warnings', 'heroicon-m-exclamation-triangle', 'warn'],
        'ADP CSV exported' => ['ADP file exported', 'heroicon-m-arrow-down-tray', 'muted'],
    ];

    /** Automatic bookkeeping that is not a change anyone made. */
    private const HISTORY_SKIP = ['Existing Other Pay preserved separately'];

    /**
     * What people did to this run: amounts changed, payments added or removed,
     * chargebacks edited, status moves. The lines the calculator writes on
     * build or recalculate are not listed — they are the run itself.
     *
     * @return list<array{title: string, icon: string, tone: string, person: ?string, show: ?string, from: ?string, to: ?string, reason: ?string, when: mixed, who: ?string}>
     */
    public function history(int $limit = 80): array
    {
        $run = $this->record;
        $payoutIds = $run->payouts()->pluck('id');
        $payoutType = (new \App\Models\Payout)->getMorphClass();
        $runType = $run->getMorphClass();

        $activities = \Spatie\Activitylog\Models\Activity::query()
            ->with('causer')
            ->where(function ($q) use ($run, $payoutIds, $payoutType, $runType) {
                $q->where(fn ($q) => $q->where('subject_type', $runType)->where('subject_id', $run->id))
                    ->orWhere(fn ($q) => $q->where('subject_type', $payoutType)->whereIn('subject_id', $payoutIds)
                        ->whereNotIn('description', ['created', 'updated', 'deleted']));
            })
            ->latest('id')->limit($limit * 3)->get();

        $payouts = $run->payouts()->with(['streamer:id,name', 'show:id,title'])->get()->keyBy('id');
        $streamerNames = \App\Models\Streamer::query()
            ->whereIn('id', $activities->map(fn ($a) => $a->properties['streamer_id'] ?? null)->filter()->unique())
            ->pluck('name', 'id');
        $money = fn ($v) => '$'.number_format((float) $v, 2);
        $rows = [];

        foreach ($activities as $activity) {
            $props = $activity->properties?->toArray() ?? [];
            $payout = $activity->subject_type === $payoutType ? $payouts->get($activity->subject_id) : null;
            $base = ['person' => $payout?->streamer?->name ?? (isset($props['streamer_id']) ? $streamerNames->get($props['streamer_id']) : null),
                'show' => $payout?->show?->title, 'from' => null, 'to' => null, 'reason' => null];
            $row = null;

            if ($activity->description === 'created') {
                if (! $payout) $row = ['title' => 'Pay run created', 'icon' => 'heroicon-m-sparkles', 'tone' => 'muted'] + $base;
            } elseif ($activity->description === 'updated') {
                $new = $props['attributes'] ?? [];
                if (! $payout && array_key_exists('status', $new) && $new['status'] !== 'draft') {
                    $label = \App\Models\WeeklyPayoutBatch::statusLabels()[$new['status']] ?? ucfirst((string) $new['status']);
                    $row = ['title' => 'Marked '.$label, 'icon' => 'heroicon-m-check-circle', 'tone' => 'ok'] + $base;
                }
            } elseif (! in_array($activity->description, self::HISTORY_SKIP, true) && $activity->description !== 'deleted') {
                [$title, $icon, $tone] = self::HISTORY_LABELS[$activity->description] ?? [$activity->description, 'heroicon-m-pencil', 'accent'];
                $row = ['title' => $title, 'icon' => $icon, 'tone' => $tone] + $base;
                if (isset($props['previous_amount'], $props['override_amount'])) {
                    [$row['from'], $row['to']] = [$money($props['previous_amount']), $money($props['override_amount'])];
                } elseif (isset($props['before']['amount'], $props['after']['amount']) && $props['before']['amount'] != $props['after']['amount']) {
                    [$row['from'], $row['to']] = [$money($props['before']['amount']), $money($props['after']['amount'])];
                } elseif (isset($props['amount']) && is_numeric($props['amount'])) {
                    $row['to'] = $money($props['amount']);
                }
                $row['reason'] = filled($props['reason'] ?? null) ? (string) $props['reason'] : null;
            }

            if ($row === null) continue;
            $rows[] = $row + ['when' => $activity->created_at, 'who' => $activity->causer?->name];
            if (count($rows) >= $limit) break;
        }

        return $rows;
    }

    public function canManageLoanDeductions(): bool
    {
        return $this->record->status === 'draft' && (auth()->user()?->isAdmin() ?? false)
            && WeeklyPayoutBatchResource::canEdit($this->record);
    }

    /** Ledger chargebacks on a draft run can be changed by whoever can manage its loans. */
    public function canManageLedgerCharges(): bool
    {
        return $this->canManageLoanDeductions();
    }

    private function ledgerCharge(array $arguments): \App\Models\PayRunLedgerCharge
    {
        abort_unless($this->canManageLedgerCharges(), 403);

        return \App\Models\PayRunLedgerCharge::query()->where('weekly_payout_batch_id', $this->record->id)
            ->findOrFail((int) ($arguments['charge_id'] ?? 0));
    }

    public function editLedgerChargeAction(): Action
    {
        return Action::make('editLedgerCharge')->label('Edit chargeback')->icon('heroicon-o-pencil-square')
            ->visible(fn () => $this->canManageLedgerCharges())
            ->modalHeading('Edit ledger chargeback')->modalWidth('md')
            ->modalDescription('Changes the amount taken from this pay run only. The Whatnot ledger itself is not changed. A negative amount gives money back.')
            ->fillForm(fn (array $arguments) => ['amount' => (float) $this->ledgerCharge($arguments)->amount, 'reason' => ''])
            ->schema([
                TextInput::make('amount')->label('Amount to take')->numeric()->required()->prefix('$')->step(0.01),
                Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(2),
            ])
            ->modalSubmitActionLabel('Save')
            ->action(function (array $data, array $arguments): void {
                app(\App\Services\PayRunLedgerChargeService::class)->edit($this->ledgerCharge($arguments), $data['amount'], (string) $data['reason']);
                Notification::make()->title('Chargeback updated')->success()->send();
            });
    }

    public function removeLedgerChargeAction(): Action
    {
        return Action::make('removeLedgerCharge')->label('Remove chargeback')->icon('heroicon-o-x-mark')->color('danger')
            ->visible(fn () => $this->canManageLedgerCharges())
            ->modalHeading('Remove this chargeback')->modalWidth('md')
            ->modalDescription('It will not be taken from pay, now or on a later run. It stays listed on this run and in Ledger Charges as removed, with your note.')
            ->schema([Textarea::make('reason')->label('Note')->required()->maxLength(500)->rows(2)->placeholder('e.g. Whatnot refunded the shipping; not the streamer\'s fault')])
            ->modalSubmitActionLabel('Remove')
            ->action(function (array $data, array $arguments): void {
                app(\App\Services\PayRunLedgerChargeService::class)->remove($this->ledgerCharge($arguments), (string) $data['reason']);
                Notification::make()->title('Chargeback removed')->body('Kept on the run as a note.')->success()->send();
            });
    }

    public function restoreLedgerCharge(int $chargeId): void
    {
        app(\App\Services\PayRunLedgerChargeService::class)->restore($this->ledgerCharge(['charge_id' => $chargeId]));
        Notification::make()->title('Chargeback restored')->success()->send();
    }

    public function loanDeductionsAction(): Action
    {
        return Action::make('loanDeductions')->label('Loan Deductions')->icon('heroicon-o-banknotes')
            ->visible(fn () => $this->canManageLoanDeductions())
            ->modalHeading('Loan deductions for this pay run')
            ->modalDescription('Choose what to deduct from this pay run only. Regular loan amounts and repayment schedules are not changed.')
            ->modalSubmitActionLabel('Save deductions')
            ->fillForm(function (array $arguments): array {
                abort_unless($this->canManageLoanDeductions(), 403);
                $id = (int) ($arguments['streamer_id'] ?? 0);
                $this->record->payouts()->where('streamer_id', $id)->firstOrFail();
                $values = $this->record->loan_deduction_overrides ?? [];
                $data = ['reason' => ''];
                foreach (\App\Models\StreamerLoan::where('streamer_id', $id)->where('status', 'active')->get() as $loan) {
                    $amount = $values[$loan->id]['amount'] ?? null;
                    $data['mode_'.$loan->id] = $amount === null ? 'automatic' : ((float) $amount === 0.0 ? 'hold' : 'custom');
                    $data['loan_'.$loan->id] = $amount;
                }
                return $data;
            })
            ->schema(function (array $arguments): array {
                abort_unless($this->canManageLoanDeductions(), 403);
                $id = (int) ($arguments['streamer_id'] ?? 0);
                $payout = $this->record->payouts()->where('streamer_id', $id)->orderBy('id')->firstOrFail();
                $fields = [];
                foreach (\App\Models\StreamerLoan::where('streamer_id', $id)->where('status', 'active')->orderBy('id')->get() as $loan) {
                    $mode = 'mode_'.$loan->id;
                    $fields[] = \Filament\Schemas\Components\Section::make($loan->label)
                        ->description('Remaining balance: $'.number_format((float) $loan->remaining_balance, 2).' · '.($loan->deduct_from_payout ? 'Regular repayment: $'.number_format((float) $loan->weekly_repayment, 2).' '.($loan->repayment_frequency ?: 'weekly') : 'No automatic deduction'))
                        ->schema([
                            Select::make($mode)->label('This pay run')->options([
                                'automatic' => 'Use regular deduction',
                                'custom' => 'Change amount for this run',
                                'hold' => 'Hold off this pay run',
                            ])->default('automatic')->required()->native(false)->live(),
                            TextInput::make('loan_'.$loan->id)->label('Deduct this amount')->prefix('$')->numeric()->minValue(0)->maxValue((float) $loan->remaining_balance)->step(0.01)
                                ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get) => $get($mode) === 'custom')
                                ->required(fn (\Filament\Schemas\Components\Utilities\Get $get) => $get($mode) === 'custom'),
                        ]);
                }
                $fields[] = Textarea::make('reason')->label('Note (optional)')->maxLength(500)->rows(2);
                return $fields;
            })
            ->action(function (array $data, array $arguments): void {
                abort_unless($this->canManageLoanDeductions(), 403);
                $amounts = [];
                foreach ($data as $key => $value) {
                    if (! preg_match('/^mode_(\d+)$/', $key, $matches)) continue;
                    $id = (int) $matches[1];
                    abort_unless(in_array($value, ['automatic', 'custom', 'hold'], true), 422);
                    $amounts[$id] = match ($value) {
                        'automatic' => null,
                        'hold' => 0,
                        'custom' => $data['loan_'.$id] ?? throw \Illuminate\Validation\ValidationException::withMessages(['loan_'.$id => 'Enter an amount.']),
                    };
                }
                app(PayoutService::class)->saveLoanDeductionOverrides($this->record, (int) ($arguments['streamer_id'] ?? 0), $amounts, trim((string) ($data['reason'] ?? '')) ?: 'One-time pay run deduction adjustment');
                Notification::make()->title('Loan deductions saved')->body('Expected net pay updated. Loan balances change at finalization.')->success()->send();
            });
    }

    /**
     * Recalculate one show's draft pay from the Resolve blockers modal — the
     * fix for a "stale" line without re-running the whole pay run.
     */
    public function recalculateBlockedShow(int $showId): void
    {
        abort_unless($this->record->status === 'draft' && WeeklyPayoutBatchResource::canEdit($this->record), 403);
        abort_unless($this->record->payouts()->where('show_id', $showId)->exists(), 404);

        $show = \App\Models\Show::query()->with(['streamerLogEntry', 'streamers', 'channel'])->findOrFail($showId);
        app(PayoutService::class)->calculateForShow($show);
        $this->record->refresh();
        $this->record->recalculateTotal();

        Notification::make()->title('Recalculated '.$show->title)->success()->send();
    }

    protected function getHeaderWidgets(): array { return []; }
    public function getWidgetData(): array { return ['record' => $this->record]; }

    protected function getHeaderActions(): array
    {
        $resolveBlockers = Action::make('resolve_blockers')->label('Resolve Blockers')->icon('heroicon-o-wrench-screwdriver')->color('warning')
            ->visible(fn () => $this->record->status === 'draft' && app(PayRunReadinessService::class)->problems($this->record) !== [])
            ->modalHeading('Resolve blockers')
            ->modalDescription('Every show in this run that still has something open, with a way to fix it from here. Links open in a new tab; come back and press Recheck.')
            ->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(fn () => view('filament.resources.weekly-payout-batch-resource.pages.resolve-blockers', [
                'breakdown' => app(PayRunReadinessService::class)->breakdown($this->record),
                'blockedUrl' => PayrollOverview::getUrl(['workflow' => 'blocked']),
            ]));

        $finalize = Action::make('finalize')->label('Finalize Pay Run')->icon('heroicon-o-lock-closed')->color('warning')
            ->visible(fn () => $this->record->status === 'draft' && app(PayRunReadinessService::class)->problems($this->record) === [])
            ->requiresConfirmation()->modalHeading('Finalize this pay run')
            ->modalDescription('This weekly Pay Run is fully signed off and current. Finalizing locks the payout amounts and marks all payouts as approved. This cannot be undone.')
            ->modalSubmitActionLabel('Finalize')->action(function () {
                $problems = app(PayRunReadinessService::class)->problems($this->record);
                if ($problems !== []) {
                    Notification::make()->title('Pay Run is not ready to finalize')->body(count($problems) . ' blocker(s) still need attention.')->danger()->persistent()->send();
                    return;
                }
                app(PayoutService::class)->finalizeBatch($this->record);
                $this->record->refresh();
                Notification::make()->title('Pay run finalized.')->success()->send();
            });

        // Finalize over open readiness warnings — a show nobody filed a report
        // for, a profit-based line without confirmed cost, a stale line. The
        // amounts are locked as they stand (no recalculation: that would drop
        // the blocked shows from the run), and the reason plus every warning
        // is written onto the pay run so the decision can be found later.
        $finalizeAnyway = Action::make('finalize_anyway')->label('Finalize Anyway')->icon('heroicon-o-exclamation-triangle')->color('danger')
            ->visible(fn () => $this->record->status === 'draft'
                && ((auth()->user()?->isAdmin() ?? false) || (auth()->user()?->isOwner() ?? false))
                && WeeklyPayoutBatchResource::canEdit($this->record)
                && app(PayRunReadinessService::class)->problems($this->record) !== [])
            ->requiresConfirmation()->modalHeading('Finalize with open warnings')->modalWidth('2xl')
            ->modalDescription(fn () => "Amounts are locked exactly as they are now and every payout is approved. This cannot be undone.\n\nStill open:\n\n• "
                . implode("\n• ", app(PayRunReadinessService::class)->problems($this->record))
                . "\n\nProfit-based pay on a show with no confirmed product cost is paid as if the product cost nothing.")
            ->schema([
                Textarea::make('reason')->label('Why finalize now?')->required()->minLength(5)->maxLength(1000)->rows(3)
                    ->placeholder('e.g. Butler confirmed no product was used on these shows'),
            ])
            ->modalSubmitActionLabel('Finalize Anyway')
            ->action(function (array $data): void {
                $user = auth()->user();
                abort_unless($this->record->status === 'draft' && ($user?->isAdmin() || $user?->isOwner()) && WeeklyPayoutBatchResource::canEdit($this->record), 403);
                $problems = app(PayRunReadinessService::class)->problems($this->record);
                app(PayoutService::class)->finalizeBatch($this->record, force: true);
                $this->record->refresh();
                $this->record->update(['notes' => trim(($this->record->notes ? $this->record->notes."\n" : '')
                    .'Finalized anyway by '.($user->name ?? 'an admin').' on '.now()->format('M j, Y g:i A').'. Reason: '.trim((string) $data['reason'])
                    .($problems ? "\nOpen warnings at the time:\n• ".implode("\n• ", $problems) : ''))]);
                activity()->performedOn($this->record)->causedBy($user)
                    ->withProperties(['reason' => trim((string) $data['reason']), 'warnings' => $problems])
                    ->log('Pay Run finalized with open warnings');
                Notification::make()->title('Pay run finalized')->body(count($problems).' warning(s) recorded on the pay run with your reason.')->success()->send();
            });

        $override = Action::make('override_payout')
            ->label('Custom Override')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn () => $this->record->status === 'draft' && $this->record->payouts()->exists())
            ->modalHeading('Override a payout')
            ->modalDescription('Use this for a one-off adjustment. Automatic refreshes will preserve your saved override.')
            ->modalSubmitActionLabel('Apply Override')
            ->schema([
                Select::make('payout_id')
                    ->label('Team Member / Show')
                    ->options(fn () => $this->record->payouts()
                        ->with(['streamer', 'show'])
                        ->get()
                        ->mapWithKeys(fn ($payout) => [
                            $payout->id => ($payout->streamer?->name ?? 'Unknown')
                                . ' — ' . ($payout->show?->title ?? 'No show')
                                . ' — $' . number_format((float) $payout->calculated_payout, 2),
                        ])
                        ->toArray())
                    ->searchable()
                    ->required(),
                TextInput::make('amount')
                    ->label('Override Amount')
                    ->prefix('$')
                    ->numeric()
                    ->minValue(0)
                    ->required(),
                Textarea::make('reason')
                    ->label('Reason')
                    ->rows(3)
                    ->placeholder('Why is this payout being adjusted?')
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(function (array $data): void {
                $payout = $this->record->payouts()->findOrFail($data['payout_id']);
                $before = (float) $payout->calculated_payout;
                $after = round((float) $data['amount'], 2);
                $reason = trim((string) $data['reason']);
                $auditLine = sprintf(
                    'Manual Pay Run override by %s: $%0.2f → $%0.2f. Reason: %s',
                    auth()->user()?->name ?? 'Admin',
                    $before,
                    $after,
                    $reason
                );

                $payout->saveManualDraftEdit([
                    'calculated_payout' => $after,
                    'automatic_calculation' => ['source' => 'manual'],
                    'calculation_notes' => trim(($payout->calculation_notes ? $payout->calculation_notes . "\n\n" : '') . $auditLine),
                ]);

                activity('pay_run')
                    ->causedBy(auth()->user())
                    ->performedOn($payout)
                    ->withProperties([
                        'pay_run_id' => $this->record->id,
                        'previous_amount' => $before,
                        'override_amount' => $after,
                        'reason' => $reason,
                    ])
                    ->log('Payout manually overridden in Pay Run');

                $this->record->recalculateTotal();
                $this->record->refresh();

                Notification::make()
                    ->title('Payout override applied')
                    ->body('$' . number_format($before, 2) . ' → $' . number_format($after, 2) . ' · ' . $reason)
                    ->success()
                    ->send();
            });

        $editInputs = Action::make('edit_show_inputs')
            ->label('Edit Show Inputs')
            ->icon('heroicon-o-pencil-square')
            ->visible(fn () => $this->record->status === 'draft')
            ->modalHeading('Edit show payroll inputs')
            ->modalDescription('Edits the existing show report inputs and recalculates draft payouts for everyone on that show. Already finalized or paid shows cannot be edited. Show duration is not automatically paid hours.')
            ->fillForm(function (array $arguments): array {
                $payout = $this->record->payouts()->with('show.streamerLogEntry')->findOrFail($arguments['payout_id'] ?? 0);
                $log = $payout->show?->streamerLogEntry;
                return [
                    'payout_id' => $payout->id,
                    'hours_streamed' => $log?->hours_streamed,
                    'number_of_shipments' => $log?->number_of_shipments,
                    'label_count' => $log?->label_count,
                    'pwe_count' => $log?->pwe_count,
                    'reason' => '',
                ];
            })
            ->schema([
                TextInput::make('payout_id')->hidden()->required(),
                TextInput::make('hours_streamed')->label('Paid hours')->numeric()->minValue(0)->step(0.01)->nullable(),
                TextInput::make('number_of_shipments')->label('Shipments')->integer()->minValue(0)->nullable(),
                TextInput::make('label_count')->label('Labels')->integer()->minValue(0)->nullable(),
                TextInput::make('pwe_count')->label('PWE')->integer()->minValue(0)->nullable(),
                Textarea::make('reason')->label('Reason for adjustment')->required()->maxLength(1000)->rows(2),
            ])
            ->action(function (array $data): void {
                \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
                    $run = WeeklyPayoutBatch::query()->lockForUpdate()->findOrFail($this->record->id);
                    abort_unless($run->status === 'draft', 403);
                    $payout = $run->payouts()->with('show.streamerLogEntry')->findOrFail((int) $data['payout_id']);
                    $show = $payout->show;
                    abort_unless($show !== null, 422, 'This payout has no show.');
                    $lockedPayoutExists = \App\Models\Payout::query()->where('show_id', $show->id)
                        ->whereHas('batch', fn ($query) => $query->where('status', '!=', 'draft'))->exists();
                    abort_if($lockedPayoutExists, 422, 'This show has finalized payroll; inputs are locked.');
                    $log = $show->streamerLogEntry;
                    abort_unless($log !== null, 422, 'This show has no report yet. Enter its inputs in the show report before editing them here.');
                    $fields = ['hours_streamed', 'number_of_shipments', 'label_count', 'pwe_count'];
                    $before = $log->only($fields);
                    $updates = [];
                    foreach ($fields as $field) {
                        $updates[$field] = ($data[$field] ?? null) === null || $data[$field] === '' ? null : $data[$field];
                    }
                    $log->update($updates);
                    $show->unsetRelation('streamerLogEntry');
                    $show->load(['streamerLogEntry', 'streamers', 'channel']);
                    app(PayoutService::class)->calculateForShow($show);
                    $run->recalculateTotal();
                    activity('pay_run')->causedBy(auth()->user())->performedOn($run)
                        ->withProperties(['show_id' => $show->id, 'payout_id' => $payout->id, 'before' => $before, 'after' => $updates, 'reason' => trim($data['reason'])])
                        ->log('Show payroll inputs edited from draft pay run');
                });
                $this->record->refresh();
                Notification::make()->title('Show inputs saved and draft payouts recalculated')->success()->send();
            });

        $undoFinalization = Action::make('undo_finalization')->label('Undo finalization')
            ->icon('heroicon-o-arrow-uturn-left')->color('warning')
            ->visible(fn () => $this->record->canUndoFinalization(auth()->user()) && $this->record->status === 'finalized')
            ->modalDescription('Return this pay run to Draft so you can correct it or delete it. Confirm that it has not been submitted to ADP or paid.')
            ->schema([\Filament\Forms\Components\Textarea::make('reason')->required()->maxLength(1000)])
            ->modalSubmitActionLabel('Return to draft')
            ->action(function (array $data) {
                try {
                    app(PayoutService::class)->undoFinalization($this->record, $data['reason']);
                } catch (\RuntimeException $exception) {
                    Notification::make()->title('Could not reopen pay run')->body($exception->getMessage())->danger()->send();
                    return;
                }

                $this->record->refresh();
                Notification::make()->title('Pay run returned to draft')->success()->send();
            });

        $markSubmitted = Action::make('mark_submitted')->label('Mark Submitted to ADP')->icon('heroicon-o-arrow-up-tray')->color('info')
            ->visible(fn () => $this->record->status === 'finalized')->requiresConfirmation()->action(function () {
                $updated = \Illuminate\Support\Facades\DB::transaction(function (): bool {
                    $run = $this->record->newQuery()->lockForUpdate()->findOrFail($this->record->id);

                    return $run->status === 'finalized' && $run->update(['status' => 'submitted_to_adp']);
                });
                $this->record->refresh();
                if (!$updated) {
                    Notification::make()->title('This pay run is no longer finalized')->warning()->send();
                    return;
                }
                Notification::make()->title('Marked as submitted to ADP.')->success()->send();
            });

        $markPaid = Action::make('mark_paid')->label('Mark Paid')->icon('heroicon-o-check-badge')->color('success')
            ->visible(fn () => $this->record->status === 'submitted_to_adp')->requiresConfirmation()->action(function () {
                app(PayoutService::class)->markBatchPaid($this->record);
                Notification::make()->title('Pay run marked as paid — team balances updated.')->success()->send();
                // The last of this week's runs to be paid gets the big one; otherwise Pikachu cheers.
                if (\App\Support\Celebrations::allPaidFor($this->record)) \App\Support\Celebrations::fire($this, 'all_paid');
                else $this->dispatch('vx-pika-cheer', text: 'Pika pika! Everyone\'s paid!');
                $this->refreshFormData(['status']); $this->record->refresh();
            });

        $exportAdp = Action::make('export_adp')->label('Export ADP CSV')->icon('heroicon-o-arrow-down-tray')->color('gray')
            ->visible(fn () => in_array($this->record->status, ['finalized', 'submitted_to_adp', 'paid'], true))
            ->action(function (): StreamedResponse {
                $service = app(AdpExportService::class); $csv = $service->exportBatchCsv($this->record); $filename = $service->exportFilename($this->record);
                activity('pay_run')->causedBy(auth()->user())->performedOn($this->record)->log('ADP CSV exported');
                return response()->streamDownload(fn () => print($csv), $filename, ['Content-Type' => 'text/csv']);
            });

        return [
            Action::make('view_report')->label('View Report')->icon('heroicon-o-document-text')
                ->url(fn () => route('financial-reports.pay-run', ['batch' => $this->record->id]))->openUrlInNewTab(),

            $resolveBlockers, $finalize, $finalizeAnyway,
            \App\Filament\Actions\OtherPaymentAction::make($this->record),
            $override, $editInputs, $undoFinalization, $markSubmitted, $markPaid, $exportAdp,
            Action::make('recalculate')->label('Recalculate')->color('gray')->icon('heroicon-o-arrow-path')->visible(fn () => $this->record->status === 'draft')->requiresConfirmation()
                ->modalHeading('Recalculate draft pay run')
                ->modalWidth('md')
                ->modalIcon('heroicon-o-arrow-path')
                ->modalSubmitActionLabel('Recalculate')
                ->modalDescription('Recalculates every show in this run’s date range that has already aired, including shows that still have warnings (missing reports, unconfirmed costs), so you can check the numbers. Finalize waits until the warnings are cleared, or use Finalize Anyway. Manual overrides and explicitly removed payments stay protected. Older unmarked formula amounts can be recalculated by this explicit action.')
                ->action(function () {
                    $result = app(PayRunAutomationService::class)->syncWeek($this->record->week_start, true, $this->record->business_id, $this->record->kind); $this->record->refresh();
                    $parts = [$result['shows_scanned'] . ' eligible show(s)', $result['payouts_attached'] . ' payout(s) added'];
                    if (($result['payouts_detached'] ?? 0) > 0) $parts[] = $result['payouts_detached'] . ' blocked payout(s) removed';
                    $parts[] = count($result['warnings']) . ' warning(s)'; $parts[] = 'total $' . number_format((float)$this->record->total_payout, 2);
                    Notification::make()->title('Pay Run recalculated')->body(implode(' · ', $parts))->success()->send();
                }),
            Action::make('validate_run')->label('Validate Readiness')->color('gray')->icon('heroicon-o-shield-check')->visible(fn () => $this->record->status === 'draft')->modalHeading('Pay Run readiness')->modalSubmitAction(false)->modalCancelActionLabel('Close')
                ->modalDescription(function () { $p = app(PayRunReadinessService::class)->problems($this->record); return $p === [] ? 'Ready to finalize.' : "Needs attention:\n\n• " . implode("\n• ", $p); }),
            Action::make('preview')->label('Preview Pay Run')->color('gray')->icon('heroicon-o-eye')->visible(fn () => $this->record->status === 'draft')->modalHeading('Payout preview')->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
                ->modalContent(fn () => view('filament.payout-preview', [
                    'preview' => app(PayoutService::class)->previewFinalization($this->record),
                    'payoutLines' => $this->record->payouts()->with(['show.streamerLogEntry'])->orderBy('id')->get(),
                ])),
            ActionGroup::make([
                Action::make('split_by_business')->label('Split by business')->icon('heroicon-o-building-office-2')
                    ->visible(fn () => $this->record->status === 'draft' && $this->record->business_id === null && \App\Support\BusinessContext::available()->isNotEmpty())
                    ->requiresConfirmation()->modalHeading('Split this Pay Run by business')
                    ->modalDescription('Each business gets its own Pay Run for these dates, holding only its own people, so one can be finalized and paid without the other. Pay for anyone not in a business yet is taken out until they are assigned.')
                    ->action(function () {
                        try {
                            $result = app(PayRunAutomationService::class)->splitByBusiness($this->record, \App\Support\BusinessContext::currentId());
                        } catch (\Throwable $e) {
                            Notification::make()->title('Could not split this Pay Run')->body($e->getMessage())->danger()->send();
                            return;
                        }
                        $runs = collect($result['runs'])->map(fn ($run) => '#' . $run->id . ' ' . $run->businessLabel())->implode(', ');
                        Notification::make()->title('Pay Run split by business')
                            ->body('Runs: ' . $runs . ($result['unassigned'] !== [] ? '. Not in a business yet (taken out): ' . implode(', ', $result['unassigned']) : ''))
                            ->success()->persistent()->send();
                        $this->record->refresh();
                    }),
                EditAction::make()->label('Edit Details')->visible(fn () => $this->record->status === 'draft'),
                DeleteAction::make()->label('Delete Draft')->visible(fn () => $this->record->status === 'draft'),
            ])->label('More')->icon('heroicon-o-ellipsis-horizontal')->button()->color('gray')->visible(fn () => $this->record->status === 'draft'),
        ];
    }
}
