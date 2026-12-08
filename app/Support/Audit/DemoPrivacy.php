<?php

namespace App\Support\Audit;

use Illuminate\Support\Facades\Log;

final class DemoPrivacy
{
    /**
     * Demo mode is ignored when APP_ENV is production, so a stray
     * MFA_DEMO_MODE value cannot turn MFA off on the live site.
     */
    public static function enabled(): bool
    {
        $requested = (bool) config('security.demo_mode');

        if ($requested && app()->environment('production')) {
            $request = request();

            if (! $request->attributes->get('mfa_demo_mode_ignored')) {
                $request->attributes->set('mfa_demo_mode_ignored', true);

                Log::warning('MFA_DEMO_MODE is set, but it is ignored because APP_ENV is production.');
            }

            return false;
        }

        return $requested;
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
