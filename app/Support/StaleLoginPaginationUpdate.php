<?php

namespace App\Support;

use App\Filament\Pages\Auth\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Exceptions\PublicPropertyNotFoundException;
use Throwable;

/**
 * A rejected pagination-only update reaching the login component can be stale
 * browser state. Never accept it or make a new writable property on Login.
 * Livewire has already validated the signed snapshot before this exception.
 */
final class StaleLoginPaginationUpdate
{
    public static function matches(Throwable $exception, Request $request): bool
    {
        if (! $exception instanceof PublicPropertyNotFoundException
            || $exception->getMessage() !== 'Unable to set component data. Public property [$paginators] not found on component: ['.Login::class.']'
            || ! $request->isMethod('POST')
            || ! $request->routeIs('*livewire.update')
            || ! $request->hasHeader('X-Livewire')
            || ! $request->isJson()
            || ! auth()->guest()) {
            return false;
        }

        $components = $request->input('components');
        if (! is_array($components) || count($components) !== 1 || ! is_array($components[0] ?? null)) {
            return false;
        }

        $component = $components[0];
        $updates = $component['updates'] ?? null;
        if (! is_array($updates) || $updates === [] || ($component['calls'] ?? null) !== []
            || ! is_string($component['snapshot'] ?? null)) {
            return false;
        }

        foreach (array_keys($updates) as $key) {
            if (! is_string($key) || ! preg_match('/^paginators(?:\.[A-Za-z0-9_-]+)?$/D', $key)) {
                return false;
            }
        }

        $snapshot = json_decode($component['snapshot'], true);

        return is_array($snapshot) && ($snapshot['memo']['name'] ?? null) === Login::class;
    }

    public static function report(): void
    {
        // Retain a bounded, sanitized operational signal; never log the
        // request, snapshot, property values, credentials or cookies.
        try {
            if (Cache::add('stale-login-pagination-update-warning', true, 60)) {
                Log::warning('Rejected stale login pagination update; requested a fresh login page.');
            }
        } catch (Throwable) {
            // A diagnostic cache/log failure must not interfere with sign-in.
        }
    }
}
