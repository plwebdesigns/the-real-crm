<?php

namespace App\Support;

use App\Enums\MilestoneAnchor;

/**
 * Seeded contract-to-close steps. Offsets are a starting point an office can edit.
 */
final class DefaultMilestoneSteps
{
    /**
     * @return list<array{name: string, slug: string, sort_order: int, anchor: MilestoneAnchor, offset_days: int, is_required: bool}>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'Under contract',
                'slug' => 'under_contract',
                'sort_order' => 1,
                'anchor' => MilestoneAnchor::Contract,
                'offset_days' => 0,
                'is_required' => true,
            ],
            [
                'name' => 'Inspection',
                'slug' => 'inspection',
                'sort_order' => 2,
                'anchor' => MilestoneAnchor::Contract,
                'offset_days' => 10,
                'is_required' => true,
            ],
            [
                'name' => 'Appraisal',
                'slug' => 'appraisal',
                'sort_order' => 3,
                'anchor' => MilestoneAnchor::Contract,
                'offset_days' => 14,
                'is_required' => true,
            ],
            [
                'name' => 'Financing contingency',
                'slug' => 'financing',
                'sort_order' => 4,
                'anchor' => MilestoneAnchor::Contract,
                'offset_days' => 21,
                'is_required' => true,
            ],
            [
                'name' => 'Clear to close',
                'slug' => 'clear_to_close',
                'sort_order' => 5,
                'anchor' => MilestoneAnchor::Close,
                'offset_days' => -3,
                'is_required' => true,
            ],
            [
                'name' => 'Closing',
                'slug' => 'closing',
                'sort_order' => 6,
                'anchor' => MilestoneAnchor::Close,
                'offset_days' => 0,
                'is_required' => true,
            ],
        ];
    }
}
