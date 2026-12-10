<?php

namespace App\Providers;

use App\Http\Controllers\InventoryScannerBarcodeController;
use App\Listeners\LogAuthActivity;
use App\Models\DeductionRequest;
use App\Models\Payout;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\Show;
use App\Models\User;
use App\Observers\DeductionRequestObserver;
use App\Observers\PayoutObserver;
use App\Observers\ProductObserver;
use App\Observers\ShipmentObserver;
use App\Observers\ShowAnalyticsIntegrityObserver;
use App\Observers\ShowObserver;
use App\Services\AI\OllamaClient;
use App\Services\AI\Mapping\MappingEngine;
use App\Services\EmbeddingService;
use App\Services\FlexibleProductSheetImporter;
use App\Services\InventoryVelocityService;
use App\Services\PackingSlipAnalyzerService;
use App\Services\ProductMatchingService;
use App\Services\ProductSheetImporter;
use App\Services\ReceivingReportService;
use App\Support\TableFilterPresentation;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Production's cache store uses this driver, and other providers read
        // the cache while booting — so it is registered the moment the cache
        // manager exists, not in boot() (which runs too late for them).
        $this->app->afterResolving('cache', function (\Illuminate\Cache\CacheManager $cache, $app) {
            $cache->extend('failover_locks', fn ($app, array $config) => $app['cache']->repository(
                new \App\Cache\LockFailoverStore($app['cache'], $app['events'], $config['stores']),
                ['events' => false, ...$config],
            ));
        });

        $this->app->scoped(\App\Support\RequestMetrics::class);
        // Messenger speed: Chatify looks blocks and settings up once per person
        // per conversation (400+ queries to list a dozen chats). These subclasses
        // load each small table once and answer from memory.
        if (class_exists(\Chatify\Models\UserBlock::class)) {
            config([
                'chatify.models.block' => \App\Models\Chat\MemoUserBlock::class,
                'chatify.models.user_setting' => \App\Models\Chat\MemoUserSetting::class,
            ]);
        }
        // laravel-debugbar is a real (non-dev) dependency, so a misconfigured
        // APP_DEBUG or DEBUGBAR_ENABLED on the live server silently turns it
        // on there too — it then profiles every query with a full backtrace
        // on every request, which is severe on a Livewire page that fires a
        // request per keystroke (the keyword-search boxes) or renders many
        // computed columns per row (the inventory table). Forced off outside
        // local/testing regardless of what either env var says.
        if (! app()->environment(['local', 'testing'])) {
            config(['debugbar.enabled' => false]);
        }

        $this->app->singleton(OllamaClient::class, fn () => OllamaClient::fromSettings());
        $this->app->singleton(EmbeddingService::class, fn ($app) => new EmbeddingService($app->make(OllamaClient::class)));
        $this->app->singleton(ProductMatchingService::class, fn ($app) => new ProductMatchingService($app->make(EmbeddingService::class)));
        $this->app->singleton(MappingEngine::class, fn ($app) => new MappingEngine($app->make(ProductMatchingService::class), $app->make(OllamaClient::class), $app->make(EmbeddingService::class)));
        $this->app->singleton(PackingSlipAnalyzerService::class, fn ($app) => new PackingSlipAnalyzerService($app->make(OllamaClient::class)));
        $this->app->singleton(ReceivingReportService::class);
        $this->app->singleton(InventoryVelocityService::class);

        // The operations workbook intentionally leaves A1 blank while column A
        // contains product names. Keep the core importer strict, but make every
        // app-resolved product-sheet import understand that real sheet format.
        $this->app->bind(ProductSheetImporter::class, FlexibleProductSheetImporter::class);
    }

    public function boot(): void
    {
        // First: the message observer below reads these flags once at boot.
        \App\Support\TeamMessagingSwitch::apply();

        \App\Support\FulfillmentPulse::register();
        \App\Support\PokemonHooks::register();

        // A value a record already has is always valid to keep. Dropdowns (and
        // radio/toggle choices) list
        // only what can be picked now (active channels, active streamers…), and
        // Filament rejects anything not on the list — so a show on a channel that
        // was switched off, or a location owned by an archived streamer, could
        // not be saved at all, even with nothing changed: "The selected channel
        // is invalid", reported up at the field while you pressed Save further
        // down. A newly picked value still has to be a current option.
        $keepSavedValue = function (\Filament\Forms\Components\Field $component): ?array {
            if (method_exists($component, 'isMultiple') && $component->isMultiple()) {
                return null;
            }

            return \App\Support\SavedValue::unchanged($component) ? [$component->getState() instanceof \BackedEnum ? $component->getState()->value : $component->getState()] : null;
        };
        foreach ([\Filament\Forms\Components\Select::class, \Filament\Forms\Components\Radio::class, \Filament\Forms\Components\ToggleButtons::class] as $choice) {
            $choice::configureUsing(fn ($component) => $component->in($keepSavedValue));
        }
        // Times are stored in UTC and shown in the team's timezone (Central).
        // Filament applies this to date-time and time values only; plain dates
        // such as a show's date are never shifted.
        \Filament\Support\Facades\FilamentTimezone::set(\App\Support\BusinessTime::zone());
        // A show's start and end time are local wall-clock values, not UTC
        // moments, so the time pickers edit them as they are.
        \Filament\Forms\Components\TimePicker::configureUsing(
            fn (\Filament\Forms\Components\TimePicker $picker) => $picker->timezone(config('app.timezone')),
        );

        Event::listen(\Illuminate\Notifications\Events\NotificationSent::class, [\App\Listeners\QueueDevicePush::class, 'handle']);
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user && ($hash = session()->pull('push_endpoint_hash') ?: request()->cookie('vx_push_device'))) {
                \App\Models\WebPushSubscription::where('user_id', $event->user->id)->where('endpoint_hash', $hash)->delete();
            }
        });

        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            if ($event->user->must_change_password && ! \Illuminate\Support\Facades\Hash::check('password123!', $event->user->password)) {
                $event->user->forceFill(['must_change_password' => false])->save();
            }
        });

        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query): void {
            $metrics = app(\App\Support\RequestMetrics::class);
            if ($metrics->active) {
                $metrics->queries++;
                $metrics->databaseMs += $query->time;
            }
            // One slow statement, with its SQL (values left out) and the page it
            // came from, so slow screens can be fixed at the query, not guessed at.
            if ($query->time >= 300) {
                \Illuminate\Support\Facades\Log::warning('Slow database query', [
                    'ms' => round($query->time, 1),
                    'sql' => mb_substr(preg_replace('/\s+/', ' ', $query->sql), 0, 3000),
                    'page' => app()->runningInConsole() ? 'console' : (parse_url((string) request()->headers->get('referer'), PHP_URL_PATH) ?: request()->path()),
                ]);
            }
        });
        // Keep generated resource tables short on phones; desktop preferences stay unchanged.
        \Filament\Tables\Table::configureUsing(function (\Filament\Tables\Table $table): void {
            if (preg_match('/Android|iPhone|iPad|Mobile/i', (string) request()->userAgent())) {
                $table->paginationPageOptions([5])->defaultPaginationPageOption(5);
            }
        }, isImportant: true);

        // Chatify v2 serializes the latest message inside each conversation and
        // MessageResource accesses its conversation. Eager-load that relation in
        // batches so strict lazy-loading protection stays enabled for Vortex Ops.
        // Only register while the owner-only Chatify preview is enabled.
        if (config('chatify-preview.enabled', false) && class_exists(\Chatify\Models\Message::class)) {
            \Chatify\Models\Message::observe(\App\Observers\ChatifyMessageObserver::class);
            \Chatify\Models\Message::addGlobalScope('vortex_chatify_conversation',
                fn (\Illuminate\Database\Eloquent\Builder $query) => $query->with('conversation')
            );
        }

        Model::preventLazyLoading(! app()->isProduction());

        Gate::before(function ($user, $ability) {
            if ($user->isAdmin() || $user->isOwner()) {
                return true;
            }
        });

        Payout::observe(PayoutObserver::class);
        DeductionRequest::observe(DeductionRequestObserver::class);
        Show::observe(ShowObserver::class);
        Show::observe(ShowAnalyticsIntegrityObserver::class);
        Shipment::observe(ShipmentObserver::class);
        Product::observe(ProductObserver::class);

        Event::listen(NotificationSending::class, function (NotificationSending $event): ?bool {
            \App\Listeners\LogOutgoingEmail::noteNotification($event);

            // Catalogued notifications already chose their channels per person in
            // NotificationRouter (which keeps locked items in-app); test sends
            // go out regardless. Anything else still honours the person's switches.
            if (\App\Listeners\LogOutgoingEmail::$testing || method_exists($event->notification, 'notificationEvent')) {
                return null;
            }
            if ($event->notifiable instanceof User && ! $event->notifiable->wantsNotificationChannel($event->channel)) {
                return false;
            }
            return null;
        });
        Event::listen(\Illuminate\Mail\Events\MessageSending::class, [\App\Listeners\LogOutgoingEmail::class, 'sending']);
        Event::listen(\Illuminate\Mail\Events\MessageSent::class, [\App\Listeners\LogOutgoingEmail::class, 'sent']);

        Table::configureUsing(fn (Table $table) => TableFilterPresentation::apply($table));
        Table::configureUsing(fn (Table $table) => \App\Support\TableDefaults::apply($table));
        // Lazy Livewire components without their own placeholder show a skeleton, not blank space.
        config(['livewire.component_placeholder' => config('livewire.component_placeholder') ?? 'placeholders.skeleton']);

        Route::middleware('web')->prefix('inventory-scanner-api')->group(function (): void {
            Route::get('/items', [InventoryScannerBarcodeController::class, 'search']);
            Route::post('/barcodes/attach', [InventoryScannerBarcodeController::class, 'attach']);
            Route::post('/items/create', [InventoryScannerBarcodeController::class, 'create']);
            Route::get('/items/{item}/barcodes', [InventoryScannerBarcodeController::class, 'listForItem']);
            Route::delete('/barcodes/{identity}', [InventoryScannerBarcodeController::class, 'remove']);
        });

        FilamentView::registerRenderHook('panels::body.start', fn (): \Illuminate\Contracts\View\View => view('filament.demo-overlay'));
        FilamentView::registerRenderHook('panels::body.end', fn (): \Illuminate\Contracts\View\View => view('filament.mobile-polish'));
        FilamentView::registerRenderHook('panels::body.end', fn (): \Illuminate\Contracts\View\View => view('filament.inventory-scanner-mobile'));
        FilamentView::registerRenderHook('panels::body.end', fn (): \Illuminate\Contracts\View\View => view('filament.inventory-scanner-reliability'));
        FilamentView::registerRenderHook('panels::body.end', fn (): \Illuminate\Contracts\View\View => view('filament.inventory-item-contrast'));

        $listener = new LogAuthActivity();
        Event::listen(Login::class, [$listener, 'handleLogin']);
        Event::listen(Logout::class, [$listener, 'handleLogout']);
        Event::listen(Failed::class, [$listener, 'handleFailed']);
        Event::listen(PasswordReset::class, [$listener, 'handlePasswordReset']);
    }
}
