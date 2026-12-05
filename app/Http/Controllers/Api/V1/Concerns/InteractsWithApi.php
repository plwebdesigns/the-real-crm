<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Http\Resources\V1\ApiPage;
use App\Support\Api\ApiContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\ValidationException;

trait InteractsWithApi
{
    protected function context(Request $request): ApiContext
    {
        return ApiContext::from($request);
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  class-string<JsonResource>  $resource
     */
    protected function page(Request $request, Builder $query, string $resource): JsonResponse
    {
        $paginator = $query
            ->paginate($request->integer('per_page', 25))
            ->withQueryString();

        return ApiPage::respond($paginator, $resource);
    }

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    protected function includes(Request $request, array $allowed, array $defaults): array
    {
        if (! $request->exists('include')) {
            return $defaults;
        }

        $asked = array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) $request->query('include')),
        ), fn (string $value): bool => $value !== ''));

        $unknown = array_diff($asked, $allowed);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'include' => 'The selected include is invalid.',
            ]);
        }

        return $asked;
    }
}
