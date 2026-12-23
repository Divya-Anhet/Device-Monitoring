<?php

namespace App\Http\Middleware;

use App\Models\Scopes\OrganizationDeviceScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureIsSuperAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->guest(route('admin.login'));
        }

        if (! $request->user()->isSuperAdmin()) {
            abort(Response::HTTP_FORBIDDEN, 'Access denied. Super Admin privileges required.');
        }

        $request->attributes->set(OrganizationDeviceScope::REQUEST_ATTRIBUTE, $request->user()->id);

        return $next($request);
    }
}
