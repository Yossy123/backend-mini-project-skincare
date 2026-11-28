<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDoctor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->is_active === false || (! $user->isDoctor() && ! $user->isAdmin())) {
            return response()->json([
                'message' => 'Forbidden. Doctor access required.',
            ], 403);
        }

        return $next($request);
    }
}
