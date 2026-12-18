<?php

namespace App\Filament\Resources\FulfillmentResource\Pages;

use App\Filament\Resources\FulfillmentResource;
use App\Models\Show;
use App\Services\FulfillmentRunService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StationBoard extends Page
{
    protected static string $resource = FulfillmentResource::class;
    protected static bool $shouldRegisterNavigation = false;

    public int $record;
    public ?int $stationId = null;
    public ?int $runId = null;
    public ?int $selectedBuyerId = null;
    public string $scanCode = '';
    public string $flagType = 'missing_item';
    public string $flagDetails = '';
    public int $reportedShipments = 0;
    public int $reportedPwes = 0;
    public bool $hardCopyVerified = false;
    public string $splitMethod = 'single';
    public string $splitNotes = '';

    public function canManageHandoff(): bool
    {
        $user = auth()->user();
        return (bool) ($user && ($user->isAdmin() || $user->isFulfillmentAdmin()));
    }

    public function verifyWorksheet(): void
    {
        abort_unless($this->canManageHandoff(), 403);
        $this->validate([
            'reportedShipments' => ['required', 'integer', 'min:0'],
            'reportedPwes' => ['required', 'integer', 'min:0'],
        ]);
        app(\App\Services\FulfillmentPayrollHandoffService::class)->verify(
            auth()->user(), (int) $this->runId, $this->reportedShipments,
            $this->reportedPwes, $this->hardCopyVerified
        );
        Notification::make()->title('Packing worksheet verified')->success()->send();
    }

    public function handoffToPayroll(): void
    {
        abort_unless($this->canManageHandoff(), 403);
        $this->validate([
            'splitMethod' => ['required', 'in:single,even,custom'],
            'splitNotes' => ['nullable', 'string', 'max:2000'],
        ]);
        app(\App\Services\FulfillmentPayrollHandoffService::class)->handoff(
            auth()->user(), (int) $this->runId, $this->splitMethod, $this->splitNotes
        );
        Notification::make()->title('Ready for Micha to review in payroll')->success()->send();
    }


    public function getView(): string
    {
        return 'filament.resources.fulfillment-resource.pages.station-board';
    }

    /**
     * The show, if this person may open it. A show is released for packing
     * when its report is submitted or it is ended, before the report is
     * approved, so this uses the same rule as the Labels tab (any show with a
     * packing run that is not cancelled, or with an approved report), and the
     * same assignment check.
     */
    private function authorizedShow(int|string $record): Show
    {
        $show = FulfillmentResource::shippingQuery()->findOrFail($record);
        abort_unless(FulfillmentResource::canView($show), 403);

        return $show;
    }

    public function mount(int|string $record): void
    {
        $show = $this->authorizedShow($record);
        $this->record = (int) $show->id;
        // The station board is now the Fulfillment Center's own page.
        $run = app(\App\Services\FulfillmentQueue::class)->ensureRun($show, auth()->id());
        $this->redirect(\App\Filament\Pages\FulfillmentStationBoard::getUrl(['run' => $run->id]));
        $this->runId = DB::table('fulfillment_runs')
            ->where('show_id', $show->id)->whereIn('status', ['packing', 'completed'])
            ->orderByRaw("CASE WHEN status = 'packing' THEN 0 ELSE 1 END")
            ->latest('id')->value('id');
    }

    public function getTitle(): string
    {
        return 'Station Board';
    }

    public function startPacking(): void
    {
        $show = $this->authorizedShow($this->record);
        $this->validate(['stationId' => ['required', 'integer', 'exists:fulfillment_stations,id']]);
        try {
            $this->runId = app(FulfillmentRunService::class)->start($show, (int) $this->stationId, auth()->user());
            Notification::make()->title('Packing started')->success()->send();
        } catch (ValidationException $exception) {
            $this->addError('stationId', collect($exception->errors())->flatten()->first() ?? 'Unable to start packing.');
        }
    }

    public function packBuyer(int $buyerId): void
    {
        $this->authorizeActiveRun();
        try {
            app(FulfillmentRunService::class)->markPacked($this->runId, $buyerId, auth()->user());
            Notification::make()->title('Buyer packed')->success()->send();
        } catch (ValidationException $exception) {
            Notification::make()->title('Packing confirmation blocked')
                ->body(collect($exception->errors())->flatten()->first() ?: 'Verify the buyer order before packing.')
                ->warning()->send();
        }
    }

    public function scanBuyerItem(int $buyerId): void
    {
        $this->authorizeActiveRun();
        $this->validate(['scanCode' => ['required', 'string', 'max:128']]);
        try {
            $id = app(\App\Services\FulfillmentVerificationService::class)
                ->verify($this->runId, $buyerId, $this->scanCode, auth()->user());
            $matched = DB::table('fulfillment_verifications')->where('id', $id)->value('result') === 'matched';
            Notification::make()->title($matched ? 'Barcode matched buyer order' : 'Barcode does not match buyer order')
                ->color($matched ? 'success' : 'danger')->send();
            $this->scanCode = '';
        } catch (ValidationException $exception) {
            $this->addError('scanCode', collect($exception->errors())->flatten()->first() ?: 'Scan failed.');
        }
    }

    public function reportIssue(int $buyerId): void
    {
        $this->authorizeActiveRun();
        $this->validate([
            'flagType' => ['required', 'in:missing_item,damaged,wrong_item,wrong_count,cancelled,other'],
            'flagDetails' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        app(\App\Services\FulfillmentFlagService::class)->report(
            auth()->user(), $this->record, $this->flagType, $this->flagDetails, $this->runId, $buyerId,
        );
        $this->reset('flagDetails', 'selectedBuyerId');
        Notification::make()->title('Issue reported — buyer placed on hold')->warning()->send();
    }

    public function finishPacking(): void
    {
        $this->authorizeActiveRun();
        app(FulfillmentRunService::class)->finish($this->runId, auth()->user());
        Notification::make()->title('Show packing complete')->success()->send();
    }

    private function authorizeActiveRun(): void
    {
        abort_unless($this->runId, 404);
        $show = $this->authorizedShow($this->record);
        abort_unless(DB::table('fulfillment_runs')->where('id', $this->runId)
            ->where('show_id', $show->id)->where('status', 'packing')->exists(), 403);
    }

    public function buyerCoverage(int $buyerId): array
    {
        $this->authorizeActiveRun();
        return app(\App\Services\FulfillmentVerificationService::class)->coverage($this->runId, $buyerId);
    }

    public function boardData(): array
    {
        $show = $this->authorizedShow($this->record);
        $run = $this->runId ? DB::table('fulfillment_runs')
            ->join('fulfillment_stations', 'fulfillment_stations.id', '=', 'fulfillment_runs.station_id')
            ->where('fulfillment_runs.id', $this->runId)->where('fulfillment_runs.show_id', $show->id)->whereIn('fulfillment_runs.status', ['packing', 'completed'])
            ->select('fulfillment_runs.*', 'fulfillment_stations.name as station_name')->first() : null;
        $buyers = $run ? DB::table('fulfillment_run_buyers')->where('run_id', $run->id)->orderBy('id')->get() : collect();
        $packers = $run ? DB::table('fulfillment_run_packers')
            ->join('users', 'users.id', '=', 'fulfillment_run_packers.user_id')
            ->where('run_id', $run->id)->pluck('users.name')->all() : [];
        $stations = DB::table('fulfillment_stations')->where('active', true)->orderBy('sort')->get();
        return compact('show', 'run', 'buyers', 'packers', 'stations');
    }
}
