<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // "api/admin/users/{id}" + GET  ->  "GET users/{id}"
        $method = $request->isMethod('HEAD') ? 'GET' : $request->method();
        $route = $method . ' ' . preg_replace('#^api/admin/#', '', (string) $request->route()?->uri());

        if (!$user || !Permissions::allows($user, $route, $request->route('id'))) {
            return response()->json(['message' => __('Forbidden. Admin access required.')], 403);
        }

        return $next($request);
    }
}