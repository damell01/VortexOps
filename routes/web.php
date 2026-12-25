<?php

use App\Http\Controllers\ExportController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\HealthController;
use App\Models\AiTask;
use App\Models\FulfillmentPackage;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Account invites: a signed, single-use link to set a password (see App\Support\AccountInvite).
Route::middleware(['signed', 'throttle:20,1'])->group(function () {
    Route::get('/account/invite/{user}', [\App\Http\Controllers\AccountInviteController::class, 'show'])->name('account.invite');
    Route::post('/account/invite/{user}', [\App\Http\Controllers\AccountInviteController::class, 'update'])->name('account.invite.accept');
});

Route::middleware('auth')->group(function () {
    Route::get('/account/change-password', [\App\Http\Controllers\RequiredPasswordChangeController::class, 'show'])->name('account.password.edit');
    Route::post('/account/change-password', [\App\Http\Controllers\RequiredPasswordChangeController::class, 'update'])->middleware('throttle:6,1')->name('account.password.update');
    Route::post('/impersonation/stop', [\App\Http\Controllers\ImpersonationController::class, 'stop'])->name('impersonation.stop');
});

Route::get('/', function () {
    return redirect('/admin');
});

Route::middleware(['auth', 'auth.session'])->prefix('accounting')->name('accounting.')->group(function () {
    Route::get('workbook/{sheet}', \App\Http\Controllers\AccountingWorkbookController::class)
        ->whereIn('sheet', ['profit','sales','payroll','loans','expenses','refunds','fulfillment','streamer','xlsx'])->name('workbook');
    Route::post('history', [\App\Http\Controllers\AccountingWorkbookHistoryController::class, 'store'])->name('history.store');
    Route::get('manage-expenses', [\App\Http\Controllers\AccountingExpenseController::class, 'show'])->name('expenses.manage');
    Route::post('recurring-expenses', [\App\Http\Controllers\AccountingExpenseController::class, 'recurring'])->name('expenses.recurring');
    Route::post('manage-expenses', [\App\Http\Controllers\AccountingExpenseController::class, 'store'])->name('expenses.store');
    Route::post('expenses/add', [\App\Http\Controllers\AccountingExpenseController::class, 'add'])->name('expenses.add');
    Route::get('reports/{report}', [\App\Http\Controllers\AccountingReportController::class, 'show'])->whereIn('report', ['sales', 'payroll', 'profit'])->name('reports');
    Route::get('exports/{report}', [\App\Http\Controllers\AccountingReportController::class, 'download'])->whereIn('report', ['sales', 'payroll', 'profit'])->name('reports.download');
    Route::get('loans', [\App\Http\Controllers\AccountingLoanReportController::class, 'show'])->name('loans');
    Route::get('loans.csv', [\App\Http\Controllers\AccountingLoanReportController::class, 'download'])->name('loans.download');
    Route::get('streamers/{streamer}.csv', [\App\Http\Controllers\AccountingStreamerController::class, 'download'])->whereNumber('streamer')->name('streamers.download');
});

Route::get('/offline', function () {
    return response()->file(public_path('offline.html'));
})->name('offline');

Route::get('/health', HealthController::class)->name('health');

// Open copies of the app poll this to notice a deploy (resources/js/app-shell.js).
// JSON, so the service worker passes it straight to the network.
Route::get('app-version', fn () => response()->json(['version' => \App\Support\AppVersion::current()])
    ->header('Cache-Control', 'no-store'))->name('app-version');

