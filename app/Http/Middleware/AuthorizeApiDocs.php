<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API docs are public on local and staging. Everywhere else needs a
 * signed-in panel user or a Sanctum bearer token.
 */
class AuthorizeApiDocs
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment(['local', 'staging'])) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User) {
            $guardUser = auth('sanctum')->user();
            $user = $guardUser instanceof User ? $guardUser : null;
        }

        if ($user instanceof User && ! $user->isDeactivated()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $login = Filament::getLoginUrl();

        return redirect()->guest(is_string($login) ? $login : '/login');
    }
}
