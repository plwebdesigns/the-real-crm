<?php

namespace Database\Factories;

use App\Enums\LeadImportRowOutcome;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadImportRow>
 */
class LeadImportRowFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lead_import_id' => LeadImport::factory(),
            'row_number' => 1,
            'outcome' => LeadImportRowOutcome::Created,
            'reason' => null,
            'warnings' => null,
            'was_trashed' => false,
        ];
    }
}
