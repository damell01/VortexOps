<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($user && !$user->isOwner() && $user->getRoleNames()->sort()->values()->all() === ['fulfillment']
            && $user->streamer()->where('status','inactive')->exists()
            && !$request->routeIs('filament.admin.auth.logout','impersonation.stop')) {
            abort(403, 'This fulfillment account is inactive. Contact your administrator.');
        }

        if ($request->user()?->must_change_password
            && ! \App\Support\Impersonation::active()
            && ! $request->routeIs('account.password.*', 'filament.admin.auth.logout', 'impersonation.stop')) {
            return redirect()->route('account.password.edit');
        }

        return $next($request);
    }
}
