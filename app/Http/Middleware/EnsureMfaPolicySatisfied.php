<?php

namespace App\Http\Middleware;

use App\Filament\Pages\CreatePassword;
use App\Models\User;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaGateResponse;
use App\Support\Mfa\MfaPolicy;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMfaPolicySatisfied
{
    public function __construct(private MfaPolicy $policy) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $panel = Filament::getCurrentPanel() ?? Filament::getDefaultPanel();

        if (DemoPrivacy::enabled() || ! $user instanceof User || $panel === null) {
            return $next($request);
        }

        if ($this->allowsRoute($request, $panel->generateRouteName('auth.logout'), CreatePassword::getRouteName($panel), $panel->getSetUpRequiredMultiFactorAuthenticationRouteName())) {
            return $next($request);
        }

        if ($this->policy->hasEnabledProvider($user) || ! $this->policy->isRequiredFor($user)) {
            return $next($request);
        }

        return MfaGateResponse::deny($request, $panel->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    private function allowsRoute(Request $request, string ...$names): bool
    {
        return $request->routeIs(...array_filter($names));
    }
}
