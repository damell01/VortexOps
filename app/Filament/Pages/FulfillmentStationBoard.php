<?php

namespace App\Filament\Pages;

use App\Models\FulfillmentRun;
use App\Models\FulfillmentRunBuyer;
use App\Models\FulfillmentStation;
use App\Services\FulfillmentFlagService;
use App\Services\FulfillmentQueue;
use App\Services\FulfillmentRunService;
use App\Services\FulfillmentVerificationService;
use App\Support\FulfillmentAccess;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The worker's packing screen. Open a show, start packing at a station, and
 * work buyer by buyer: the letter is shown big for the camera, items are
 * scanned against the order, packages are marked packed. Everything is
 * recorded as it happens; nobody writes anything down.
 */
class FulfillmentStationBoard extends Page
{
    /** The page draws its own header. */
    public function getHeading(): string { return ''; }

    protected static ?string $title = 'Station Board';
    protected static ?string $slug = 'fulfillment/station';
    protected static bool $shouldRegisterNavigation = false;

    #[Url(as: 'run')]
    public ?int $runId = null;

    #[Url(as: 'station')]
    public ?int $stationId = null;

    public string $buyerSearch = '';

    /** The buyer list shows a page at a time; null follows the current buyer. */
    public const BUYERS_PER_PAGE = 8;

    public ?int $buyerPage = null;

    public function setBuyerPage(int $page): void
    {
        $pages = max(1, (int) ceil($this->buyers->count() / self::BUYERS_PER_PAGE));
        $this->buyerPage = max(1, min($page, $pages));
    }
    public string $scanCode = '';
    public ?array $flash = null;

    public bool $showFlag = false;

    /** The review screen shown before a show is marked done. */
    public bool $reviewing = false;
    public string $flagType = 'missing_item';
    public string $flagDetails = '';
    public string $flagOrder = '';
    public ?int $flagPackageId = null;

    public string $exceptionNote = '';
    public string $pauseReason = '';
    public ?int $reportedShipments = null;
    public ?int $reportedPwes = null;
    public bool $hardCopyVerified = false;
    public string $splitMethod = 'single';
    public string $splitNotes = '';
    public array $splitAllocations = [];

    public function canManageHandoff(): bool
    {
        $user = auth()->user();
        return (bool) ($user && ($user->isAdmin() || $user->isFulfillmentAdmin()));
    }

    public function verifyWorksheet(): void
    {
        abort_unless($this->canManageHandoff() && $this->run, 403);
        $counts = app(\App\Services\PayoutService::class)->importedShipmentSplit($this->run->show);
        if ($counts !== null) {
            $this->reportedPwes = $counts['pwe'];
            $this->reportedShipments = $counts['pwe'] + $counts['labels'];
        }
        $this->validate(['reportedShipments' => 'required|integer|min:0', 'reportedPwes' => 'required|integer|min:0']);
        $this->act(function () {
            app(\App\Services\FulfillmentPayrollHandoffService::class)->verify(auth()->user(), $this->runId, $this->reportedShipments, $this->reportedPwes, $this->hardCopyVerified);
            $this->say('Packing worksheet verified', true);
        });
    }

    public function handoffToPayroll(): void
    {
        abort_unless($this->canManageHandoff() && $this->run, 403);
        $this->validate(['splitMethod' => 'required|in:single,even,custom', 'splitNotes' => 'nullable|string|max:2000']);
        $this->act(function () {
            app(\App\Services\FulfillmentPayrollHandoffService::class)->handoff(auth()->user(), $this->runId, $this->splitMethod, $this->splitNotes, $this->splitAllocations);
            $this->say('Ready for payroll review', true);
        });
    }

    public static function canAccess(): bool
    {
        return FulfillmentAccess::moduleEnabled() && FulfillmentAccess::isMember(auth()->user());
    }

    public function getView(): string
    {
        return 'filament.pages.fulfillment-station-board';
    }

    public function getTitle(): string
    {
        return 'Packing Details';
    }

    public function mount(): void
    {
        if ($this->runId) {
            $run = FulfillmentRun::query()->findOrFail($this->runId);
            $this->authorizeView($run);
            $this->stationId ??= $run->station_occupied_id ?? $run->station_id;
        } elseif ($this->stationId) {
            $occupied = FulfillmentRun::query()->where('station_occupied_id', $this->stationId)->first();
            if ($occupied) {
                $this->authorizeView($occupied);
                $this->runId = $occupied->id;
            }
        } else {
            // A packer with one show on a station lands straight on it.
            $mine = FulfillmentRun::query()->whereIn('status', FulfillmentRun::ON_STATION)
                ->whereHas('packers', fn ($q) => $q->where('users.id', auth()->id()))->latest('started_at')->first();
            if ($mine) {
                $this->runId = $mine->id;
                $this->stationId = $mine->station_occupied_id;
            }
        }
    }

