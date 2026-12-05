<?php

namespace Database\Factories;

use App\Enums\MilestoneAnchor;
use App\Models\MilestoneTemplate;
use App\Models\MilestoneTemplateStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MilestoneTemplateStep>
 */
class MilestoneTemplateStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'milestone_template_id' => MilestoneTemplate::factory(),
            'name' => 'Inspection',
            'slug' => 'inspection',
            'sort_order' => 1,
            'anchor' => MilestoneAnchor::Contract,
            'offset_days' => 10,
            'is_required' => true,
        ];
    }
}
