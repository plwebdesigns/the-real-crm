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
     * Office managers and super admins. This is what `is_admin` meant:
     * a super admin was also an administrator.
     */
    public function canAdminister(): bool
    {
        return match ($this) {
            self::OfficeManager, self::SuperAdmin => true,
            self::Agent, self::Broker => false,
        };
    }

    /**
     * Brokers and super admins. This is what most `is_super_admin` checks
     * meant: firm-wide visibility, not the permission to edit.
     */
    public function seesAllOffices(): bool
    {
        return match ($this) {
            self::Broker, self::SuperAdmin => true,
            self::Agent, self::OfficeManager => false,
        };
    }

    public function isReadOnly(): bool
    {
        return $this === self::Broker;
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
