<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CheckAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string  ...$extraRoles  roles allowed besides admin, e.g. 'admin:guide'
     * @return mixed
     */
    public function handle(Request $request, Closure $next, ...$extraRoles)
    {
        $user = $request->user();
        if (!$user || !($this->isAdmin($user) || in_array($user->role, $extraRoles, true))) {
            return response()->json(['message' => 'Authentication failed'], 403);
        }
        return $next($request);
    }

    public function isAdmin($user)
    {
        return $user->role == 'admin' ? true : false;
    }
}
