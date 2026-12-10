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
        RateLimiter::clear($this->passwordKey($user));
        Cache::forget($this->lockKey($user));
    }

    public function tooManyPasswordAttempts(User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->passwordKey($user), 5)
            || RateLimiter::tooManyAttempts($this->minuteKey($user), 5);
    }

    public function recordPasswordFailure(User $user): void
    {
        RateLimiter::hit($this->passwordKey($user), 60);
        RateLimiter::hit($this->minuteKey($user), 60);
    }

    public function clearPasswordAttempts(User $user): void
    {
        RateLimiter::clear($this->passwordKey($user));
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

    private function passwordKey(User $user): string
    {
        return 'mfa-password-step-up:'.$user->getKey().'|'.(request()->ip() ?? 'unknown');
    }
}
