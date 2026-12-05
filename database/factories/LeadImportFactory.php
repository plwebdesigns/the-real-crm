<?php

namespace Database\Factories;

use App\Enums\LeadImportAssignmentMode;
use App\Enums\LeadImportDuplicateMode;
use App\Enums\LeadImportStatus;
use App\Models\LeadImport;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadImport>
 */
class LeadImportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'user_id' => User::factory()->officeManager(),
            'original_filename' => 'leads.csv',
            'stored_path' => 'lead-imports/leads.csv',
            'delimiter' => ',',
            'status' => LeadImportStatus::Pending,
            'duplicate_mode' => LeadImportDuplicateMode::Skip,
            'assignment_mode' => LeadImportAssignmentMode::Column,
            'notify_agents' => false,
            'enroll_action_plans' => false,
            'mapping' => [
                'First Name' => 'first_name',
                'Last Name' => 'last_name',
                'Email' => 'email',
            ],
            'options' => [
                'headers' => ['First Name', 'Last Name', 'Email'],
            ],
            'total_rows' => 0,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (): array => [
            'status' => LeadImportStatus::Draft,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => LeadImportStatus::Completed,
            'completed_at' => now(),
        ]);
    }
}
