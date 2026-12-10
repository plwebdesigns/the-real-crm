<?php

namespace App\Filament\Auth;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaAttemptGuard;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\RememberedDevices;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\MultiFactor\Contracts\HasBeforeChallengeHook;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    private bool $mfaSatisfied = false;

    private bool $codeWasAccepted = false;

    private bool $rememberDeviceRequested = false;

    public function authenticate(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();
            $this->logLockout();

            return null;
        }

        $data = $this->form->getState();

        /** @var SessionGuard $authGuard */
        $authGuard = Filament::auth();

        $authProvider = $authGuard->getProvider(); /** @phpstan-ignore-line */
        $credentials = $this->getCredentialsFromFormData($data);
        $remember = $data['remember'] ?? false;
        $timeboxDuration = (int) config('auth.timebox_duration', 200_000);

        $user = app(Timebox::class)->call(function (Timebox $timebox) use ($authProvider, $authGuard, $credentials, $remember): Authenticatable {
            $this->fireAttemptingEvent($authGuard, $credentials, $remember);

            $user = $authProvider->retrieveByCredentials($credentials);

            if ((! $user) || (! $authProvider->validateCredentials($user, $credentials))) {
                $this->userUndertakingMultiFactorAuthentication = null;

                $this->fireFailedEvent($authGuard, $user, $credentials);
                $this->throwFailureValidationException();
            }

            if (! $this->isUserAllowedToAccessPanel($user)) {
                $this->userUndertakingMultiFactorAuthentication = null;

                $this->fireFailedEvent($authGuard, $user, $credentials);
                $this->throwFailureValidationException();
            }

            $timebox->returnEarly();

            return $user;
        }, $timeboxDuration);

        $needsMultiFactorChallenge = app(Timebox::class)->call(function (Timebox $timebox) use ($user): bool {
            if (DemoPrivacy::enabled()) {
                return false;
            }

            if ($user instanceof User && app(RememberedDevices::class)->matches($user)) {
                $this->mfaSatisfied = true;

                return false;
            }

            if (
                filled($this->userUndertakingMultiFactorAuthentication) &&
                (decrypt($this->userUndertakingMultiFactorAuthentication) === $user->getAuthIdentifier())
            ) {
                if ($user instanceof User && app(MfaAttemptGuard::class)->isLocked($user)) {
                    return true;
                }

                if ($this->isMultiFactorChallengeRateLimited($user)) {
                    $this->logChallengeFailure($user, 'rate_limited');

                    return true;
                }

                try {
                    $this->multiFactorChallengeForm->validate();
                } catch (ValidationException $exception) {
                    $this->logChallengeFailure($user, 'invalid_code');

                    throw $exception;
                }

                $this->mfaSatisfied = true;
                $this->codeWasAccepted = true;
                $this->rememberDeviceRequested = (bool) data_get($this->data, 'multiFactor.rememberDevice')
                    && ! DemoPrivacy::enabled();

                return false;
            }

            foreach (Filament::getMultiFactorAuthenticationProviders() as $multiFactorAuthenticationProvider) {
                if (! $multiFactorAuthenticationProvider->isEnabled($user)) {
                    continue;
                }

                $this->userUndertakingMultiFactorAuthentication = encrypt($user->getAuthIdentifier());

                if ($multiFactorAuthenticationProvider instanceof HasBeforeChallengeHook) {
                    $multiFactorAuthenticationProvider->beforeChallenge($user);
                }

                break;
            }

            if (filled($this->userUndertakingMultiFactorAuthentication)) {
                $this->multiFactorChallengeForm->fill();

                return true;
            }

            return false;
        }, $timeboxDuration);

        if ($needsMultiFactorChallenge) {
            return null;
        }

        if (! $authGuard->attemptWhen($credentials, fn (Authenticatable $authenticatable): bool => $this->isUserAllowedToAccessPanel($authenticatable), $remember)) {
            $this->fireFailedEvent($authGuard, $user, $credentials);
            $this->throwFailureValidationException();
        }

        session()->regenerate();

        if ($user instanceof User && $this->mfaSatisfied) {
            app(MfaConfirmation::class)->pass($user);
        }

        if ($user instanceof User && $this->codeWasAccepted) {
            app(MfaConfirmation::class)->confirm();
            app(MfaAttemptGuard::class)->clear($user);
        }

        if ($this->rememberDeviceRequested && $user instanceof User) {
            app(RememberedDevices::class)->remember($user);
        }

        return app(LoginResponse::class);
    }

    public function multiFactorChallengeForm(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn (): string => $this->loginLockoutMessage() ?? '')
                ->color('danger')
                ->visible(fn (): bool => $this->loginLockoutMessage() !== null),
            ...$schema->getComponents(withHidden: true),
            Checkbox::make('rememberDevice')
                ->label('Remember this device for '.config('security.remember_device_days').' days')
                ->visible(fn (): bool => ! DemoPrivacy::enabled()),
        ]);
    }

    private function logLockout(): void
    {
        $email = $this->data['email'] ?? request()->input('email');

        app(AuditLogger::class)->record(AuditEvent::Lockout, null, [], [
            'email' => DemoPrivacy::email(is_string($email) ? $email : null),
        ]);
    }

    private function logChallengeFailure(Authenticatable $user, string $reason): void
    {
        if (! $user instanceof User) {
            return;
        }

        app(MfaAttemptGuard::class)->recordLoginFailure($user);

        app(AuditLogger::class)->record(AuditEvent::MfaChallengeFailed, $user, [], [
            'reason' => $reason,
        ]);
    }

    private function loginLockoutMessage(): ?string
    {
        if (blank($this->userUndertakingMultiFactorAuthentication)) {
            return null;
        }

        $user = User::query()->find(decrypt($this->userUndertakingMultiFactorAuthentication));

        if (! $user instanceof User || ! app(MfaAttemptGuard::class)->isLocked($user)) {
            return null;
        }

        return app(MfaAttemptGuard::class)->lockoutMessage($user);
    }
}
