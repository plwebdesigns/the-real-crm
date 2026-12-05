<?php

namespace App\Models;

use App\Enums\LeadImportAssignmentMode;
use App\Enums\LeadImportDuplicateMode;
use App\Enums\LeadImportStatus;
use Database\Factories\LeadImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'location_id',
    'user_id',
    'original_filename',
    'stored_path',
    'delimiter',
    'status',
    'duplicate_mode',
    'assignment_mode',
    'notify_agents',
    'enroll_action_plans',
    'default_lead_status_id',
    'default_lead_source_id',
    'mapping',
    'options',
])]
class LeadImport extends Model
{
    public const int CHUNK_SIZE = 200;

    /** @use HasFactory<LeadImportFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'duplicate_mode' => 'skip',
        'assignment_mode' => 'column',
        'notify_agents' => false,
        'enroll_action_plans' => false,
        'assignment_cursor' => 0,
        'total_rows' => 0,
        'next_row' => 1,
        'chunks_processed' => 0,
        'created_count' => 0,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
        'processed_rows' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => LeadImportStatus::class,
            'duplicate_mode' => LeadImportDuplicateMode::class,
            'assignment_mode' => LeadImportAssignmentMode::class,
            'notify_agents' => 'boolean',
            'enroll_action_plans' => 'boolean',
            'mapping' => 'array',
            'options' => 'array',
            'assignment_cursor' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'undone_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<LeadStatus, $this>
     */
    public function defaultStatus(): BelongsTo
    {
        return $this->belongsTo(LeadStatus::class, 'default_lead_status_id');
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function defaultSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'default_lead_source_id');
    }

    /**
     * @return HasMany<LeadImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(LeadImportRow::class);
    }

    public function hasMoreRows(): bool
    {
        return (int) $this->next_row <= (int) $this->total_rows;
    }

    /**
     * @param  Builder<LeadImport>  $query
     * @return Builder<LeadImport>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAgent()) {
            return $query->whereRaw('0 = 1');
        }

        if ($user->seesAllOffices()) {
            return $query;
        }

        return $query->where($query->qualifyColumn('location_id'), $user->location_id);
    }
}
