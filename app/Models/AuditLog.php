<?php

namespace App\Models;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory, Prunable;

    public const UPDATED_AT = null;

    /**
     * Set by pruning() so the retention job can delete a row.
     */
    public bool $allowPrune = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'occurred_at',
        'event',
        'channel',
        'actor_user_id',
        'actor_name',
        'actor_role',
        'actor_label',
        'location_id',
        'subject_type',
        'subject_id',
        'subject_label',
        'token_id',
        'token_name',
        'batch_id',
        'changes',
        'metadata',
        'ip_address',
        'user_agent',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'event' => AuditEvent::class,
            'channel' => AuditChannel::class,
            'changes' => 'array',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Audit logs cannot be updated.');
        });

        static::deleting(function (AuditLog $log): void {
            if (! $log->allowPrune) {
                throw new RuntimeException('Audit logs cannot be deleted.');
            }
        });
    }

    protected function pruning(): void
    {
        $this->allowPrune = true;
    }

    /**
     * @return Builder<AuditLog>
     */
    public function prunable(): Builder
    {
        $months = max(1, (int) config('audit.retention_months'));

        return static::query()->where('occurred_at', '<', now()->subMonths($months));
    }

    /**
     * @param  Builder<AuditLog>  $query
     * @return Builder<AuditLog>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllOffices()) {
            return $query;
        }

        if ($user->canAdminister() && $user->location_id !== null) {
            return $query->where('location_id', $user->location_id);
        }

        return $query->whereRaw('0 = 1');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function actorDisplay(): string
    {
        if (filled($this->actor_label) && $this->actor_user_id === null) {
            return (string) $this->actor_label;
        }

        $name = $this->actor_name ?: 'Unknown';

        if (filled($this->actor_role)) {
            return $name.' ('.str_replace('_', ' ', (string) $this->actor_role).')';
        }

        return $name;
    }
}
