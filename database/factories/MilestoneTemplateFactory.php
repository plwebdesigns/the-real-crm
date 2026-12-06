<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Support\DefaultMilestoneSteps;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MilestoneTemplate>
 */
class MilestoneTemplateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'name' => 'Contract to close',
            'is_default' => false,
            'sale_type' => null,
        ];
    }

    public function default(): static
    {
        return $this->state(fn (): array => [
            'is_default' => true,
        ]);
    }

    public function withDefaultSteps(): static
    {
        return $this->afterCreating(function (MilestoneTemplate $template): void {
            foreach (DefaultMilestoneSteps::definitions() as $step) {
                $template->steps()->create($step);
            }
        });
    }
}
