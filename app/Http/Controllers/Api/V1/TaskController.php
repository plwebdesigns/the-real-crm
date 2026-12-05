<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\InteractsWithApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexTasksRequest;
use App\Http\Requests\Api\V1\StoreTaskRequest;
use App\Http\Requests\Api\V1\UpdateTaskRequest;
use App\Http\Resources\V1\TaskResource;
use App\Models\Lead;
use App\Models\Task;
use App\Support\Api\ApiRecords;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Tasks')]
class TaskController extends Controller
{
    use InteractsWithApi;

    public function __construct(private ApiRecords $records) {}

    /**
     * List tasks on leads the token can see.
     */
    public function index(IndexTasksRequest $request): JsonResponse
    {
        $context = $this->context($request);
        $query = $this->records->constrainTasks(Task::query()->with('user'), $context);
        $this->filter($query, $request);
        $this->sort($query, $request);

        return $this->page($request, $query, TaskResource::class);
    }

    /**
     * List tasks for one lead.
     */
    public function indexForLead(IndexTasksRequest $request, int $lead): JsonResponse
    {
        $model = $this->visibleLead($request, $lead);
        $context = $this->context($request);
        $query = Task::query()->whereBelongsTo($model)->with('user');
        $this->filter($query, $request);
        $this->sort($query, $request);

        if ($context->pinnedLocationId !== null && (int) $model->location_id !== $context->pinnedLocationId) {
            abort(404);
        }

        return $this->page($request, $query, TaskResource::class);
    }

    /**
     * Create a task on a lead. Assignee rules on the task model still apply.
     */
    #[HeaderParameter('Idempotency-Key', description: 'Optional key. The same user, path, body, and query replay the stored response for 24 hours.', type: 'string', required: false)]
    public function store(StoreTaskRequest $request, int $lead): JsonResponse
    {
        $model = $this->writableLead($request, $lead);
        $this->assertLeadMatches($request, $model);

        $task = new Task;
        $task->fill([
            'lead_id' => $model->id,
            'sale_id' => $request->validated('sale_id'),
            'user_id' => $request->exists('user_id') ? $request->validated('user_id') : null,
            'type' => $request->validated('type'),
            'due_at' => $request->validated('due_at'),
            'notes' => $request->validated('notes'),
        ]);
        $task->save();

        return TaskResource::make($task->load('user'))->response()->setStatusCode(201);
    }

    /**
     * Show one task.
     */
    public function show(Request $request, int $task): JsonResponse
    {
        $model = $this->visibleTask($request, $task);

        return TaskResource::make($model->load('user'))->response();
    }

    /**
     * Update a task. The model keeps the assignee unless the task still needs one.
     */
    public function update(UpdateTaskRequest $request, int $task): JsonResponse
    {
        $model = $this->writableTask($request, $task);
        $model->fill($request->safe()->only(['sale_id', 'user_id', 'type', 'due_at', 'notes']));
        $model->save();

        return TaskResource::make($model->load('user'))->response();
    }

    /**
     * Delete a task.
     */
    public function destroy(Request $request, int $task): JsonResponse
    {
        $model = $this->visibleTask($request, $task);

        if (! $request->user()?->can('delete', $model)) {
            abort(403);
        }

        $model->delete();

        return response()->json(null, 204);
    }

    /**
     * Mark a task complete. Reuses Task::complete().
     */
    #[HeaderParameter('Idempotency-Key', description: 'Optional key. The same user, path, body, and query replay the stored response for 24 hours.', type: 'string', required: false)]
    public function complete(Request $request, int $task): JsonResponse
    {
        $model = $this->writableTask($request, $task);
        $user = $this->context($request)->user;
        $model->complete($user);

        return TaskResource::make($model->fresh()?->load('user') ?? $model->load('user'))->response();
    }

    /**
     * Reopen a completed task. Reuses Task::reopen().
     */
    #[HeaderParameter('Idempotency-Key', description: 'Optional key. The same user, path, body, and query replay the stored response for 24 hours.', type: 'string', required: false)]
    public function reopen(Request $request, int $task): JsonResponse
    {
        $model = $this->writableTask($request, $task);
        $model->reopen();

        return TaskResource::make($model->fresh()?->load('user') ?? $model->load('user'))->response();
    }

    /**
     * @param  Builder<Task>  $query
     */
    private function filter(Builder $query, IndexTasksRequest $request): void
    {
        if ($request->has('open')) {
            if ($request->boolean('open')) {
                $query->open();
            } else {
                $query->completed();
            }
        }

        if ($request->filled('due_before')) {
            $query->where('due_at', '<=', $request->date('due_before'));
        }

        if ($request->filled('assignee_id')) {
            $query->where('user_id', $request->integer('assignee_id'));
        }
    }

    /**
     * @param  Builder<Task>  $query
     */
    private function sort(Builder $query, IndexTasksRequest $request): void
    {
        $sort = $request->string('sort', 'created_at')->toString();
        $direction = $request->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
        $query->orderBy($query->qualifyColumn($sort), $direction)
            ->orderBy($query->qualifyColumn('id'), $direction);
    }

    private function visibleLead(Request $request, int $lead): Lead
    {
        $context = $this->context($request);
        $model = $this->records->lead($context, $lead);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        return $model;
    }

    private function writableLead(Request $request, int $lead): Lead
    {
        $model = $this->visibleLead($request, $lead);

        if (! $request->user()?->can('update', $model)) {
            abort(403);
        }

        return $model;
    }

    private function visibleTask(Request $request, int $task): Task
    {
        $context = $this->context($request);
        $model = $this->records->task($context, $task);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        return $model;
    }

    private function writableTask(Request $request, int $task): Task
    {
        $model = $this->visibleTask($request, $task);

        if (! $request->user()?->can('update', $model)) {
            abort(403);
        }

        return $model;
    }

    private function assertLeadMatches(StoreTaskRequest $request, Lead $lead): void
    {
        if ($request->exists('lead_id') && $request->integer('lead_id') !== (int) $lead->id) {
            throw ValidationException::withMessages([
                'lead_id' => 'The lead id does not match the URL.',
            ]);
        }
    }
}
