<?php

namespace App\Enums;

enum DuplicateLeadBehavior: string
{
    case Reject = 'reject';
    case Skip = 'skip';
    case Update = 'update';

    public static function parse(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_string($value)) {
            return self::tryFrom($value) ?? self::Reject;
        }

        return self::Reject;
    }
}