Route::middleware(['auth', 'web'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('inventory-guide/images/{image}', \App\Http\Controllers\InventoryGuideImageController::class)->name('inventory-guide.image');
    Route::get('guides/{guide}', \App\Http\Controllers\GuideDocumentController::class)->where('guide', 'streamer|admin|inventory')->name('guides.show');

    Route::post('feedback', [FeedbackController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('feedback.store');

    Route::post('timezone', function (\Illuminate\Http\Request $request) {
        $data = $request->validate([
            'timezone' => ['required', 'string', 'timezone:all'],
        ]);

        if ($request->user()->timezone !== $data['timezone']) {
            $request->user()->forceFill(['timezone' => $data['timezone']])->save();
        }

        return response()->noContent();
    })->middleware('throttle:6,1')->name('timezone.update');

    // A button that was pressed but sent nothing (resources/js/action-feedback.js):
    // the browser blocked it, or a script error ate the click. Logged so the
    // cause can be read in Log Viewer instead of guessed at.
    Route::post('client-diagnostic', function (\Illuminate\Http\Request $request) {
        $data = $request->validate([
            'what' => ['required', 'string', 'max:200'],
            'detail' => ['nullable', 'string', 'max:2000'],
            'page' => ['nullable', 'string', 'max:500'],
        ]);
        \Illuminate\Support\Facades\Log::warning('Client: ' . $data['what'], [
            'detail' => $data['detail'] ?? null,
            'page' => $data['page'] ?? null,
            'user' => $request->user()->id,
            'agent' => mb_substr((string) $request->userAgent(), 0, 300),
        ]);

        return response()->noContent();
    })->middleware('throttle:20,1')->name('client-diagnostic');

    Route::get('ai-tasks/{task}/source', function (AiTask $task) {
        abort_unless($task->type === 'parse_pallet_slip', 404);
        abort_unless($task->taskable_type === \App\Models\Pallet::class, 404);
        $pallet = \App\Models\Pallet::findOrFail($task->taskable_id);
        abort_unless(\App\Filament\Resources\PalletResource::canView($pallet), 403);

        $input = is_array($task->input) ? $task->input : [];
        $relativePath = $input['stored_path'] ?? null;
        abort_unless(is_string($relativePath)
            && preg_match('#^manifest-uploads/[A-Za-z0-9_.-]+$#D', $relativePath)
            && Storage::disk('local')->exists($relativePath), 404);

        $path = Storage::disk('local')->path($relativePath);
        $name = basename((string) ($input['original_name'] ?? $input['file'] ?? basename($relativePath)));
        $mime = mime_content_type($path) ?: 'application/octet-stream';
        // Only expected raster images and PDFs may render inline. Office
        // documents, text and unexpected content remain downloadable.
        $inline = in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true);

        return response()->file($path, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    })->name('manifest-source');

    Route::get('fulfillment-box/{packageCode}', function (string $packageCode) {
        $package = FulfillmentPackage::query()
            ->where('package_code', $packageCode)
            ->with([
                'show.streamers',
                'shipment',
                'packedBy',
                'items.streamerLogItem.inventoryItem',
            ])
            ->firstOrFail();

        $user = auth()->user();
        $show = $package->show;
        $allowed = $user && $show && (
            $user->isAdmin()
            || $user->isOwner()
            || $user->isFulfillmentAdmin()
            || ($user->isFulfillment() && $show->fulfillmentUsers()->where('users.id', $user->id)->exists())
        );
        abort_unless($allowed, 403);

        return view('fulfillment.box-verification', compact('package'));
    })->name('fulfillment-box.verify');
});

Route::middleware(['auth', 'web', 'throttle:6,1'])->prefix('admin/export')->name('export.')->group(function () {
    Route::get('inventory-prices', [ExportController::class, 'inventoryPriceList'])->name('inventory-prices');
    Route::get('inventory-items', [ExportController::class, 'inventoryItems'])->name('inventory-items');
    Route::get('inventory-pdf',   [ExportController::class, 'inventoryPdf'])->name('inventory-pdf');
    Route::get('inventory-analytics-pdf', [ExportController::class, 'inventoryAnalyticsPdf'])->name('inventory-analytics-pdf');
    Route::get('inventory-manual-pdf', [ExportController::class, 'inventoryManualPdf'])->name('inventory-manual-pdf');
    Route::get('stock-levels',    [ExportController::class, 'stockLevels'])->name('stock-levels');
    Route::get('movement-log',    [ExportController::class, 'movementLog'])->name('movement-log');
    Route::get('locations',       [ExportController::class, 'locations'])->name('locations');
    Route::get('shows',           [ExportController::class, 'shows'])->name('shows');
    Route::get('payouts',         [ExportController::class, 'payouts'])->name('payouts');
    Route::get('payouts/{payout}/pdf', [ExportController::class, 'payoutPdf'])->name('payout-pdf');
    Route::get('shows/{show}/pl-pdf',  [ExportController::class, 'showPlPdf'])->name('show-pl-pdf');
});

Route::middleware(['auth', 'web'])->get('/admin/manifest-template', [ExportController::class, 'manifestTemplate'])->name('manifest.template');

// The words behind the "?" help buttons (resources/js/help.js), loaded on first click.
Route::middleware(['auth', 'web'])->get('/admin/help-topics.json', function () {
    return response()->json(\App\Support\HelpTopics::all())->header('Cache-Control', 'private, max-age=300');
})->name('help.topics');

// The newest unread "A wild report appeared!" alert, for the Pokémon toast
// (resources/js/delight.js asks when the notification bell's count goes up).
Route::middleware(['auth', 'web'])->get('/admin/wild-report.json', function () {
    $alert = auth()->user()->unreadNotifications()->where('created_at', '>=', now()->subMinutes(15))->latest()->limit(10)->get()
        ->first(fn ($n) => ($n->data['vx']['event'] ?? null) === 'report_filed');
    if (! $alert) {
        return response()->json(null)->header('Cache-Control', 'no-store');
    }
    $url = collect($alert->data['actions'] ?? [])->pluck('url')->filter()->first();

    return response()->json([
        'id' => $alert->id, 'title' => $alert->data['title'] ?? 'A wild report appeared!', 'body' => $alert->data['body'] ?? '',
        'species' => \App\Support\Pokedex::exists($alert->data['vx']['species'] ?? null) ? $alert->data['vx']['species'] : null,
        'shiny' => (bool) ($alert->data['vx']['shiny'] ?? false), 'url' => $url,
    ])->header('Cache-Control', 'no-store');
})->name('wild-report');

// Private browser statements and matching printable PDFs.
Route::middleware(['web', 'auth'])->prefix('admin/financial-reports')->name('financial-reports.')->group(function () {
    Route::get('pay-runs/{batch}', [\App\Http\Controllers\FinancialReportController::class, 'run'])->name('pay-run');
    Route::get('business-statement', [\App\Http\Controllers\FinancialReportController::class, 'statement'])->name('statement');
});

// Account-scoped unread count for the installed app badge. Never cache it.
Route::middleware(['web', 'auth', 'throttle:30,1'])->get('/admin/pwa/unread-count', function () {
    $user = auth()->user();
    $count = $user->isStreamerAssistant() ? 0 : $user->unreadNotifications()->count();
    return response()->json(['count' => $count])->header('Cache-Control', 'private, no-store');
})->name('pwa.unread-count');

Route::middleware(['web', 'auth', 'throttle:30,1'])->prefix('admin/push')->name('push.')->group(function () {
    Route::get('config', [\App\Http\Controllers\WebPushController::class, 'config'])->name('config');
    Route::post('status', [\App\Http\Controllers\WebPushController::class, 'status'])->name('status');
    Route::post('subscriptions', [\App\Http\Controllers\WebPushController::class, 'store'])->name('store');
    Route::delete('subscriptions', [\App\Http\Controllers\WebPushController::class, 'destroy'])->name('destroy');
    Route::post('test', [\App\Http\Controllers\WebPushController::class, 'test'])->middleware('throttle:3,1,push-test:')->name('test');
});

Route::middleware(['web', 'auth', 'throttle:30,1'])->get('/admin/communications/group-roles', \App\Http\Controllers\ChatGroupRolesController::class)->name('communications.group-roles');
Route::middleware(['web', 'auth', 'throttle:60,1'])->get('/admin/communications/team', \App\Http\Controllers\ChatTeamController::class)->name('communications.team');
// Seen + typing for one conversation (polled by the Messages widget while it is open).
Route::middleware(['web', 'auth', 'throttle:240,1'])->match(['GET', 'POST'], '/admin/communications/conversations/{conversationId}/presence', \App\Http\Controllers\ChatPresenceController::class)->where('conversationId', '[A-Za-z0-9-]{1,64}')->name('communications.presence');
// Cards for links to shows, items and pay runs pasted into a message.
Route::middleware(['web', 'auth', 'throttle:120,1'])->post('/admin/communications/link-previews', \App\Http\Controllers\ChatLinkPreviewController::class)->name('communications.link-previews');

Route::middleware(['web', 'auth', 'throttle:60,1'])->match(['GET', 'POST'], '/admin/communications/reactions/{messageId}', \App\Http\Controllers\ChatMessageReactionController::class)->name('communications.reactions');

Route::middleware(['web', 'auth', 'throttle:20,1'])->post('/admin/communications/announcements/{announcement}/acknowledge', \App\Http\Controllers\TeamAnnouncementAcknowledgmentController::class)->whereNumber('announcement')->name('communications.announcements.acknowledge');

// Communications files have no public storage URL; every download rechecks preview access and membership.
Route::middleware(['web', 'auth', 'throttle:60,1'])->get('/admin/communications/attachments/{attachment}', \App\Http\Controllers\TeamMessageAttachmentController::class)->whereNumber('attachment')->name('communications.attachment');

// Browser and app icons drawn from the uploaded logo (see App\Support\BrandIcons).
Route::get('/brand/icon-{size}.png', [\App\Http\Controllers\BrandIconController::class, 'icon'])->where('size', '32|180|192|512|maskable')->name('brand.icon');
Route::get('/brand/manifest.json', [\App\Http\Controllers\BrandIconController::class, 'manifest'])->name('brand.manifest');
// Whatnot Seller API: owner-only, manual diagnostics. No automatic API sync.
Route::middleware(['web', 'auth', 'throttle:12,1'])->prefix('admin/whatnot-api')->name('whatnot-api.')->group(function () {
    Route::get('dashboard', [\App\Http\Controllers\WhatnotApiHealthController::class, 'dashboard'])->name('dashboard');
    Route::get('health', [\App\Http\Controllers\WhatnotApiHealthController::class, 'index'])->name('health');
    Route::post('channels/{channel}/credentials', [\App\Http\Controllers\WhatnotApiHealthController::class, 'save'])->name('credentials');
    Route::post('channels/{channel}/test', [\App\Http\Controllers\WhatnotApiHealthController::class, 'test'])->name('test');
    Route::post('channels/{channel}/toggle', [\App\Http\Controllers\WhatnotApiHealthController::class, 'toggle'])->name('toggle');
    Route::post('channels/{channel}/verify', [\App\Http\Controllers\WhatnotApiHealthController::class, 'verify'])->name('verify');
});

// Public signed REST v2 webhook intake. No session authentication; HMAC and seller allowlist are mandatory.
Route::post('/integrations/whatnot/v2/webhook', \App\Http\Controllers\WhatnotV2WebhookController::class)
    // Laravel 13's web group runs PreventRequestForgery; ValidateCsrfToken is only
    // a subclass alias, so excluding it alone left every delivery answered 419.
    ->withoutMiddleware([
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ])
    ->middleware('throttle:120,1')
    ->name('whatnot-v2.webhook');

// Fulfillment Center: the read-only TV whiteboard, its live feed, and a printable show log.
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/fulfillment/whiteboard', [\App\Http\Controllers\FulfillmentWhiteboardController::class, 'show'])->name('fulfillment.whiteboard');
    // "Has anything changed on the floor?" — a cache read, polled every few seconds by the live screens.
    Route::get('/fulfillment/pulse', function () {
        abort_unless(\App\Support\FulfillmentAccess::moduleEnabled() && \App\Support\FulfillmentAccess::isMember(auth()->user()), 403);

        return response()->json(['v' => \App\Support\FulfillmentPulse::version()])->header('Cache-Control', 'no-store');
    })->middleware('throttle:240,1')->name('fulfillment.pulse');
    Route::get('/fulfillment/whiteboard/feed', [\App\Http\Controllers\FulfillmentWhiteboardController::class, 'feed'])->middleware('throttle:120,1')->name('fulfillment.whiteboard.feed');
    Route::get('/fulfillment/runs/{run}/print', [\App\Http\Controllers\FulfillmentWhiteboardController::class, 'print'])->name('fulfillment.run.print');
    // A package's Whatnot label, served from this site so it prints inside the app.
    Route::get('/fulfillment/labels/{package}', \App\Http\Controllers\FulfillmentLabelController::class)->whereNumber('package')->middleware('throttle:60,1')->name('fulfillment.label');
    Route::get('/fulfillment/shipment-labels/{shipment}', [\App\Http\Controllers\FulfillmentLabelController::class, 'shipment'])->whereNumber('shipment')->middleware('throttle:60,1')->name('fulfillment.shipment-label');
});

