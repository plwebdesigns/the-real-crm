<?php

namespace Database\Factories;

use App\Enums\MilestoneAnchor;
use App\Enums\MilestoneStatus;
use App\Models\Sale;
use App\Models\SaleMilestone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SaleMilestone>
 */
class SaleMilestoneFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sale_id' => Sale::factory()->withoutAgents(),
            'name' => 'Inspection',
            'slug' => 'inspection',
            'sort_order' => 1,
            'anchor' => MilestoneAnchor::Contract,
            'offset_days' => 10,
            'is_required' => true,
            'due_on' => now()->toDateString(),
            'due_date_overridden' => false,
            'status' => MilestoneStatus::Open,
            'completed_at' => null,
            'completed_by' => null,
            'notes' => null,
        ];
    }
}
