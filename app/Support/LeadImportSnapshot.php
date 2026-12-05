<?php

namespace App\Support;

use BackedEnum;
use Carbon\CarbonInterface;

class LeadImportSnapshot
{
    public static function value(string $field, mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof CarbonInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($field === 'bathrooms') {
            return $value === null || $value === '' ? null : number_format((float) $value, 1, '.', '');
        }

        if ($field === 'bedrooms' || $field === 'lead_status_id' || $field === 'lead_source_id') {
            return $value === null || $value === '' ? null : (int) $value;
        }

        if ($field === 'garage' || $field === 'pool') {
            return $value === null ? null : (bool) $value;
        }

        return $value;
    }
}
