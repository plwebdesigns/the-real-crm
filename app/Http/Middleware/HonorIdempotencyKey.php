<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\PersonalAccessToken;
use App\Models\Task;
use App\Models\User;
use App\Support\Api\ApiContext;
use App\Support\Api\ApiRecords;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replays a POST for the same token, path, and key when the body and query string match.
 * Another token owned by the same user does not see the stored response.
 * Ability failures and rate limits are not stored. The middleware is registered
 * after the ability check, so a token without that ability never replays a write.
 */
class HonorIdempotencyKey
{
    public function __construct(private ApiRecords $records) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }

        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '') {
            return $next($request);
        }

        if (strlen($key) > 255) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => 'The idempotency key may not be greater than 255 characters.',
            ]);
        }

        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $user instanceof User || ! $token instanceof PersonalAccessToken) {
            return $next($request);
        }

        $path = $request->path();
        $hash = hash('sha256', $request->getContent().'|'.(string) $request->getQueryString());
        $existing = $this->findFresh((int) $token->getKey(), $path, $key);

        if ($existing instanceof IdempotencyKey) {
            return $this->replay($request, $existing, $hash);
        }

        try {
            $row = IdempotencyKey::query()->create([
                'user_id' => $user->id,
                'personal_access_token_id' => $token->getKey(),
                'idempotency_key' => $key,
                'path' => $path,
                'request_hash' => $hash,
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->findFresh((int) $token->getKey(), $path, $key);

            if ($existing instanceof IdempotencyKey) {
                return $this->replay($request, $existing, $hash);
            }

            return response()->json([
                'message' => 'This idempotency key is already in progress.',
            ], 409);
        }

        $response = $next($request);

        if ($this->shouldStore($response)) {
            $row->forceFill([
                'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
            ])->save();
        } else {
            $row->delete();
        }

        return $response;
    }

    private function findFresh(int $tokenId, string $path, string $key): ?IdempotencyKey
    {
        $row = IdempotencyKey::query()
            ->where('personal_access_token_id', $tokenId)
            ->where('path', $path)
            ->where('idempotency_key', $key)
            ->first();

        if (! $row instanceof IdempotencyKey) {
            return null;
        }

        if ($row->created_at !== null && $row->created_at->lt(now()->subDay())) {
            $row->delete();

            return null;
        }

        return $row;
    }

    private function replay(Request $request, IdempotencyKey $row, string $hash): Response
    {
        if (! hash_equals($row->request_hash, $hash)) {
            return response()->json([
                'message' => 'This idempotency key was already used with a different request.',
            ], 409);
        }

        if ($row->response_status === null || $row->response_body === null) {
            return response()->json([
                'message' => 'This idempotency key is already in progress.',
            ], 409);
        }

        if (! $this->callerCanStillView($request, $row)) {
            return response()->json([
                'message' => 'Not found.',
            ], 404);
        }

        return response($row->response_body, $row->response_status)
            ->header('Content-Type', 'application/json');
    }

    /**
     * A stored 201 is a snapshot. If the caller can no longer open that record, replay is a 404.
     */
    private function callerCanStillView(Request $request, IdempotencyKey $row): bool
    {
        $payload = json_decode((string) $row->response_body, true);
        $id = is_array($payload) ? ($payload['data']['id'] ?? null) : null;

        if (! is_numeric($id)) {
            return true;
        }

        $context = ApiContext::from($request);
        $context->user->load('location');
        $recordId = (int) $id;
        $path = $row->path;

        if ($path === 'api/v1/leads' || preg_match('#^api/v1/leads/\d+/restore$#', $path) === 1) {
            $lead = Lead::query()->withTrashed()->find($recordId);

            return $lead instanceof Lead && $this->records->leadIsVisible($context, $lead);
        }

        if (preg_match('#^api/v1/(leads/\d+/tasks|tasks/\d+/(complete|reopen))$#', $path) === 1) {
            $task = Task::query()->find($recordId);

            return $task instanceof Task && $this->records->taskIsVisible($context, $task);
        }

        if (preg_match('#^api/v1/leads/\d+/activities$#', $path) === 1) {
            $activity = LeadActivity::query()->find($recordId);

            return $activity instanceof LeadActivity && $this->records->activityIsVisible($context, $activity);
        }

        return true;
    }

    private function shouldStore(Response $response): bool
    {
        $status = $response->getStatusCode();

        if ($status >= 500 || in_array($status, [401, 403, 429], true)) {
            return false;
        }

        return true;
    }
}
