<?php

namespace App\Support\Mfa;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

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
                ->required(),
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

        $guard = app(MfaAttemptGuard::class);

        if ($user->hasEnabledMfa() && ($guard->isLocked($user) || $guard->tooManyPerMinute($user))) {
            $this->failStepUp('mfa_code', 'Too many attempts. Try again later.');
        }

        if ($user->hasEnabledMfa()) {
            $code = is_string($data['mfa_code'] ?? null) ? $data['mfa_code'] : '';

            if (! $this->codes->verifyCode($user, $code)) {
                $this->logger->record(AuditEvent::MfaChallengeFailed, $user, [], [
                    'reason' => 'token_step_up',
                ]);

                $this->failStepUp('mfa_code', 'That authentication code is invalid.');
            }

            $this->confirmation->confirm();

            return;
        }

        $passwordMessage = $guard->passwordAttemptMessage($user);

        if ($passwordMessage !== null) {
            $this->failStepUp('current_password', $passwordMessage);
        }

        $password = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';

        if (! Hash::check($password, $user->password)) {
            $guard->recordPasswordFailure($user);

            $this->failStepUp('current_password', 'The password is incorrect.');
        }

        $guard->clearPasswordAttempts($user);
        $this->confirmation->confirm();
    }

    /**
     * The action form stores fields at mountedActions.{n}.data.{field}.
     * A bare field name never reaches the input the person is looking at.
     */
    private function failStepUp(string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $this->stepUpErrorKey($field) => $message,
        ]);
    }

    private function stepUpErrorKey(string $field): string
    {
        $component = Livewire::current();

        if (
            is_object($component)
            && property_exists($component, 'mountedActions')
            && is_array($component->mountedActions)
            && $component->mountedActions !== []
        ) {
            $index = array_key_last($component->mountedActions);

            return 'mountedActions.'.$index.'.data.'.$field;
        }

        return $field;
    }
}
