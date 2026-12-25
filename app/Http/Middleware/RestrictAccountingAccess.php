<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictAccountingAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isAccounting()) {
            return $next($request);
        }

        if ($request->routeIs('filament.admin.pages.dashboard-improved', 'filament.admin.auth.login') && $request->isMethodSafe()) {
            return redirect()->route('filament.admin.pages.accounting-reports', ['report'=>'profit']);
        }

        if ($request->routeIs('filament.admin.pages.accounting-reports') && $request->isMethodSafe()) {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');
            return $response;
        }

        // Livewire's frontend runtime is a read-only framework asset, not a component action.
        if ($request->isMethodSafe() && ($request->routeIs('livewire.js', 'livewire.min.js', 'livewire.*.js') || $request->is('livewire/livewire.js', 'livewire/livewire.min.js', 'livewire-*/livewire.js', 'livewire-*/livewire.min.js'))) {
            return $next($request);
        }

        // Native panel styles, scripts and public branding are read-only infrastructure.
        if ($request->isMethodSafe() && $request->routeIs('brand.icon', 'brand.manifest', 'app-version')) {
            return $next($request);
        }

        if ($request->isMethodSafe() && $request->routeIs('pwa.unread-count')) {
            return response()->json(['count' => 0])->header('Cache-Control', 'private, no-store');
        }

        // File Hub: its page, its file routes, and Livewire updates that touch
        // only the File Hub page (plus the toast component its actions use).
        // File Hub checks every file and folder itself, so this opens no other page.
        if ($this->isFileHubRequest($request)) {
            return $next($request);
        }

        if ($request->routeIs('accounting.reports', 'accounting.workbook', 'accounting.reports.download', 'accounting.loans', 'accounting.loans.download', 'accounting.streamers.download')) {
            abort_unless($request->isMethodSafe(), 403);
            return $next($request);
        }

        abort_unless($request->routeIs(
            'account.password.edit',
            'account.password.update',
            'filament.admin.auth.logout',
            'impersonation.stop',
        ), 403);

        return $next($request);
    }

    /** Livewire components an accounting user may update from the File Hub page. */
    private const FILE_HUB_COMPONENTS = [\App\Filament\Pages\FileHub::class, \Filament\Livewire\Notifications::class];

    private function isFileHubRequest(Request $request): bool
    {
        if ($request->routeIs('file-hub.*')) return true;
        if ($request->routeIs('filament.admin.pages.file-hub')) return $request->isMethodSafe();
        if (! $request->routeIs('*livewire.update') || $request->isMethodSafe()) return false;

        $components = $request->input('components');
        if (! is_array($components) || $components === []) return false;

        foreach ($components as $component) {
            $snapshot = is_array($component) ? json_decode((string) ($component['snapshot'] ?? ''), true) : null;
            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null;
            if (! is_string($name) || ! in_array($name, self::FILE_HUB_COMPONENTS, true)) return false;
        }

        // Livewire checks each snapshot's checksum before running it, so the names
        // can't be forged. The toast component on its own only shows the person's
        // own notifications, so a request for it alone is fine too.
        return true;
    }
}
