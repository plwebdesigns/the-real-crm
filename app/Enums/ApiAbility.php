<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum ApiAbility: string implements HasLabel
{
    case LeadsRead = 'leads:read';
    case LeadsWrite = 'leads:write';
    case TasksRead = 'tasks:read';
    case TasksWrite = 'tasks:write';
    case ActivitiesRead = 'activities:read';
    case ActivitiesWrite = 'activities:write';
    case SalesRead = 'sales:read';
    case LookupsRead = 'lookups:read';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::LeadsRead => 'Leads: read',
            self::LeadsWrite => 'Leads: write',
            self::TasksRead => 'Tasks: read',
            self::TasksWrite => 'Tasks: write',
            self::ActivitiesRead => 'Activities: read',
            self::ActivitiesWrite => 'Activities: write',
            self::SalesRead => 'Sales: read',
            self::LookupsRead => 'Lookups: read',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $ability) {
            $options[$ability->value] = (string) $ability->getLabel();
        }

        return $options;
    }
}
