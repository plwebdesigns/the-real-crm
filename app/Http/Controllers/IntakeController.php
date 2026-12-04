<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreIntakeLeadRequest;
use App\Jobs\ProcessIntakeLead;
use App\Models\IntakeEndpoint;
use App\Models\IntakeRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class IntakeController extends Controller
{
    public function __invoke(StoreIntakeLeadRequest $request, IntakeEndpoint $endpoint): JsonResponse
    {
        $intakeRequest = DB::transaction(function () use ($request, $endpoint): IntakeRequest {
            $intakeRequest = $this->storeRequest($endpoint, $request->validated());

            if ($intakeRequest->processed_at === null) {
                ProcessIntakeLead::dispatch($intakeRequest)->afterCommit();
            }

            return $intakeRequest;
        });

        $intakeRequest->refresh();

        return response()->json([
            'lead_id' => $intakeRequest->lead_id,
            'duplicate' => $intakeRequest->duplicate,
        ], 202);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeRequest(IntakeEndpoint $endpoint, array $payload): IntakeRequest
    {
        $externalId = $payload['external_id'] ?? null;

        if (! is_string($externalId) || $externalId === '') {
            return $endpoint->requests()->create([
                'external_id' => null,
                'payload' => $payload,
            ]);
        }

        $existing = $endpoint->requests()->where('external_id', $externalId)->first();

        if ($existing instanceof IntakeRequest) {
            return $existing;
        }

        try {
            return $endpoint->requests()->create([
                'external_id' => $externalId,
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $endpoint->requests()->where('external_id', $externalId)->firstOrFail();
        }
    }
}
