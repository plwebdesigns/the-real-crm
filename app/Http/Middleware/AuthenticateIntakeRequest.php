<?php

namespace App\Http\Middleware;

use App\Models\IntakeEndpoint;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateIntakeRequest
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $endpoint = $request->route('endpoint');

        if (! $endpoint instanceof IntakeEndpoint || ! $endpoint->authorizes($request)) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        return $next($request);
    }
}
