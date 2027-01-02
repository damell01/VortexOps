<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Throwable;
use TypeError;

/**
 * A Livewire update whose sent value cannot even be rebuilt into the
 * property's own type is bad browser data, not an app crash. Example: a
 * signed-out request sending a list of numbers for Filament's pop-up
 * notifications, which Filament\Notifications\Collection::fromLivewire()
 * rejects with a TypeError before Livewire's own type guard runs.
 *
 * Livewire answers the same kind of mismatch with 419 when it happens one
 * step later (HandleComponents::setComponentPropertyAwareOfTypes), so this
 * gives the earlier failure the same answer and keeps it out of the owner's
 * error alerts. TypeErrors from anywhere else (methods, renders, hooks) are
 * untouched and still reported.
 */
final class MalformedLivewireUpdate
{
    private const HYDRATION_FRAMES = ['hydrateForUpdate', 'hydratePropertyUpdate'];

    public static function matches(Throwable $exception, ?Request $request): bool
    {
        if (! $exception instanceof TypeError
            || $request === null
            || ! $request->isMethod('POST')
            || ! $request->routeIs('*livewire.update')
            || ! $request->hasHeader('X-Livewire')) {
            return false;
        }

        foreach ($exception->getTrace() as $frame) {
            if (($frame['class'] ?? null) === HandleComponents::class
                && in_array($frame['function'] ?? null, self::HYDRATION_FRAMES, true)) {
                return true;
            }
        }

        return false;
    }

    public static function report(): void
    {
        // A bounded, sanitized signal only: never the request, snapshot,
        // property values, cookies or credentials.
        try {
            if (Cache::add('malformed-livewire-update-warning', true, 60)) {
                Log::warning('Rejected a Livewire update whose data did not fit the property type.');
            }
        } catch (Throwable) {
            // Diagnostics must never turn a rejected request into a crash.
        }
    }
}
