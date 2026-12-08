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
        private MfaAttemptGuard $attempts,
    ) {}

    public function reset(?User $actor, User $target, string $source = 'admin', ?string $note = null): void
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
        $this->attempts->clear($target);
        DB::table('sessions')->where('user_id', $target->getKey())->delete();

        $metadata = ['source' => $source];

        if ($actor instanceof User) {
            $metadata['reset_by'] = $actor->id;
        }

        if ($note !== null) {
            $metadata['note'] = $note;
        }

        $this->logger->record(AuditEvent::MfaResetByAdmin, $target, [], $metadata, actor: $actor);
    }

    public function unlock(User $actor, User $target): void
    {
        $this->attempts->clear($target);

        $this->logger->record(AuditEvent::MfaUnlocked, $target, [], [
            'source' => 'admin',
        ], actor: $actor);
    }

    public function userHasApp(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public function verifyCode(User $user, string $code): bool
    {
        $guard = app(MfaAttemptGuard::class);

        if ($code === '' || $guard->isLocked($user)) {
            return false;
        }

        if ($this->userHasApp($user)) {
            $app = AppAuthentication::make()->recoverable()->codeWindow(1);

            if ($app->verifyCode($code, $user->getAppAuthenticationSecret(), shouldPreventCodeReuse: true)) {
                $guard->clear($user);

                return true;
            }

            if (filled($user->getAppAuthenticationRecoveryCodes()) && $app->verifyRecoveryCode($code, $user)) {
                $guard->clear($user);

                return true;
            }
        }

        if ($user->hasEmailAuthentication() && config('security.mfa_email_codes')) {
            if (EmailAuthentication::make()->verifyCode($code, $user)) {
                $guard->clear($user);

                return true;
            }
        }

        $guard->recordFailure($user);

        return false;
    }
}
