<?php

namespace App\Support\Mfa;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class MfaStepUp
{
    public function __construct(
        private MfaConfirmation $confirmation,
        private MfaReset $codes,
        private AuditLogger $logger,
    ) {}

    public function isFresh(): bool
    {
        return $this->confirmation->isFresh();
    }

    /**
     * @return list<TextInput>
     */
    public function fields(User $user): array
    {
        if ($this->isFresh()) {
            return [];
        }

        if ($user->hasEnabledMfa()) {
            return [
                TextInput::make('mfa_code')
                    ->label('Authentication code')
                    ->helperText('Enter the code from your authenticator app, a recovery code, or an email code.')
                    ->required()
                    ->autocomplete('one-time-code'),
            ];
        }

        return [
            TextInput::make('current_password')
                ->label('Current password')
                ->password()
                ->revealable()
                ->required()
                ->currentPassword(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function assertConfirmed(User $user, array $data): void
    {
        if ($this->isFresh()) {
            return;
        }

        $this->consumeAttempt($user);

        if ($user->hasEnabledMfa()) {
            $code = is_string($data['mfa_code'] ?? null) ? $data['mfa_code'] : '';

            if (! $this->codes->verifyCode($user, $code)) {
                $this->logger->record(AuditEvent::MfaChallengeFailed, $user, [], [
                    'reason' => 'token_step_up',
                ]);

                throw ValidationException::withMessages([
                    'mfa_code' => 'That authentication code is invalid.',
                ]);
            }

            $this->confirmation->confirm();

            return;
        }

        $password = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';

        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The password is incorrect.',
            ]);
        }

        $this->confirmation->confirm();
    }

    private function consumeAttempt(User $user): void
    {
        $key = 'filament-multi-factor-challenge:'.$user->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'mfa_code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        RateLimiter::hit($key);
    }
}
