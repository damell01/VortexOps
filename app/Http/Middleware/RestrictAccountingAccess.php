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

        abort_unless($request->routeIs(
            'accounting.reports',
            'accounting.workbook',
            'accounting.reports.download',
            'accounting.loans',
            'accounting.loans.download',
            'account.password.edit',
            'account.password.update',
            'filament.admin.auth.logout',
            'impersonation.stop',
        ), 403);

        return $next($request);
    }
}

