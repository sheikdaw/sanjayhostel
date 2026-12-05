<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class ActiveStaff
{
    public function handle(Request $request, Closure $next, ...$roles)
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && in_array($user->role, $roles ?: ['admin','account'], true), 403);
        return $next($request);
    }
}