    private function authorizeView(FulfillmentRun $run): void
    {
        $user = auth()->user();
        abort_unless(FulfillmentAccess::isManager($user) || FulfillmentAccess::canWorkRun($user, $run->id), 403);
    }

    #[Computed]
    public function run(): ?FulfillmentRun
    {
        if (! $this->runId) return null;

        $run = FulfillmentRun::query()->with([
            'show:id,title,show_date,start_time,whatnot_channel_id,status,cover_image_url', 'show.channel:id,name', 'show.streamers:id,name',
            'show.fulfillmentUsers:id,name', 'station:id,name,camera_label', 'packers:id,name', 'acknowledger:id,name', 'approver:id,name',
        ])->find($this->runId);
        if ($run) $this->authorizeView($run);
        return $run;
    }

    #[Computed]
    public function buyers(): \Illuminate\Support\Collection
    {
        if (! $this->run) return collect();

        return FulfillmentRunBuyer::query()->where('run_id', $this->run->id)
            ->withCount(['packages', 'packages as packed_packages_count' => fn ($q) => $q->where('status', 'packed')])
            ->orderBy('id')->get();
    }

    #[Computed]
    public function current(): ?FulfillmentRunBuyer
    {
        $run = $this->run;
        if (! $run) return null;
        $buyer = $run->current_buyer_id ? $this->buyers->firstWhere('id', $run->current_buyer_id) : null;

        return $buyer ?? $this->buyers->first(fn ($b) => $b->status !== 'packed') ?? $this->buyers->first();
    }

    #[Computed]
    public function currentPackages(): \Illuminate\Support\Collection
    {
        return $this->current ? $this->current->packages()->with('shipment:id,whatnot_order_id,tracking_number,carrier,item_count')->get() : collect();
    }

    /**
     * The Whatnot label for each of the current buyer's packages, when the
     * shipment sync has brought one in, and how many times it was opened to
     * print already (so a reprint is visible). Package id => [url, printed].
     */
    #[Computed]
    public function labels(): array
    {
        $packages = $this->currentPackages;
        if ($packages->isEmpty()) return [];
        $raw = \App\Models\Shipment::query()->whereIn('id', $packages->pluck('shipment_id')->filter())->pluck('raw_payload', 'id');
        $printed = \App\Models\FulfillmentEvent::query()->where('run_id', $this->runId)->where('type', 'label_print_requested')
            ->whereIn('package_id', $packages->pluck('id'))->selectRaw('package_id, COUNT(*) as n')->groupBy('package_id')->pluck('n', 'package_id');
        $out = [];
        foreach ($packages as $package) {
            $payload = $raw[$package->shipment_id] ?? null;
            $payload = is_array($payload) ? $payload : (is_string($payload) ? (json_decode($payload, true) ?: []) : []);
            $docs = is_array($payload['documents'] ?? null) ? $payload['documents'] : [];
            $out[$package->id] = [
                'url' => \App\Filament\Resources\FulfillmentResource\Pages\ShippingDesk::safeDocumentUrl($docs['label_url'] ?? null),
                'printed' => (int) ($printed[$package->id] ?? 0),
            ];
        }

        return $out;
    }

    /** The label link was opened to print: kept in the show log (and counted, so reprints show). */
    public function labelPreviewed(int $packageId): void
    {
        $package = $this->currentPackages->firstWhere('id', $packageId);
        abort_unless($package, 404);
        \App\Services\FulfillmentLog::record('label_previewed', $this->runId, auth()->id(), array_filter(['shipment_id' => $package->shipment_id]), $package->buyer_id, $package->id);
    }

    public function labelOpened(int $packageId): void
    {
        $package = $this->currentPackages->firstWhere('id', $packageId);
        abort_unless($package, 404);
        \App\Services\FulfillmentLog::record('label_print_requested', $this->runId, auth()->id(), array_filter(['shipment_id' => $package->shipment_id]), $package->buyer_id, $package->id);
        unset($this->labels);
    }

    #[Computed]
    public function coverage(): ?array
    {
        if (! $this->current || ! $this->run || ! $this->run->isOnStation()) return null;

        return app(FulfillmentVerificationService::class)->coverage($this->run->id, $this->current->id);
    }