// Shared inline <script>/<style> blocks moved out of pages by ExternalizeInlineAssets.
// Named by content, so a file never changes: cached for a year, only for signed-in users.
Route::middleware(['web', 'auth'])->get('/admin/inline-assets/{file}', function (string $file) {
    abort_unless(preg_match('/^[a-f0-9]{32}\.(js|css)$/', $file), 404);
    $path = \App\Http\Middleware\ExternalizeInlineAssets::directory().'/'.$file;
    abort_unless(is_file($path), 404);

    $response = response()->file($path, [
        'Content-Type' => str_ends_with($file, '.js') ? 'application/javascript; charset=utf-8' : 'text/css; charset=utf-8',
    ]);
    $response->setPrivate();
    $response->setMaxAge(31536000);
    $response->setImmutable();

    return $response;
})->where('file', '[a-f0-9]{32}\.(js|css)')->name('inline-asset');


// File Hub: every file goes through FileHubController, which checks access to
// that exact document on each request (see App\FileHub\FileHubAccess).
Route::middleware(['web', 'auth', 'auth.session', \App\Http\Middleware\RestrictAccountingAccess::class, \App\Http\Middleware\RequirePasswordChange::class])
    ->prefix('admin/file-hub')->name('file-hub.')->group(function () {
        Route::get('documents/{document}/download', [\App\Http\Controllers\FileHubController::class, 'download'])->whereNumber('document')->middleware('throttle:120,1')->name('download');
        Route::get('documents/{document}/inline', [\App\Http\Controllers\FileHubController::class, 'inline'])->whereNumber('document')->middleware('throttle:240,1')->name('inline');
        // A grid page asks for up to 36 of these at once, mostly answered with an empty 304.
        Route::get('documents/{document}/thumb', [\App\Http\Controllers\FileHubController::class, 'thumb'])->whereNumber('document')->middleware('throttle:900,1')->name('thumb');
        Route::post('upload', [\App\Http\Controllers\FileHubController::class, 'upload'])->middleware('throttle:120,1')->name('upload');
        Route::post('documents/{document}/versions', [\App\Http\Controllers\FileHubController::class, 'replace'])->whereNumber('document')->middleware('throttle:60,1')->name('replace');
        Route::post('download-zip', [\App\Http\Controllers\FileHubController::class, 'zip'])->middleware('throttle:20,1')->name('zip');
    });
