<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Http\Controllers\Api\V1\Concerns\InteractsWithApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreActivityRequest;
use App\Http\Requests\Api\V1\UpdateActivityRequest;
use App\Http\Resources\V1\ActivityResource;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Support\Api\ApiRecords;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Activities')]
class ActivityController extends Controller
{
    use InteractsWithApi;

    public function __construct(private ApiRecords $records) {}

    /**
     * List activities for one lead, newest first.
     */
    public function index(Request $request, int $lead): JsonResponse
    {
        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $model = $this->visibleLead($request, $lead);
        $query = LeadActivity::query()
            ->whereBelongsTo($model)
            ->with('user')
            ->orderByDesc('happened_at')
            ->orderByDesc('id');

        return $this->page($request, $query, ActivityResource::class);
    }

    /**
     * Log an activity. This does not send email.
     *
     * Direction defaults to out for a call, email, or text, and stays empty for a note or meeting.
     */
    #[HeaderParameter('Idempotency-Key', description: 'Optional key. The same user, path, body, and query replay the stored response for 24 hours.', type: 'string', required: false)]
    public function store(StoreActivityRequest $request, int $lead): JsonResponse
    {
        $model = $this->writableLead($request, $lead);
        $user = $this->context($request)->user;
        $type = LeadActivityType::from($request->string('type')->toString());

        $activity = $model->activities()->create([
            'user_id' => $user->id,
            'type' => $type,
            'body' => $request->validated('body'),
            'happened_at' => $request->input('happened_at') ?? now(),
            'direction' => $this->direction($request, $type),
            'meta' => $this->meta($request),
        ]);

        return ActivityResource::make($activity->load('user'))->response()->setStatusCode(201);
    }

    /**
     * Show one activity.
     */
    public function show(Request $request, int $activity): JsonResponse
    {
        $model = $this->visibleActivity($request, $activity);

        return ActivityResource::make($model->load('user'))->response();
    }

    /**
     * Update an activity. The author stays the original user.
     */
    public function update(UpdateActivityRequest $request, int $activity): JsonResponse
    {
        $model = $this->writableActivity($request, $activity);
        $attributes = $request->safe()->only(['type', 'body', 'happened_at', 'direction']);

        if ($request->exists('meta')) {
            $attributes['meta'] = $this->meta($request);
        }

        $model->fill($attributes);
        $model->save();

        return ActivityResource::make($model->load('user'))->response();
    }

    /**
     * Delete an activity.
     */
    public function destroy(Request $request, int $activity): JsonResponse
    {
        $model = $this->visibleActivity($request, $activity);

        if (! $request->user()?->can('delete', $model)) {
            abort(403);
        }

        $model->delete();

        return response()->json(null, 204);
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

    private function visibleActivity(Request $request, int $activity): LeadActivity
    {
        $context = $this->context($request);
        $model = $this->records->activity($context, $activity);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        return $model;
    }

    private function writableActivity(Request $request, int $activity): LeadActivity
    {
        $model = $this->visibleActivity($request, $activity);

        if (! $request->user()?->can('update', $model)) {
            abort(403);
        }

        return $model;
    }

    private function direction(StoreActivityRequest $request, LeadActivityType $type): ?string
    {
        if ($request->exists('direction')) {
            $direction = $request->validated('direction');

            return is_string($direction) ? $direction : null;
        }

        return match ($type) {
            LeadActivityType::Call, LeadActivityType::Email, LeadActivityType::Text => LeadActivityDirection::Out->value,
            LeadActivityType::Meeting, LeadActivityType::Note => null,
        };
    }

    /**
     * @return array<string, string>|null
     */
    private function meta(Request $request): ?array
    {
        if (! $request->exists('meta')) {
            return null;
        }

        $meta = $request->input('meta');
        $safe = [];

        if (is_array($meta)) {
            foreach (['subject', 'status'] as $key) {
                if (isset($meta[$key]) && is_scalar($meta[$key]) && trim((string) $meta[$key]) !== '') {
                    $safe[$key] = trim((string) $meta[$key]);
                }
            }
        }

        return $safe === [] ? null : $safe;
    }
}
