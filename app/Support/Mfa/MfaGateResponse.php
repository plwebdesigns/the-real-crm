<?php

namespace App\Support\Mfa;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A normal request is redirected. A Livewire update must stop rendering and
 * still answer 200, because Livewire only aborts the component for a redirect
 * and the router then returns that response as-is.
 */
final class MfaGateResponse
{
    public static function deny(Request $request, string $url): Response
    {
        if ($request->headers->has('X-Livewire') || str_contains($request->path(), 'livewire')) {
            abort(response()->json([
                'components' => [[
                    'effects' => [
                        'html' => '',
                        'redirect' => $url,
                    ],
                ]],
            ]));
        }

        return redirect()->guest($url);
    }
}
