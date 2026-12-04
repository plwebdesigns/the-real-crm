<?php

namespace Database\Factories;

use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SaleDocumentChecklistItem>
 */
class SaleDocumentChecklistItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'sale_status_id' => SaleStatus::factory(),
            'name' => Str::title($name),
            'slug' => Str::slug($name),
            'is_required' => false,
            'sort_order' => 0,
        ];
    }

    public function required(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_required' => true,
        ]);
    }
}
