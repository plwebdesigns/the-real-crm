<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum UserRole: string implements HasLabel
{
    case Agent = 'agent';
    case OfficeManager = 'office_manager';
    case Broker = 'broker';
    case SuperAdmin = 'super_admin';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Agent => 'Agent',
            self::OfficeManager => 'Office manager',
            self::Broker => 'Broker',
            self::SuperAdmin => 'Super admin',
        };
    }

    /**
     * Office managers, brokers, and super admins. This is what `is_admin`
     * meant for office managers and super admins. Brokers are included
     * because they have the same write access as a super admin.
     */
    public function canAdminister(): bool
    {
        return match ($this) {
            self::OfficeManager, self::Broker, self::SuperAdmin => true,
            self::Agent => false,
        };
    }

    /**
     * Brokers and super admins. Firm-wide visibility and the writes that
     * used to be super-admin only. A broker also works their own deals.
     * A super admin does not.
     */
    public function seesAllOffices(): bool
    {
        return match ($this) {
            self::Broker, self::SuperAdmin => true,
            self::Agent, self::OfficeManager => false,
        };
    }

    /**
     * No current role is read-only. The check stays so a later role can opt in.
     */
    public function isReadOnly(): bool
    {
        return false;
    }

    public function requiresLocation(): bool
    {
        return match ($this) {
            self::Agent, self::OfficeManager => true,
            self::Broker, self::SuperAdmin => false,
        };
    }

    public static function parse(mixed $role): self
    {
        if ($role instanceof self) {
            return $role;
        }

        if (is_string($role)) {
            return self::tryFrom($role) ?? self::Agent;
        }

        return self::Agent;
    }
}
