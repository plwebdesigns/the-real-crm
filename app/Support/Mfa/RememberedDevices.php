<?php

namespace App\Support\Mfa;

use App\Enums\AuditEvent;
use App\Models\MfaRememberedDevice;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Audit\DemoPrivacy;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

final class RememberedDevices
{
    public const string COOKIE = 'mfa_device';

    public function __construct(private AuditLogger $logger) {}

    public function remember(User $user): void
    {
        if (DemoPrivacy::enabled()) {
            Notification::make()
                ->title('Remembered devices are off on this demo')
                ->body('A shared demo account cannot be locked to one browser.')
                ->warning()
                ->send();

            return;
        }

        $plain = Str::random(64);
        $request = request();
        $days = max(1, (int) config('security.remember_device_days'));

        $device = $user->rememberedDevices()->create([
            'token_hash' => hash('sha256', $plain),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 512),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);

        Cookie::queue(cookie(
            self::COOKIE,
            $plain,
            $days * 24 * 60,
            '/',
            config('session.domain'),
            $request->isSecure() || app()->environment('production'),
            true,
            false,
            'lax',
        ));

        $this->logger->record(AuditEvent::MfaDeviceRemembered, $user, [], [
            'device_id' => $device->getKey(),
        ]);
    }

    public function matches(User $user): bool
    {
        $plain = request()->cookie(self::COOKIE);

        if (! is_string($plain) || $plain === '') {
            return false;
        }

        $device = $user->rememberedDevices()
            ->where('token_hash', hash('sha256', $plain))
            ->where('expires_at', '>', now())
            ->first();

        if (! $device instanceof MfaRememberedDevice) {
            return false;
        }

        $device->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    public function forget(User $user, MfaRememberedDevice $device): void
    {
        if ($device->user_id !== $user->id) {
            return;
        }

        $deviceId = $device->getKey();
        $device->delete();

        $this->logger->record(AuditEvent::MfaDeviceForgotten, $user, [], [
            'device_id' => $deviceId,
        ]);
    }

    public function forgetAll(User $user, string $reason): void
    {
        $count = $user->rememberedDevices()->count();

        if ($count === 0) {
            return;
        }

        $user->rememberedDevices()->delete();

        $this->logger->record(AuditEvent::MfaDeviceForgotten, $user, [], [
            'count' => $count,
            'reason' => $reason,
        ]);
    }
}