    #[Computed]
    public function stations(): \Illuminate\Support\Collection
    {
        return FulfillmentStation::query()->where('active', true)->orderBy('sort')->orderBy('id')
            ->with(['activeRun:id,show_id,station_occupied_id,status', 'activeRun.show:id,title'])->get();
    }

    /** Shows this person can start (ready runs), for the station picker. */
    #[Computed]
    public function startable(): \Illuminate\Support\Collection
    {
        return app(FulfillmentQueue::class)->queueRows(auth()->user())->where('status', FulfillmentRun::READY)->values();
    }

    public function isManager(): bool
    {
        return FulfillmentAccess::isManager(auth()->user());
    }

    public function canWork(): bool
    {
        return $this->run && FulfillmentAccess::canWorkRun(auth()->user(), $this->run->id);
    }

    public function chooseStation(int $stationId): void
    {
        abort_unless(static::canAccess(), 403);
        $occupied = FulfillmentRun::query()->where('station_occupied_id', $stationId)->first();
        if ($occupied) $this->authorizeView($occupied);
        $this->stationId = $stationId;
        if ($occupied) $this->runId = $occupied->id;
        $this->clearComputed();
    }

    public function openRun(int $runId): void
    {
        $run = FulfillmentRun::query()->findOrFail($runId);
        $this->authorizeView($run);
        $this->runId = $run->id;
        $this->clearComputed();
    }

    public function startPacking(): void
    {
        $run = $this->run;
        abort_unless($run, 404);
        $this->authorizeView($run);
        $this->act(function () use ($run) {
            app(FulfillmentRunService::class)->start($run->show, null, auth()->user());
            $this->stationId = null;
            $this->say('Packing started', true);
        });
    }


    /**
     * Give the show back to the shared pool. Packing time and packed buyers
     * stay recorded; the next worker carries on from where this one stopped.
     */
    public function returnToPool(): void
    {
        $run = $this->run;
        abort_unless($run, 404);
        abort_unless($this->canWork(), 403);
        try {
            app(FulfillmentRunService::class)->returnToPool($run->id, auth()->user());
        } catch (ValidationException $e) {
            $this->say(collect($e->errors())->flatten()->first() ?: 'That did not work.', false);
            $this->clearComputed();
            return;
        }
        Notification::make()->title('Show returned to the pool')->body('Your packing time so far is kept.')->success()->send();
        $this->redirect(FulfillmentHome::getUrl());
    }

    public function selectBuyer(int $buyerId): void
    {
        $this->act(fn () => app(FulfillmentRunService::class)->selectBuyer($this->runId, $buyerId, auth()->user()));
        $this->scanCode = '';
    }

    /**
     * Prev / Next only navigates through buyers. Packing is confirmed
     * separately by the explicit packing action or completed verification.
     */
    public function step(int $direction): void
    {
        $current = $this->current;
        $list = $this->buyers->values();
        $index = $list->search(fn ($b) => $b->id === $this->current?->id);
        $next = $list->get(max(0, min($list->count() - 1, ($index === false ? 0 : $index) + $direction)));
        if ($next) $this->selectBuyer($next->id);
    }

    /**
     * Pack the current buyer — all of their packages at once — and bring up the
     * next buyer still to pack. (It used to pack one package per tap.)
     */
    public function packNext(): void
    {
        $buyer = $this->current;
        if (! $buyer || $buyer->status === 'held') return;
        $this->act(function () use ($buyer) {
            $service = app(FulfillmentRunService::class);
            if ($buyer->status !== 'packed') $service->markPacked($this->runId, $buyer->id, auth()->user());
            $this->say("{$buyer->letter} · {$buyer->buyer_username} packed", true);
            $this->clearComputed();
            $list = $this->buyers->values();
            $at = $list->search(fn ($b) => $b->id === $buyer->id);
            // The next one after this buyer still to pack, else any earlier one that was skipped.
            $next = $list->slice(($at === false ? -1 : $at) + 1)->first(fn ($b) => ! in_array($b->status, ['packed', 'held'], true))
                ?? $list->first(fn ($b) => $b->id !== $buyer->id && ! in_array($b->status, ['packed', 'held'], true));
            if ($next) $service->selectBuyer($this->runId, $next->id, auth()->user());
        });
    }

    public function packPackage(int $packageId): void
    {
        $this->act(function () use ($packageId) {
            app(FulfillmentRunService::class)->packPackage($this->runId, $packageId, auth()->user());
            $this->say('Package packed', true);
        });
    }

