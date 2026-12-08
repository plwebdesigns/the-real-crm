<?php

namespace App\Support\Mfa;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditLogger;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MfaReset
{
    public function __construct(
        private AuditLogger $logger,
        private AuditContext $context,
        private RememberedDevices $devices,
    ) {}

    public function reset(User $actor, User $target, string $source = 'admin'): void
    {
        $this->context->suppressMfaEvents = true;

        try {
            $target->forceFill([
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
                'has_email_authentication' => false,
                'remember_token' => Str::random(60),
            ])->save();
        } finally {
            $this->context->suppressMfaEvents = false;
        }

        $this->devices->forgetAll($target, $source);
        DB::table('sessions')->where('user_id', $target->getKey())->delete();

        $this->logger->record(AuditEvent::MfaResetByAdmin, $target, [], [
            'reset_by' => $actor->id,
            'source' => $source,
        ], actor: $actor);
    }

    public function userHasApp(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public function verifyCode(User $user, string $code): bool
    {
        if ($code === '') {
            return false;
        }

        if ($this->userHasApp($user)) {
            $app = AppAuthentication::make()->recoverable();

            if ($app->verifyCode($code, $user->getAppAuthenticationSecret(), shouldPreventCodeReuse: true)) {
                return true;
            }

            if (filled($user->getAppAuthenticationRecoveryCodes()) && $app->verifyRecoveryCode($code, $user)) {
                return true;
            }
        }

        if ($user->hasEmailAuthentication() && config('security.mfa_email_codes')) {
            return EmailAuthentication::make()->verifyCode($code, $user);
        }

        return false;
    }
}
