<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveGuest
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user && $user->estado && $user->role?->nombre === 'HUESPED'
            && $user->role->estado && $user->huesped?->estado && $user->email_verified_at, 403);

        return $next($request);
    }
}
