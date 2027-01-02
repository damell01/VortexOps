<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Console\Commands\SyncWhatnotReporting;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        SyncWhatnotReporting::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\DisableTeamCommunications::class);
        $middleware->web(prepend: [\App\Http\Middleware\PerformanceHeaders::class], append: [\App\Http\Middleware\RestrictAccountingAccess::class, \App\Http\Middleware\RequirePasswordChange::class, \App\Http\Middleware\GuardChatifyPreview::class]);
        $middleware->api(append: [\App\Http\Middleware\GuardChatifyPreview::class]);
        $middleware->redirectGuestsTo(fn () => route('filament.admin.auth.login'));
        $middleware->alias([
            'api.token' => \App\Http\Middleware\ApiTokenMiddleware::class,
            'module' => \App\Http\Middleware\EnsureModuleEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A crash nobody sees is a crash nobody fixes: tell the owner (once an hour per error).
        $exceptions->reportable(function (\Throwable $e): ?bool {
            if ($e instanceof \Livewire\Exceptions\PublicPropertyNotFoundException
                && app()->bound('request')
                && \App\Support\StaleLoginPaginationUpdate::matches($e, request())) {
                \App\Support\StaleLoginPaginationUpdate::report();

                return false;
            }
            if (\App\Support\MalformedLivewireUpdate::matches($e, app()->bound('request') ? request() : null)) {
                \App\Support\MalformedLivewireUpdate::report();

                return false;
            }
            \App\Support\ErrorAlert::report($e);

            return null;
        });
        $exceptions->renderable(function (\Livewire\Exceptions\PublicPropertyNotFoundException $e, \Illuminate\Http\Request $request) {
            if (! \App\Support\StaleLoginPaginationUpdate::matches($e, $request)) return null;

            return response()->json([
                'message' => 'This sign-in page is out of date. Refresh the page and try again.',
            ], 409, ['X-Vortex-Reload-Login' => '1', 'Cache-Control' => 'no-store']);
        });
        // Bad data sent for a Livewire property (e.g. numbers for the pop-up
        // notifications list) gets Livewire's own "page expired" answer, not a 500.
        $exceptions->renderable(function (\TypeError $e, \Illuminate\Http\Request $request) {
            if (! \App\Support\MalformedLivewireUpdate::matches($e, $request)) return null;

            return response()->json([
                'message' => 'This page is out of date. Refresh the page and try again.',
            ], 419, ['Cache-Control' => 'no-store']);
        });
        $exceptions->renderable(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, \Illuminate\Http\Request $request) {
            if ($e->getStatusCode() === 403 && $request->is('livewire*')) {
                \Illuminate\Support\Facades\Log::error('Livewire 403 rendered', [
                    'path' => $request->path(),
                    'user_id' => auth()->id(),
                    'roles' => auth()->user()?->getRoleNames()->all(),
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => collect($e->getTrace())->take(10)->map(fn ($f) => [
                        'file' => $f['file'] ?? null, 'line' => $f['line'] ?? null,
                        'function' => $f['function'] ?? null,
                    ])->all(),
                ]);
            }
            return null;
        });
        // Livewire authorization failures render the branded 403 page and may
        // not appear in laravel.log. Record the actual rejecting class/line
        // without logging request payloads, cookies, or component state.
        $exceptions->reportable(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e): void {
            if ($e->getStatusCode() !== 403 || ! request()->is('livewire*')) return;
            \Illuminate\Support\Facades\Log::error('Livewire 403 diagnostic', [
                'path' => request()->path(),
                'user_id' => auth()->id(),
                'roles' => auth()->user()?->getRoleNames()->all(),
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => collect($e->getTrace())->take(7)->map(fn ($frame) => [
                    'file' => $frame['file'] ?? null,
                    'line' => $frame['line'] ?? null,
                    'function' => $frame['function'] ?? null,
                ])->all(),
            ]);
        });
        $exceptions->reportable(function (\Illuminate\Auth\Access\AuthorizationException $e): void {
            if (! request()->is('livewire*')) return;
            \Illuminate\Support\Facades\Log::error('Livewire authorization diagnostic', [
                'path' => request()->path(),
                'user_id' => auth()->id(),
                'roles' => auth()->user()?->getRoleNames()->all(),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => collect($e->getTrace())->take(7)->map(fn ($frame) => [
                    'file' => $frame['file'] ?? null,
                    'line' => $frame['line'] ?? null,
                    'function' => $frame['function'] ?? null,
                ])->all(),
            ]);
        });
    })->create();
