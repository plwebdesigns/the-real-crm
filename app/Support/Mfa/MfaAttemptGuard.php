<?php

namespace App\Support\Mfa;

use App\Enums\AuditEvent;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\Mfa\MfaVerificationLocked;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Five tries a minute, ten an hour, and twenty a day. The longer caps lock
 * verification and tell the user and their admins.
 */
final class MfaAttemptGuard
{
    public function __construct(private AuditLogger $logger) {}

    public function isLocked(User $user): bool
    {
        return Cache::has($this->lockKey($user));
    }

    public function tooManyPerMinute(User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->minuteKey($user), 5);
    }

    public function recordFailure(User $user): void
    {
        if ($this->isLocked($user)) {
            return;
        }

        RateLimiter::hit($this->minuteKey($user), 60);
        $this->recordLongerWindow($user);
    }

    /**
     * The login form already counts the per-minute try.
     */
    public function recordLoginFailure(User $user): void
    {
        if ($this->isLocked($user)) {
            return;
        }

        $this->recordLongerWindow($user);
    }

    public function clear(User $user): void
    {
        RateLimiter::clear($this->minuteKey($user));
        RateLimiter::clear($this->hourKey($user));
        RateLimiter::clear($this->dayKey($user));
        $this->clearPasswordAttempts($user);
        Cache::forget($this->lockKey($user));
    }

    public function tooManyPasswordAttempts(User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->passwordMinuteKey($user), 5);
    }

    public function passwordIsLocked(User $user): bool
    {
        return Cache::has($this->passwordLockKey($user));
    }

    /**
     * The message for a blocked password confirmation, or null when the user can try.
     */
    public function passwordAttemptMessage(User $user): ?string
    {
        if ($this->passwordIsLocked($user)) {
            return $this->passwordLockoutMessage($user);
        }

        if ($this->tooManyPasswordAttempts($user)) {
            return 'Too many attempts. Try again in a minute.';
        }

        return null;
    }

    public function passwordLockoutMessage(User $user): string
    {
        $until = $this->passwordLockedUntil($user);
        $when = $until instanceof Carbon
            ? $until->timezone((string) config('app.timezone'))->format('M j, Y g:i A')
            : 'the lock expires';

        return "Password confirmation is locked until {$when}. Ask an office manager or broker to unlock it.";
    }

    public function recordPasswordFailure(User $user): void
    {
        if ($this->passwordIsLocked($user)) {
            return;
        }

        $minuteKey = $this->passwordMinuteKey($user);
        RateLimiter::hit($minuteKey, 60);
        $this->rememberPasswordLimiterKey($user, $minuteKey);

        $hourKey = $this->passwordHourKey($user);
        $dayKey = $this->passwordDayKey($user);
        RateLimiter::hit($hourKey, 3600);
        RateLimiter::hit($dayKey, 86400);
        $this->rememberPasswordLimiterKey($user, $hourKey);
        $this->rememberPasswordLimiterKey($user, $dayKey);

        if (RateLimiter::attempts($dayKey) >= 20) {
            $this->lockPassword($user, 86400, 'day');

            return;
        }

        if (RateLimiter::attempts($hourKey) >= 10) {
            $this->lockPassword($user, 3600, 'hour');
        }
    }

    public function clearPasswordAttempts(User $user): void
    {
        foreach ($this->passwordLimiterKeys($user) as $key) {
            RateLimiter::clear($key);
        }

        RateLimiter::clear($this->passwordMinuteKey($user));
        RateLimiter::clear($this->passwordHourKey($user));
        RateLimiter::clear($this->passwordDayKey($user));
        Cache::forget($this->passwordIndexKey($user));
        Cache::forget($this->passwordLockKey($user));
    }

    public function lockoutMessage(User $user): string
    {
        $until = $this->lockedUntil($user);
        $when = $until instanceof Carbon
            ? $until->timezone((string) config('app.timezone'))->format('M j, Y g:i A')
            : 'the lock expires';

        return "Multi-factor verification is locked until {$when}. Ask an office manager or broker to unlock it.";
    }

    public function lockedUntil(User $user): ?Carbon
    {
        $value = Cache::get($this->lockKey($user));

        if (! is_array($value) || ! isset($value['expires_at']) || ! is_string($value['expires_at'])) {
            return null;
        }

        return Carbon::parse($value['expires_at']);
    }

    private function recordLongerWindow(User $user): void
    {
        RateLimiter::hit($this->hourKey($user), 3600);
        RateLimiter::hit($this->dayKey($user), 86400);

        if (RateLimiter::attempts($this->dayKey($user)) >= 20) {
            $this->lock($user, 86400, 'day');

            return;
        }

        if (RateLimiter::attempts($this->hourKey($user)) >= 10) {
            $this->lock($user, 3600, 'hour');
        }
    }

    private function lock(User $user, int $seconds, string $window): void
    {
        if ($this->isLocked($user)) {
            return;
        }

        $expiresAt = now()->addSeconds($seconds);

        Cache::put($this->lockKey($user), [
            'window' => $window,
            'expires_at' => $expiresAt->toIso8601String(),
        ], $seconds);

        $this->logger->record(AuditEvent::MfaLocked, $user, [], [
            'window' => $window,
            'cooldown_seconds' => $seconds,
        ]);

        $notification = new MfaVerificationLocked(
            $user->name,
            $expiresAt->timezone((string) config('app.timezone'))->format('M j, Y g:i A'),
        );

        try {
            $user->notify($notification);

            foreach ($this->adminsFor($user) as $admin) {
                $admin->notify($notification);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return list<User>
     */
    private function adminsFor(User $user): array
    {
        return User::query()
            ->whereNull('deactivated_at')
            ->whereKeyNot($user->getKey())
            ->where(function ($query) use ($user): void {
                $query->whereIn('role', [UserRole::Broker, UserRole::SuperAdmin]);

                if ($user->location_id !== null) {
                    $query->orWhere(function ($query) use ($user): void {
                        $query->where('role', UserRole::OfficeManager)
                            ->where('location_id', $user->location_id);
                    });
                }
            })
            ->get()
            ->all();
    }

    private function minuteKey(User $user): string
    {
        return 'filament-multi-factor-challenge:'.$user->getKey();
    }

    private function hourKey(User $user): string
    {
        return 'mfa-failures-hour:'.$user->getKey();
    }

    private function dayKey(User $user): string
    {
        return 'mfa-failures-day:'.$user->getKey();
    }

    private function lockKey(User $user): string
    {
        return 'mfa-verification-lock:'.$user->getKey();
    }

    private function passwordLockedUntil(User $user): ?Carbon
    {
        $value = Cache::get($this->passwordLockKey($user));

        if (! is_array($value) || ! isset($value['expires_at']) || ! is_string($value['expires_at'])) {
            return null;
        }

        return Carbon::parse($value['expires_at']);
    }

    private function lockPassword(User $user, int $seconds, string $window): void
    {
        if ($this->passwordIsLocked($user)) {
            return;
        }

        Cache::put($this->passwordLockKey($user), [
            'expires_at' => now()->addSeconds($seconds)->toIso8601String(),
        ], $seconds);

        $this->logger->record(AuditEvent::MfaLocked, $user, [], [
            'window' => $window,
            'cooldown_seconds' => $seconds,
            'source' => 'password_step_up',
        ]);
    }

    private function rememberPasswordLimiterKey(User $user, string $key): void
    {
        $keys = $this->passwordLimiterKeys($user);

        if (! in_array($key, $keys, true)) {
            $keys[] = $key;
        }

        Cache::put($this->passwordIndexKey($user), $keys, 86400);
    }

    /**
     * @return list<string>
     */
    private function passwordLimiterKeys(User $user): array
    {
        $keys = Cache::get($this->passwordIndexKey($user), []);

        if (! is_array($keys)) {
            return [];
        }

        return array_values(array_filter($keys, is_string(...)));
    }

    private function passwordMinuteKey(User $user): string
    {
        return 'mfa-password-step-up:'.$user->getKey().'|'.(request()->ip() ?? 'unknown');
    }

    private function passwordHourKey(User $user): string
    {
        return 'mfa-password-failures-hour:'.$user->getKey();
    }

    private function passwordDayKey(User $user): string
    {
        return 'mfa-password-failures-day:'.$user->getKey();
    }

    private function passwordLockKey(User $user): string
    {
        return 'mfa-password-lock:'.$user->getKey();
    }

    private function passwordIndexKey(User $user): string
    {
        return 'mfa-password-step-up-keys:'.$user->getKey();
    }
}
