<?php

namespace App\Support\Mfa;

final class MfaConfirmation
{
    public const string SESSION_KEY = 'mfa_confirmed_at';

    public function confirm(): void
    {
        session([self::SESSION_KEY => now()->getTimestamp()]);
    }

    public function isFresh(): bool
    {
        $confirmedAt = session(self::SESSION_KEY);

        if (! is_numeric($confirmedAt)) {
            return false;
        }

        $minutes = max(1, (int) config('security.step_up_minutes'));

        return (now()->getTimestamp() - (int) $confirmedAt) < ($minutes * 60);
    }
}
