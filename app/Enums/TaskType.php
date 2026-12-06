<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;

enum TaskType: string implements HasLabel
{
    case Call = 'call';
    case Email = 'email';
    case Text = 'text';
    case Milestone = 'milestone';

    public function getLabel(): string|Htmlable|null
    {
        return match ($this) {
            self::Milestone => 'Deadline',
            default => $this->name,
        };
    }

    public function toActivityType(): LeadActivityType
    {
        return match ($this) {
            self::Milestone => LeadActivityType::Note,
            default => LeadActivityType::from($this->value),
        };
    }

    /**
     * Call, email, and text. Deadline tasks are created from milestones.
     *
     * @return array<string, string>
     */
    public static function followUpOptions(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if ($case === self::Milestone) {
                continue;
            }

            $options[$case->value] = (string) $case->getLabel();
        }

        return $options;
    }
}
