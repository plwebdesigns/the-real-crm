<?php

namespace App\Observers;

use App\Enums\AuditEvent;
use App\Models\Lead;
use App\Models\LeadUser;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\SaleUser;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class AuditObserver
{
    public function __construct(
        private AuditLogger $logger,
        private AuditContext $context,
    ) {}

    public function created(Model $model): void
    {
        if ($model instanceof LeadUser || $model instanceof SaleUser) {
            $this->logger->record(AuditEvent::Assigned, $model, $this->pair($model, created: true));

            return;
        }

        if ($model instanceof PersonalAccessToken) {
            $this->tokenEvent(AuditEvent::Created, $model, $this->pair($model, created: true));

            return;
        }

        $event = $model instanceof Lead && $this->context->leadEvent instanceof AuditEvent
            ? $this->context->leadEvent
            : AuditEvent::Created;

        $this->logger->record($event, $model, $this->pair($model, created: true));
    }

    public function updated(Model $model): void
    {
        if ($model instanceof PersonalAccessToken) {
            if ($this->onlyIgnoredChanges($model)) {
                return;
            }

            $this->tokenEvent(AuditEvent::Updated, $model, $this->changed($model));

            return;
        }

        if ($model instanceof User) {
            $this->updatedUser($model);

            return;
        }

        if ($model instanceof Location) {
            $this->updatedLocation($model);

            return;
        }

        if ($model instanceof LeadUser) {
            return;
        }

        if ($model instanceof SaleUser) {
            $changes = $this->changed($model);

            if ($changes === []) {
                return;
            }

            $this->logger->record(AuditEvent::Updated, $model, $changes);

            return;
        }

        $event = $model instanceof Lead && $this->context->leadEvent instanceof AuditEvent
            ? $this->context->leadEvent
            : AuditEvent::Updated;

        $this->logger->record($event, $model, $this->changed($model));
    }

    public function deleted(Model $model): void
    {
        if (method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
            return;
        }

        if ($model instanceof LeadUser || $model instanceof SaleUser) {
            $this->logger->record(AuditEvent::Unassigned, $model, $this->pair($model, created: false));

            return;
        }

        if ($model instanceof PersonalAccessToken) {
            $this->tokenEvent(AuditEvent::Deleted, $model, $this->pair($model, created: false), [
                'revoked' => true,
            ]);

            return;
        }

        $this->logger->record(AuditEvent::Deleted, $model, $this->pair($model, created: false));
    }

    public function restored(Model $model): void
    {
        $this->logger->record(AuditEvent::Restored, $model);
    }

    public function forceDeleted(Model $model): void
    {
        $this->logger->record(AuditEvent::ForceDeleted, $model, $this->pair($model, created: false));
    }

    private function updatedUser(User $user): void
    {
        $changes = $this->changed($user);

        if (array_key_exists('password', $changes)) {
            $this->logger->record(AuditEvent::PasswordChanged, $user, [
                'password' => $changes['password'],
            ]);
            unset($changes['password']);
        }

        if (! $this->context->suppressMfaEvents) {
            $this->mfaEvents($user, $changes);
            unset(
                $changes['app_authentication_secret'],
                $changes['app_authentication_recovery_codes'],
                $changes['has_email_authentication'],
            );
        } else {
            unset(
                $changes['app_authentication_secret'],
                $changes['app_authentication_recovery_codes'],
                $changes['has_email_authentication'],
            );
        }

        if (array_key_exists('role', $changes)) {
            $this->logger->record(AuditEvent::RoleChanged, $user, [
                'role' => $changes['role'],
            ]);
            unset($changes['role']);
        }

        if (array_key_exists('deactivated_at', $changes)) {
            $new = $changes['deactivated_at']['new'] ?? null;
            $event = $new === null ? AuditEvent::Reactivated : AuditEvent::Deactivated;
            $this->logger->record($event, $user, [
                'deactivated_at' => $changes['deactivated_at'],
            ]);
            unset($changes['deactivated_at']);
        }

        if ($changes !== []) {
            $this->logger->record(AuditEvent::Updated, $user, $changes);
        }
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private function mfaEvents(User $user, array $changes): void
    {
        if (isset($changes['app_authentication_secret'])) {
            $wasSet = filled($changes['app_authentication_secret']['old'] ?? null);
            $isSet = filled($changes['app_authentication_secret']['new'] ?? null);

            if (! $wasSet && $isSet) {
                $this->logger->record(AuditEvent::MfaEnabled, $user, [], ['method' => 'app']);
            } elseif ($wasSet && ! $isSet) {
                $this->logger->record(AuditEvent::MfaDisabled, $user, [], ['method' => 'app']);
            }
        }

        if (isset($changes['has_email_authentication'])) {
            $enabled = (bool) ($changes['has_email_authentication']['new'] ?? false);

            $this->logger->record(
                $enabled ? AuditEvent::MfaEnabled : AuditEvent::MfaDisabled,
                $user,
                [],
                ['method' => 'email'],
            );
        }

        if (
            isset($changes['app_authentication_recovery_codes'])
            && filled($changes['app_authentication_recovery_codes']['old'] ?? null)
            && filled($user->getAppAuthenticationSecret())
            && ! array_key_exists('app_authentication_secret', $changes)
        ) {
            $oldCodes = $this->recoveryCodeList($user->getRawOriginal('app_authentication_recovery_codes'));
            $newCodes = $this->recoveryCodeList($user->getAppAuthenticationRecoveryCodes());

            if ($this->usedOneRecoveryCode($oldCodes, $newCodes)) {
                $this->logger->record(AuditEvent::MfaRecoveryCodeUsed, $user, [], [
                    'method' => 'app',
                    'remaining' => count($newCodes),
                ]);
            } else {
                $this->logger->record(AuditEvent::MfaRecoveryCodesRegenerated, $user, [], ['method' => 'app']);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function recoveryCodeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map(strval(...), $value));
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = json_decode(Crypt::decryptString($value), true);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_map(strval(...), $decoded));
    }

    /**
     * @param  list<string>  $oldCodes
     * @param  list<string>  $newCodes
     */
    private function usedOneRecoveryCode(array $oldCodes, array $newCodes): bool
    {
        if (count($newCodes) !== count($oldCodes) - 1) {
            return false;
        }

        foreach ($newCodes as $code) {
            if (! in_array($code, $oldCodes, true)) {
                return false;
            }
        }

        return true;
    }

    private function updatedLocation(Location $location): void
    {
        $changes = $this->changed($location);

        if (isset($changes['require_mfa_for_all'])) {
            $this->logger->record(AuditEvent::MfaPolicyChanged, $location, [
                'require_mfa_for_all' => $changes['require_mfa_for_all'],
            ]);
            unset($changes['require_mfa_for_all']);
        }

        if ($changes !== []) {
            $this->logger->record(AuditEvent::Updated, $location, $changes);
        }
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, mixed>  $metadata
     */
    private function tokenEvent(AuditEvent $event, PersonalAccessToken $token, array $changes, array $metadata = []): void
    {
        $owner = $token->tokenable;

        $this->logger->record(
            $event,
            $token,
            $changes,
            $metadata,
            actor: $owner instanceof User ? $owner : null,
        );
    }

    /**
     * Sanctum touches last_used_at while the guard is still resolving the user.
     * Auditing that touch would call auth() and re-enter the guard.
     */
    private function onlyIgnoredChanges(Model $model): bool
    {
        $ignored = config('audit.ignored_attributes', []);
        $changed = array_keys($model->getChanges());

        foreach ($changed as $field) {
            if (! in_array($field, $ignored, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function changed(Model $model): array
    {
        $changes = [];

        foreach ($model->getChanges() as $field => $new) {
            $changes[$field] = [
                'old' => $model->getOriginal($field),
                'new' => $new,
            ];
        }

        return $changes;
    }

    /**
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function pair(Model $model, bool $created): array
    {
        $attributes = $model->getAttributes();
        $changes = [];

        foreach ($attributes as $field => $value) {
            if ($field === 'id') {
                continue;
            }

            $changes[$field] = $created
                ? ['old' => null, 'new' => $model->getAttribute($field)]
                : ['old' => $model->getOriginal($field) ?? $model->getAttribute($field), 'new' => null];
        }

        return $changes;
    }
}
