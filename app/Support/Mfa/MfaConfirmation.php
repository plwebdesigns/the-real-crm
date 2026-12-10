<?php

namespace App\Support\Mfa;

use App\Models\User;

/**
 * Two session markers. The pass flag lasts for the session. The step-up
 * timestamp is only the short window that can mint an API token.
 */
final class MfaConfirmation
{
    public const string SESSION_KEY = 'mfa_passed';

    public const string STEP_UP_KEY = 'mfa_confirmed_at';

    public function pass(User $user): void
    {
        session([
            self::SESSION_KEY => $user->getKey().'|'.hash('sha256', $user->getAuthPassword()),
        ]);
    }

    public function hasPassed(User $user): bool
    {
        $value = session(self::SESSION_KEY);

        if ($value === null || $value === '' || $value === false) {
            return false;
        }

        if (is_string($value) && str_contains($value, '|')) {
            return hash_equals(
                $user->getKey().'|'.hash('sha256', $user->getAuthPassword()),
                $value,
            );
        }

        return true;
    }

    public function confirm(): void
    {
        session([self::STEP_UP_KEY => now()->getTimestamp()]);
    }

    public function isFresh(): bool
    {
        $confirmedAt = session(self::STEP_UP_KEY);

        if (! is_numeric($confirmedAt)) {
            return false;
        }

        $minutes = max(1, (int) config('security.step_up_minutes'));

        return (now()->getTimestamp() - (int) $confirmedAt) < ($minutes * 60);
    }
}
