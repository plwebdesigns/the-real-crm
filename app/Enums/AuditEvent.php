<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum AuditEvent: string implements HasLabel
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case ForceDeleted = 'force_deleted';
    case RoleChanged = 'role_changed';
    case Deactivated = 'deactivated';
    case Reactivated = 'reactivated';
    case Assigned = 'assigned';
    case Unassigned = 'unassigned';
    case Login = 'login';
    case LoginFailed = 'login_failed';
    case Logout = 'logout';
    case Lockout = 'lockout';
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case MfaEnabled = 'mfa_enabled';
    case MfaDisabled = 'mfa_disabled';
    case MfaRecoveryCodesRegenerated = 'mfa_recovery_codes_regenerated';
    case MfaRecoveryCodeUsed = 'mfa_recovery_code_used';
    case MfaChallengeFailed = 'mfa_challenge_failed';
    case MfaLocked = 'mfa_locked';
    case MfaUnlocked = 'mfa_unlocked';
    case MfaResetByAdmin = 'mfa_reset_by_admin';
    case MfaDeviceRemembered = 'mfa_device_remembered';
    case MfaDeviceForgotten = 'mfa_device_forgotten';
    case MfaPolicyChanged = 'mfa_policy_changed';
    case Exported = 'exported';
    case BulkUpdated = 'bulk_updated';
    case ImportCompleted = 'import_completed';
    case ImportUndone = 'import_undone';
    case DuplicateMatched = 'duplicate_matched';
    case Pruned = 'pruned';

    public function getLabel(): string|Htmlable|null
    {
        return str_replace('_', ' ', $this->value);
    }
}
