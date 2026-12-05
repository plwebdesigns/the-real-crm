<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\IntakeEndpointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

#[Fillable(['name', 'location_id', 'lead_source_id'])]
#[Hidden(['secret_hash', 'signing_key'])]
class IntakeEndpoint extends Model
{
    /** @use HasFactory<IntakeEndpointFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signing_key' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (IntakeEndpoint $endpoint): void {
            if (blank($endpoint->public_id)) {
                $endpoint->public_id = (string) Str::uuid();
            }

            if (blank($endpoint->secret_hash) || blank($endpoint->signing_key)) {
                throw new LogicException('An intake endpoint requires a secret.');
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public static function generateSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public function issueSecret(string $secret): void
    {
        $this->forceFill([
            'secret_hash' => self::hashSecret($secret),
            'signing_key' => $secret,
        ]);
    }

    public function rotateSecret(): string
    {
        $secret = self::generateSecret();
        $this->issueSecret($secret);
        $this->save();

        return $secret;
    }

    public function matchesBearer(string $secret): bool
    {
        $hash = self::hashSecret($secret);

        if (strlen($hash) !== strlen($this->secret_hash)) {
            return false;
        }

        return hash_equals($this->secret_hash, $hash);
    }

    public function matchesSignature(string $body, string $signature): bool
    {
        $expected = hash_hmac('sha256', $body, (string) $this->signing_key);
        $provided = strtolower(trim($signature));

        if (strlen($provided) !== strlen($expected)) {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    public function authorizes(Request $request): bool
    {
        $bearer = $request->bearerToken();
        $bearerPresent = is_string($bearer) && $bearer !== '';
        $signature = $request->headers->get('X-Intake-Signature');
        $signaturePresent = is_string($signature) && trim($signature) !== '';

        if (! $bearerPresent && ! $signaturePresent) {
            return false;
        }

        if ($bearerPresent && ! $this->matchesBearer($bearer)) {
            return false;
        }

        if ($signaturePresent && ! $this->matchesSignature($request->getContent(), $signature)) {
            return false;
        }

        return true;
    }

    public function intakeUrl(): string
    {
        return route('intake.store', $this);
    }

    /**
     * Replace the pool with agents from this office, and pause the ones chosen.
     *
     * @param  array<mixed>  $agentIds
     * @param  array<mixed>  $pausedAgentIds
     */
    public function syncRoutingPool(array $agentIds, array $pausedAgentIds): void
    {
        $agentIds = $this->normalizeIds($agentIds);
        $allowed = User::query()
            ->atLocation($this->location_id)
            ->where('role', UserRole::Agent)
            ->whereIn('id', $agentIds)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (count($allowed) !== count($agentIds)) {
            throw ValidationException::withMessages([
                'agent_ids' => 'Choose agents from this office.',
            ]);
        }

        $pausedAgentIds = array_values(array_intersect($this->normalizeIds($pausedAgentIds), $allowed));

        $pool = $this->routingPool()->firstOrCreate([]);
        $pool->agents()->sync($allowed);

        if ($allowed !== []) {
            User::query()->whereIn('id', $allowed)->update([
                'routing_paused' => false,
            ]);
        }

        if ($pausedAgentIds !== []) {
            User::query()->whereIn('id', $pausedAgentIds)->update([
                'routing_paused' => true,
            ]);
        }
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return HasOne<RoutingPool, $this>
     */
    public function routingPool(): HasOne
    {
        return $this->hasOne(RoutingPool::class);
    }

    /**
     * @return HasMany<IntakeRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(IntakeRequest::class);
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * @param  Builder<IntakeEndpoint>  $query
     * @return Builder<IntakeEndpoint>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllOffices()) {
            return $query;
        }

        return $query->where('location_id', $user->location_id);
    }

    /**
     * @param  Builder<IntakeEndpoint>  $query
     * @return Builder<IntakeEndpoint>
     */
    #[Scope]
    protected function inLocation(Builder $query, ?int $locationId): Builder
    {
        if ($locationId === null) {
            return $query;
        }

        return $query->where($query->qualifyColumn('location_id'), $locationId);
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $normalized[] = (int) $id;
            }
        }

        return array_values(array_unique($normalized));
    }
}
