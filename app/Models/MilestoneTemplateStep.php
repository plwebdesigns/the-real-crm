<?php

namespace App\Models;

use App\Enums\MilestoneAnchor;
use Database\Factories\MilestoneTemplateStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable([
    'milestone_template_id',
    'name',
    'slug',
    'sort_order',
    'anchor',
    'offset_days',
    'is_required',
])]
class MilestoneTemplateStep extends Model
{
    /** @use HasFactory<MilestoneTemplateStepFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sort_order' => 0,
        'is_required' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'anchor' => MilestoneAnchor::class,
            'sort_order' => 'integer',
            'offset_days' => 'integer',
            'is_required' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MilestoneTemplateStep $step): void {
            if (filled($step->slug)) {
                return;
            }

            $step->slug = $step->uniqueSlug(Str::slug((string) $step->name, '_'));
        });
    }

    /**
     * @return BelongsTo<MilestoneTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(MilestoneTemplate::class, 'milestone_template_id');
    }

    private function uniqueSlug(string $base): string
    {
        $base = $base !== '' ? $base : 'step';
        $slug = $base;
        $suffix = 2;

        if ($this->milestone_template_id === null) {
            return $slug;
        }

        while (static::query()
            ->where('milestone_template_id', $this->milestone_template_id)
            ->where('slug', $slug)
            ->exists()) {
            $slug = $base.'_'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
