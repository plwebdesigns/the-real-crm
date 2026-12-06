<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\InteractsWithApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexCatalogRequest;
use App\Http\Resources\V1\LocationResource;
use App\Http\Resources\V1\NamedLookupResource;
use App\Http\Resources\V1\UserResource;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\SaleStatus;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

#[Group('Lookups')]
class LookupController extends Controller
{
    use InteractsWithApi;

    /**
     * Firm-wide lead statuses. Any token with lookups:read can read them.
     */
    public function leadStatuses(IndexCatalogRequest $request): JsonResponse
    {
        return $this->page($request, $this->lookup(LeadStatus::query(), $request), NamedLookupResource::class);
    }

    /**
     * Firm-wide lead sources.
     */
    public function leadSources(IndexCatalogRequest $request): JsonResponse
    {
        return $this->page($request, $this->lookup(LeadSource::query(), $request), NamedLookupResource::class);
    }

    /**
     * Firm-wide sale statuses.
     */
    public function saleStatuses(IndexCatalogRequest $request): JsonResponse
    {
        return $this->page($request, $this->lookup(SaleStatus::query(), $request), NamedLookupResource::class);
    }

    /**
     * People the token can see, excluding deactivated users.
     */
    public function agents(IndexCatalogRequest $request): JsonResponse
    {
        $context = $this->context($request);
        $query = User::query()->visibleTo($context->user)->whereNull('deactivated_at');

        if ($context->pinnedLocationId !== null) {
            $query->where('location_id', $context->pinnedLocationId);
        }

        if ($context->user->seesAllOffices() && $request->filled('location_id')) {
            $query->where('location_id', $request->integer('location_id'));
        }

        if ($request->filled('q')) {
            $like = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';
            $query->where(function (Builder $query) use ($like, $context): void {
                $query->where('name', 'like', $like);

                if ($context->user->can('viewAny', User::class)) {
                    $query->orWhere('email', 'like', $like);
                }
            });
        }

        $sort = $request->string('sort', 'name')->toString();
        $direction = $request->string('direction', 'asc')->toString() === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('id');

        return $this->page($request, $query, UserResource::class);
    }

    /**
     * Offices the token can see. An agent or office manager sees their own office.
     */
    public function locations(IndexCatalogRequest $request): JsonResponse
    {
        $context = $this->context($request);
        $query = Location::query();

        if (! $context->user->seesAllOffices()) {
            $query->whereKey($context->user->location_id ?? 0);
        }

        if ($context->pinnedLocationId !== null) {
            $query->whereKey($context->pinnedLocationId);
        }

        if ($request->filled('q')) {
            $like = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';
            $query->where('name', 'like', $like);
        }

        $sort = $request->string('sort', 'name')->toString();
        if (! in_array($sort, ['name', 'id'], true)) {
            $sort = 'name';
        }

        $direction = $request->string('direction', 'asc')->toString() === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('id');

        return $this->page($request, $query, LocationResource::class);
    }

    /**
     * @param  Builder<LeadStatus>|Builder<LeadSource>|Builder<SaleStatus>  $query
     * @return Builder<LeadStatus>|Builder<LeadSource>|Builder<SaleStatus>
     */
    private function lookup(Builder $query, IndexCatalogRequest $request): Builder
    {
        if ($request->filled('q')) {
            $like = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';
            $query->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)->orWhere('slug', 'like', $like);
            });
        }

        $sort = $request->string('sort', 'name')->toString();
        $direction = $request->string('direction', 'asc')->toString() === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction)->orderBy('id');

        return $query;
    }
}
