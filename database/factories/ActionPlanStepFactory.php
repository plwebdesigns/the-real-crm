<?php

namespace Database\Factories;

use App\Enums\TaskType;
use App\Models\ActionPlan;
use App\Models\ActionPlanStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActionPlanStep>
 */
class ActionPlanStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'action_plan_id' => ActionPlan::factory(),
            'position' => 1,
            'task_type' => TaskType::Call,
            'offset_minutes' => 0,
            'note_template' => 'Call {first_name} from {source}.',
        ];
    }
}
