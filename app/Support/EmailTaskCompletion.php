<?php

namespace App\Support;

use App\Enums\TaskType;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Marks open action-plan email tasks finished when an agent says the
 * message they just sent is that follow-up.
 *
 * Completion does not write a second activity. The outbound email is
 * the record of the work. A reply from the lead does not complete
 * these tasks, because the task is the agent's email.
 */
final class EmailTaskCompletion
{
    /**
     * @return array<int, string>
     */
    public function optionsFor(Lead $lead): array
    {
        return $this->openPlanEmailTasks($lead)
            ->mapWithKeys(fn (Task $task): array => [$task->id => $this->label($task)])
            ->all();
    }

    /**
     * @param  array<int, mixed>  $taskIds
     */
    public function complete(Lead $lead, User $actor, array $taskIds): int
    {
        $ids = collect($taskIds)
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return 0;
        }

        $completed = 0;

        $this->openPlanEmailTasks($lead)
            ->whereIn('id', $ids->all())
            ->each(function (Task $task) use ($actor, &$completed): void {
                if (! $actor->can('update', $task)) {
                    return;
                }

                $task->completed_at = now();
                $task->save();
                $completed++;
            });

        return $completed;
    }

    /**
     * @return Collection<int, Task>
     */
    private function openPlanEmailTasks(Lead $lead): Collection
    {
        return Task::query()
            ->whereBelongsTo($lead)
            ->open()
            ->where('type', TaskType::Email)
            ->whereNotNull('action_plan_enrollment_id')
            ->with('actionPlanEnrollment.plan')
            ->orderBy('due_at')
            ->orderBy('id')
            ->get();
    }

    private function label(Task $task): string
    {
        $plan = $task->actionPlanEnrollment?->plan?->name ?? 'Email task';
        $due = $task->due_at?->timezone((string) config('app.timezone'))->format('M j, g:i A');
        $note = Str::limit(trim((string) $task->notes), 80);

        $label = $plan;

        if ($due !== null) {
            $label .= ' · due '.$due;
        }

        if ($note !== '') {
            $label .= ' — '.$note;
        }

        return $label;
    }
}