    public function packBuyer(int $buyerId): void
    {
        $this->act(function () use ($buyerId) {
            app(FulfillmentRunService::class)->markPacked($this->runId, $buyerId, auth()->user());
            $this->say('Buyer packed', true);
        });
    }

    /**
     * One item scanned into the current buyer's package. A right item says what
     * it was and how many of it are in ("Hobby Box ✓ 2 of 3"); a wrong one is
     * rejected with its name. When the last expected item goes in, the buyer is
     * packed and the next one comes up, so a fully scanned order needs no tap.
     */
    public function scan(): void
    {
        $code = trim($this->scanCode);
        $this->scanCode = '';
        if ($code === '' || ! $this->current) return;
        $buyer = $this->current;
        $ok = false;
        $this->act(function () use ($code, $buyer, &$ok) {
            $verifier = app(FulfillmentVerificationService::class);
            try {
                $verifier->verify($this->runId, $buyer->id, $code, auth()->user());
            } catch (\Illuminate\Validation\ValidationException $e) {
                $product = \App\Models\InventoryItem::findByScan($code);
                $message = (string) (collect($e->errors())->flatten()->first() ?: 'That did not work.');
                if ($product && str_starts_with($message, 'Wrong item')) {
                    $message = "Wrong item: {$product->name} is not in {$buyer->letter} · {$buyer->buyer_username}'s order.";
                }
                throw \Illuminate\Validation\ValidationException::withMessages(['barcode' => $message]);
            }
            $ok = true;
            $coverage = $verifier->coverage($this->runId, $buyer->id);
            $product = \App\Models\InventoryItem::findByScan($code);
            $line = collect($coverage['lines'] ?? [])->firstWhere('product_id', $product?->id);
            $what = ($product?->name ?? $code) . ($line ? " ✓ {$line['verified']} of {$line['expected']}" : ' ✓');

            if (($coverage['complete'] ?? false) && ($coverage['supported'] ?? false)) {
                app(FulfillmentRunService::class)->markPacked($this->runId, $buyer->id, auth()->user());
                $this->clearComputed();
                $next = $this->buyers->first(fn ($b) => $b->id !== $buyer->id && ! in_array($b->status, ['packed', 'held'], true));
                if ($next) app(FulfillmentRunService::class)->selectBuyer($this->runId, $next->id, auth()->user());
                $this->say("{$what} · all items in, {$buyer->letter} · {$buyer->buyer_username} packed" . ($next ? " · next: {$next->letter}" : ''), true);
            } else {
                $this->say($what, true);
            }
        });
        $this->dispatch('vxf-scan-result', ok: $ok);
        $this->dispatch('vxf-scan-done');
    }

    public function approveException(): void
    {
        abort_unless($this->isManager() && $this->current, 403);
        $this->act(function () {
            $count = app(FulfillmentVerificationService::class)->approveException($this->runId, $this->current->id, auth()->user(), $this->exceptionNote);
            $this->exceptionNote = '';
            $this->say($count ? "Exception approved for {$count} item(s)" : 'Nothing left to approve', true);
        });
    }

    public function openFlag(?int $packageId = null): void
    {
        $this->showFlag = true;
        $this->flagPackageId = $packageId;
        $this->flagOrder = (string) ($this->current?->order_ids[0] ?? '');
        $this->resetErrorBag();
    }

    public function submitFlag(): void
    {
        $this->validate([
            'flagType' => ['required', 'in:' . implode(',', array_keys(FulfillmentFlagService::CATEGORIES))],
            'flagDetails' => ['required', 'string', 'min:3', 'max:2000'],
            'flagOrder' => ['nullable', 'string', 'max:120'],
        ]);
        $run = $this->run;
        abort_unless($run, 404);
        app(FulfillmentFlagService::class)->report(auth()->user(), $run->show_id, $this->flagType, $this->flagDetails,
            $run->id, $this->current?->id, $this->flagOrder ?: null, $this->flagPackageId);
        $this->reset('showFlag', 'flagDetails', 'flagOrder', 'flagPackageId');
        $this->clearComputed();
        $this->say('Issue reported · buyer on hold until a manager resolves it', false);
    }

    public function pause(string $reason = 'other'): void
    {
        $this->act(function () use ($reason) {
            app(FulfillmentRunService::class)->pause($this->runId, auth()->user(), $reason, $this->pauseReason ?: null);
            $this->pauseReason = '';
            $this->say('Packing paused · ' . \App\Models\FulfillmentRun::pauseReasonLabel($reason), true);
        });
    }

