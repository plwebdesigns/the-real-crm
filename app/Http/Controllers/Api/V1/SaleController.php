<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\InteractsWithApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexSalesRequest;
use App\Http\Resources\V1\SaleResource;
use App\Models\Sale;
use App\Support\Api\ApiRecords;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Sales')]
class SaleController extends Controller
{
    use InteractsWithApi;

    public function __construct(private ApiRecords $records) {}

    /**
     * List sales the token can see. Sales are read-only.
     */
    public function index(IndexSalesRequest $request): JsonResponse
    {
        $context = $this->context($request);
        $query = $this->records->constrainSales(Sale::query(), $context);
        $this->filter($query, $request, $context->user->seesAllOffices());
        $this->sort($query, $request);
        $query->with(['status', 'location', 'agents']);

        return $this->page($request, $query, SaleResource::class);
    }

    /**
     * Show one sale.
     */
    public function show(Request $request, int $sale): JsonResponse
    {
        $context = $this->context($request);
        $model = $this->records->sale($context, $sale);

        if (! $context->user->can('view', $model)) {
            abort(404);
        }

        return SaleResource::make($model->load(['status', 'location', 'agents']))->response();
    }

    /**
     * @param  Builder<Sale>  $query
     */
    private function filter(Builder $query, IndexSalesRequest $request, bool $seesAllOffices): void
    {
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

        if ($request->has('closed')) {
            $query->whereHas('status', function (Builder $statusQuery) use ($request): void {
                if ($request->boolean('closed')) {
                    $statusQuery->where('slug', 'closed');
                } else {
                    $statusQuery->where('slug', '!=', 'closed');
                }
            });
        }

        if ($request->filled('expected_close_before')) {
            $query->whereDate('expected_close_at', '<=', $request->date('expected_close_before'));
        }

        if ($seesAllOffices && $request->filled('location_id')) {
            $query->where($query->qualifyColumn('location_id'), $request->integer('location_id'));
        }
    }

    /**
     * @param  Builder<Sale>  $query
     */
    private function sort(Builder $query, IndexSalesRequest $request): void
    {
        $sort = $request->string('sort', 'created_at')->toString();
        $direction = $request->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
        $query->orderBy($query->qualifyColumn($sort), $direction)
            ->orderBy($query->qualifyColumn('id'), $direction);
    }
}
