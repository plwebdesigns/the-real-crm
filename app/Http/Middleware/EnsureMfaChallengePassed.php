<?php

namespace App\Http\Middleware;

use App\Filament\Pages\MfaChallenge;
use App\Models\User;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\MfaGateResponse;
use App\Support\Mfa\RememberedDevices;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMfaChallengePassed
{
    public function __construct(
        private MfaConfirmation $confirmation,
        private RememberedDevices $devices,
    ) {}

    /**
     * A session restored by Laravel's remember-me cookie has not passed the
     * MFA challenge. Send that user through the challenge before the panel.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $panel = Filament::getCurrentPanel() ?? Filament::getDefaultPanel();

        if (DemoPrivacy::enabled() || ! $user instanceof User || $panel === null || ! $user->hasEnabledMfa()) {
            return $next($request);
        }

        if ($this->confirmation->hasPassed($user)) {
            return $next($request);
        }

        if ($request->routeIs(
            $panel->generateRouteName('auth.logout'),
            MfaChallenge::getRouteName($panel),
        )) {
            return $next($request);
        }

        if ($this->devices->matches($user)) {
            $this->confirmation->pass($user);

            return $next($request);
        }

        return MfaGateResponse::deny($request, MfaChallenge::getUrl());
    }
}
