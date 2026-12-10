<?php

namespace App\Support\Audit;

use Illuminate\Support\Facades\Log;

final class DemoPrivacy
{
    /**
     * Demo mode is ignored when the environment is production or prod, in any
     * capitalization, so a stray MFA_DEMO_MODE value cannot turn MFA off on
     * the live site. The check reads the application environment, which
     * config:cache keeps.
     */
    public static function enabled(): bool
    {
        $requested = (bool) config('security.demo_mode');

        if ($requested && self::isProductionEnvironment()) {
            $request = request();

            if (! $request->attributes->get('mfa_demo_mode_ignored')) {
                $request->attributes->set('mfa_demo_mode_ignored', true);

                Log::warning('MFA_DEMO_MODE is set, but it is ignored because APP_ENV is production.');
            }

            return false;
        }

        return $requested;
    }

    /**
     * Treat "production" and "prod" as production after trim and lowercase.
     * app()->environment() is filled from the cached config value.
     */
    private static function isProductionEnvironment(): bool
    {
        foreach ([app()->environment(), config('app.env')] as $environment) {
            if (! is_string($environment)) {
                continue;
            }

            $normalized = strtolower(trim($environment));

            if ($normalized === 'production' || $normalized === 'prod') {
                return true;
            }
        }

        return false;
    }

    public static function email(?string $email): ?string
    {
        if (! is_string($email) || $email === '') {
            return null;
        }

        if (! self::enabled()) {
            return $email;
        }

        if (! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $first = $local === '' ? '' : substr($local, 0, 1);

        return $first.'***@'.$domain;
    }
}
