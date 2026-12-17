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
            return redirect()->route('filament.admin.pages.accounting-reports', ['report'=>'loans']);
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

        if ($request->routeIs('accounting.reports', 'accounting.workbook', 'accounting.reports.download', 'accounting.loans', 'accounting.loans.download')) {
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
}

