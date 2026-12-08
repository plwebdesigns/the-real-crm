<?php

namespace App\Support\Audit;

final class DemoPrivacy
{
    public static function enabled(): bool
    {
        return (bool) config('security.demo_mode');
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
