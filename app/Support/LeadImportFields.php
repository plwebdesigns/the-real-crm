<?php

namespace App\Support;

use App\Enums\LeadActivityType;

/**
 * Column targets and the built-in vendor presets.
 *
 * Presets use the header names from the vendor help articles. A real export
 * can still differ; unmapped columns stay ignored until someone maps them.
 */
class LeadImportFields
{
    /**
     * @var array<string, string>
     */
    public const array TARGETS = [
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'full_name' => 'Full name (split into first and last)',
        'email' => 'Email',
        'phone' => 'Phone',
        'type' => 'Type',
        'status' => 'Status',
        'source' => 'Source',
        'agent' => 'Assigned agent',
        'property_location' => 'Property location',
        'property_type' => 'Property type',
        'price_range' => 'Price range',
        'bedrooms' => 'Bedrooms',
        'bathrooms' => 'Bathrooms',
        'garage' => 'Garage',
        'pool' => 'Pool',
        'notes' => 'Summary notes',
        'activity_note' => 'Activity: note',
        'activity_call' => 'Activity: call',
        'activity_email' => 'Activity: email',
        'activity_text' => 'Activity: text',
        'activity_meeting' => 'Activity: meeting',
        'activity_happened_at' => 'Activity date',
        'date_added' => 'Date added',
        'external_id' => 'External id',
    ];

    /**
     * Targets that only the first matching header should receive.
     *
     * @var list<string>
     */
    private const array EXCLUSIVE = [
        'email',
        'phone',
    ];

    public static function isTarget(string $target): bool
    {
        return array_key_exists($target, self::TARGETS);
    }

    public static function activityType(string $target): ?LeadActivityType
    {
        return match ($target) {
            'activity_note' => LeadActivityType::Note,
            'activity_call' => LeadActivityType::Call,
            'activity_email' => LeadActivityType::Email,
            'activity_text' => LeadActivityType::Text,
            'activity_meeting' => LeadActivityType::Meeting,
            default => null,
        };
    }

    /**
     * @return array<string, array{label: string, columns: array<string, string>}>
     */
    public static function builtins(): array
    {
        return [
            'the_real_crm' => [
                'label' => 'The Real CRM',
                'columns' => [
                    'First Name' => 'first_name',
                    'Last Name' => 'last_name',
                    'Email' => 'email',
                    'Phone' => 'phone',
                    'Type' => 'type',
                    'Status' => 'status',
                    'Source' => 'source',
                    'Assigned Agent' => 'agent',
                    'Property Location' => 'property_location',
                    'Property Type' => 'property_type',
                    'Price Range' => 'price_range',
                    'Bedrooms' => 'bedrooms',
                    'Bathrooms' => 'bathrooms',
                    'Garage' => 'garage',
                    'Pool' => 'pool',
                    'Notes' => 'notes',
                    'Date Added' => 'date_added',
                ],
            ],
            'follow_up_boss' => [
                'label' => 'Follow Up Boss (All Columns)',
                'columns' => [
                    'First Name' => 'first_name',
                    'Last Name' => 'last_name',
                    'Name' => 'full_name',
                    'Email 1' => 'email',
                    'Phone 1' => 'phone',
                    'Stage' => 'status',
                    'Lead Source' => 'source',
                    'Assigned To' => 'agent',
                    'Property Address' => 'property_location',
                    'Property Price' => 'price_range',
                    'Property Beds' => 'bedrooms',
                    'Property Baths' => 'bathrooms',
                    'Date Added' => 'date_added',
                    'Notes' => 'activity_note',
                    'Background' => 'activity_note',
                    'Message' => 'activity_note',
                    'Description' => 'activity_note',
                    'Calls' => 'activity_call',
                    'Texts' => 'activity_text',
                ],
            ],
            'boldtrail' => [
                'label' => 'BoldTrail / kvCORE',
                'columns' => [
                    'First Name' => 'first_name',
                    'Last Name' => 'last_name',
                    'Email' => 'email',
                    'Second Email' => 'email',
                    'Cell' => 'phone',
                    'Cell Phone 1' => 'phone',
                    'Home Phone' => 'phone',
                    'Work Phone' => 'phone',
                    'Status' => 'status',
                    'Source' => 'source',
                    'Deal Type' => 'type',
                    'Assigned Agent Name' => 'agent',
                    'Primary City' => 'property_location',
                    'Primary Address' => 'property_location',
                    'Primary Beds' => 'bedrooms',
                    'Agent Notes' => 'activity_note',
                    'Note' => 'activity_note',
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    public static function applyBuiltin(string $key, array $headers): array
    {
        $definition = self::builtins()[$key] ?? null;

        if ($definition === null) {
            return [];
        }

        $actualByKey = [];

        foreach ($headers as $header) {
            $actualByKey[self::headerKey($header)] = $header;
        }

        $mapping = [];
        $usedExclusive = [];

        foreach ($definition['columns'] as $label => $target) {
            $actual = $actualByKey[self::headerKey($label)] ?? null;

            if ($actual === null || isset($mapping[$actual])) {
                continue;
            }

            if (in_array($target, self::EXCLUSIVE, true) && isset($usedExclusive[$target])) {
                continue;
            }

            if ($target === 'property_location' && isset($usedExclusive['property_location'])) {
                continue;
            }

            $mapping[$actual] = $target;
            $usedExclusive[$target] = true;
        }

        if ($key === 'follow_up_boss') {
            foreach ($headers as $header) {
                if (isset($mapping[$header])) {
                    continue;
                }

                if (preg_match('/^notes\s+\d+$/i', $header) === 1) {
                    $mapping[$header] = 'activity_note';
                } elseif (preg_match('/^calls\s+\d+$/i', $header) === 1) {
                    $mapping[$header] = 'activity_call';
                } elseif (preg_match('/^texts\s+\d+$/i', $header) === 1) {
                    $mapping[$header] = 'activity_text';
                }
            }
        }

        return $mapping;
    }

    public static function headerKey(string $header): string
    {
        return mb_strtolower(trim($header));
    }
}
