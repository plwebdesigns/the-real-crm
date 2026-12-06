<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\InteractsWithApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexLeadsRequest;
use App\Http\Requests\Api\V1\StoreLeadRequest;
use App\Http\Requests\Api\V1\UpdateLeadRequest;
use App\Http\Resources\V1\LeadResource;
use App\Models\Lead;
use App\Support\Api\ApiRecords;
use App\Support\Api\LeadWriter;
use App\Support\Api\LeadWriteResult;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Leads')]
class LeadController extends Controller
{
    use InteractsWithApi;

    /**
     * @var list<string>
     */
    private array $includeAllowlist = ['agents', 'status', 'source', 'office', 'activities', 'tasks', 'sale'];

    public function __construct(
        private ApiRecords $records,
        private LeadWriter $writer,
    ) {}

    /**
     * List leads the token can see.
     */
    public function index(IndexLeadsRequest $request): JsonResponse
    {
        $context = $this->context($request);
        $query = $this->records->constrainLeads(Lead::query(), $context);
        $this->filterLeads($query, $request, $context->user->seesAllOffices(), $context->user->canAdminister());
        $this->sortLeads($query, $request);
        $this->loadLeadRelations($query, $request);

        return $this->page($request, $query, LeadResource::class);
    }

    /**
     * Create a lead. Matching action plans enroll the same way the lead form does.
     */
    #[HeaderParameter('Idempotency-Key', description: 'Optional key. The same user, path, body, and query replay the stored response for 24 hours.', type: 'string', required: false)]
    public function store(StoreLeadRequest $request): JsonResponse
    {
        $result = $this->writer->create(
            $this->context($request),
            $request->leadAttributes(),
            $request->agentIds(),
            $request->onDuplicate(),
        );

        return $this->leadResponse($result, $request);
    }

    /**
     * Show one lead. Records outside the token's office or assignment are 404.
     */
    public function show(Request $request, int $lead): JsonResponse
    {
        $context = $this->context($request);
        $model = $this->records->lead($context, $lead);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        return LeadResource::make($this->presentLead($model, $request))->response();
    }

    /**
     * Update a lead. The office does not change.
     */
    public function update(UpdateLeadRequest $request, int $lead): JsonResponse
    {
        $context = $this->context($request);
        $model = $this->records->lead($context, $lead);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        $updated = $this->writer->update($context, $model, $request->leadAttributes(), $request->agentIds());

        return LeadResource::make($this->presentLead($updated, $request))->response();
    }

    /**
     * Soft-delete a lead. Agents receive 403. Other offices receive 404.
     */
    public function destroy(Request $request, int $lead): JsonResponse
    {
        $context = $this->context($request);
        $model = $this->records->lead($context, $lead);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        if (! $context->user->can('delete', $model)) {
            abort(403);
        }

        $model->delete();

        return LeadResource::make($this->presentLead($model, $request))->response();
    }