    /** Block the current station and notify managers through the existing issue alert. */
    public function blockStation(): void
    {
        $this->act(function () {
            $run = FulfillmentRun::query()->with('station:id,name')->findOrFail($this->runId);
            app(FulfillmentFlagService::class)->report(
                auth()->user(), (int) $run->show_id, 'other',
                'Packing station blocked: ' . ($run->station?->name ?? 'Station') . '. Manager assistance requested.',
                $run->id, null, null, null, true,
            );
            app(FulfillmentRunService::class)->pause($run->id, auth()->user(), 'issue', 'Station blocked; manager assistance requested');
            $this->say('Station blocked — manager notified', true);
        });
    }

    public function resume(): void
    {
        $this->act(function () {
            app(FulfillmentRunService::class)->resume($this->runId, auth()->user());
            $this->say('Packing resumed', true);
        });
    }

    public function finish(): void
    {
        $this->openReview();
    }

    public function openReview(): void
    {
        $this->reviewing = true;
        unset($this->review);
    }

    /** Everything the packer checks on the review screen before saying the show is done. */
    #[Computed]
    public function review(): array
    {
        $run = $this->run;
        if (! $run) return [];
        $buyers = $this->buyers;
        $packages = \App\Models\FulfillmentRunPackage::query()->where('run_id', $run->id);
        $flags = \App\Models\FulfillmentFlag::query()->where('run_id', $run->id);

        return [
            'buyers' => $buyers->count(),
            'packedBuyers' => $buyers->where('status', 'packed')->count(),
            'notPacked' => $buyers->where('status', '!=', 'packed')->values(),
            'packages' => (clone $packages)->count(),
            'packedPackages' => (clone $packages)->where('status', 'packed')->count(),
            'openIssues' => (clone $flags)->where('status', 'open')->count(),
            'blockingIssues' => (clone $flags)->where('status', 'open')->where('blocking', true)->count(),
            'issues' => (clone $flags)->count(),
            'missingLabels' => \App\Models\FulfillmentRunPackage::query()->where('run_id', $run->id)
                ->whereNotNull('shipment_id')->with('shipment:id,raw_payload')->get()
                ->filter(function ($package) {
                    $raw = $package->shipment?->raw_payload ?? [];
                    $docs = is_array($raw['documents'] ?? null) ? $raw['documents'] : [];
                    return ! \App\Filament\Resources\FulfillmentResource\Pages\ShippingDesk::safeDocumentUrl($docs['label_url'] ?? null);
                })->count(),
            'unverifiedPackages' => (clone $packages)->where('status', '!=', 'packed')->count(),

            'seconds' => $run->activeSeconds(),
            // Whatnot orders and shipments with no packed package: shown before Finish, not only at sign-off.
            'reconcile' => app(\App\Services\FulfillmentReconciliation::class)->forRun($run),
        ];
    }

    /** The packer confirms the show is done: packing finished and the record confirmed in one step. */
    public function confirmDone(): void
    {
        $this->act(function () {
            app(FulfillmentRunService::class)->confirmDone($this->runId, auth()->user());
            $this->reviewing = false;
            $this->say('Show done. It is with the fulfillment admin for final sign-off.', true);
        });
    }

    public function acknowledge(): void
    {
        $this->act(function () {
            app(FulfillmentRunService::class)->acknowledge($this->runId, auth()->user());
            $this->say('Thanks, confirmed as done', true);
        });
    }

    public function reopenBuyer(int $buyerId): void
    {
        abort_unless($this->isManager(), 403);
        $this->act(fn () => app(FulfillmentRunService::class)->reopenBuyer($this->runId, $buyerId, auth()->user(), 'Reopened from the station board'));
    }

    private function act(callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $this->say(collect($e->errors())->flatten()->first() ?: 'That did not work.', false);
        }
        $this->clearComputed();
        $this->buyerPage = null; // follow the current buyer again
        // Keep the cursor in the scan box so a handheld scanner always types there.
        $this->dispatch('vxf-scan-done');
    }

    private function say(string $message, bool $ok): void
    {
        $this->flash = ['text' => $message, 'ok' => $ok, 'at' => now()->timestamp];
        if (! $ok) Notification::make()->title($message)->warning()->send();
    }

    private function clearComputed(): void
    {
        unset($this->run, $this->buyers, $this->current, $this->currentPackages, $this->coverage, $this->labels, $this->stations, $this->startable);
    }
}

