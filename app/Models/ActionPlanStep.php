<?php

namespace App\Models;

use App\Enums\TaskType;
use Database\Factories\ActionPlanStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'action_plan_id',
    'position',
    'task_type',
    'offset_minutes',
    'note_template',
])]
class ActionPlanStep extends Model
{
    /** @use HasFactory<ActionPlanStepFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'task_type' => TaskType::class,
            'offset_minutes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ActionPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(ActionPlan::class, 'action_plan_id');
    }
}