    /**
     * Restore a trashed lead.
     */
    #[HeaderParameter('Idempotency-Key', description: 'Optional key. The same user, path, body, and query replay the stored response for 24 hours.', type: 'string', required: false)]
    public function restore(Request $request, int $lead): JsonResponse
    {
        $context = $this->context($request);
        $model = $this->records->lead($context, $lead);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        if (! $context->user->can('restore', $model)) {
            abort(403);
        }

        $model->restore();

        return LeadResource::make($this->presentLead($model->fresh() ?? $model, $request))->response();
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function filterLeads(Builder $query, IndexLeadsRequest $request, bool $seesAllOffices, bool $canAdminister): void
    {
        if ($request->boolean('trashed') && $canAdminister) {
            $query->withTrashed();
        }

        if ($request->filled('status')) {
            $status = $request->string('status')->toString();
            $query->whereHas('status', function (Builder $statusQuery) use ($status): void {
                if (ctype_digit($status)) {
                    $statusQuery->whereKey((int) $status);
                } else {
                    $statusQuery->where('slug', $status);
                }
            });
        }

        if ($request->filled('status_id')) {
            $query->where('lead_status_id', $request->integer('status_id'));
        }

        if ($request->filled('source_id')) {
            $query->where('lead_source_id', $request->integer('source_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type')->toString());
        }

        if ($seesAllOffices && $request->filled('location_id')) {
            $query->where($query->qualifyColumn('location_id'), $request->integer('location_id'));
        }

        if ($request->filled('agent_id')) {
            $agentId = $request->integer('agent_id');
            $query->whereHas('agents', fn (Builder $agents): Builder => $agents->whereKey($agentId));
        }

        if ($request->filled('updated_after')) {
            $query->where('updated_at', '>=', $request->date('updated_after'));
        }

        if ($request->filled('created_after')) {
            $query->where('created_at', '>=', $request->date('created_after'));
        }

        if ($request->filled('q')) {
            $term = $request->string('q')->toString();
            $like = '%'.addcslashes($term, '%_\\').'%';
            $email = Lead::normalizeEmail($term);
            $phone = Lead::normalizePhone($term);

            $query->where(function (Builder $query) use ($like, $email, $phone): void {
                $query->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);

                if ($email !== null) {
                    $query->orWhere('email_normalized', $email);
                }

                if ($phone !== null) {
                    $query->orWhere('phone_digits', $phone);
                }
            });
        }
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function sortLeads(Builder $query, IndexLeadsRequest $request): void
    {
        $sort = $request->string('sort', 'created_at')->toString();
        $direction = $request->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';

        if ($sort === 'last_touched') {
            $query->orderByLastTouched($direction);
        } else {
            $query->orderBy($query->qualifyColumn($sort), $direction);
        }

        $query->orderBy($query->qualifyColumn('id'), $direction);
    }

    /**
     * @param  Builder<Lead>  $query
     */
    private function loadLeadRelations(Builder $query, Request $request): void
    {
        $with = $this->leadWith($request);

        if ($with !== []) {
            $query->with($with);
        }
    }

    private function presentLead(Lead $lead, Request $request): Lead
    {
        return $lead->load($this->leadWith($request));
    }

    /**
     * @return array<int|string, mixed>
     */
    private function leadWith(Request $request): array
    {
        $includes = $this->includes($request, $this->includeAllowlist, ['agents', 'status', 'source', 'office']);
        $with = [];

        foreach (['agents', 'status', 'source', 'office'] as $relation) {
            if (in_array($relation, $includes, true)) {
                $with[] = $relation;
            }
        }

        if (in_array('activities', $includes, true)) {
            $with['activities'] = function ($activities): void {
                $activities->with('user')
                    ->orderByDesc('happened_at')
                    ->orderByDesc('id')
                    ->limit(20);
            };
        }

        if (in_array('tasks', $includes, true)) {
            $with['tasks'] = function ($tasks): void {
                $tasks->with(['user', 'sale'])->orderByDesc('id')->limit(20);
            };
        }

        if (in_array('sale', $includes, true)) {
            $context = $this->context($request);
            $with['sale'] = function ($sale) use ($context): void {
                $sale->visibleTo($context->user);

                if ($context->pinnedLocationId !== null) {
                    $sale->where('location_id', $context->pinnedLocationId);
                }

                $sale->with(['status', 'location', 'agents']);
            };
        }

        return $with;
    }

    private function leadResponse(LeadWriteResult $result, Request $request): JsonResponse
    {
        if ($result->duplicate && ! $result->visible) {
            return response()->json([
                'message' => 'A lead with this email or phone already exists in this office.',
                'duplicate' => true,
            ], 409);
        }

        if (! $result->lead instanceof Lead) {
            abort(500);
        }

        $resource = LeadResource::make($this->presentLead($result->lead, $request));

        if ($result->duplicate) {
            $resource->additional([
                'message' => 'A lead with this email or phone already exists in this office.',
                'duplicate' => true,
            ]);
        }

        return $resource->response()->setStatusCode($result->status);
    }
}
