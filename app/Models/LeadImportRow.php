<?php

namespace App\Models;

use App\Enums\LeadImportRowOutcome;
use Database\Factories\LeadImportRowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'lead_import_id',
    'row_number',
    'outcome',
    'reason',
    'warnings',
    'lead_id',
    'was_trashed',
    'external_id',
    'snapshot',
    'undo_note',
])]
class LeadImportRow extends Model
{
    /** @use HasFactory<LeadImportRowFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'was_trashed' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outcome' => LeadImportRowOutcome::class,
            'warnings' => 'array',
            'was_trashed' => 'boolean',
            'snapshot' => 'array',
        ];
    }

    /**
     * @return BelongsTo<LeadImport, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(LeadImport::class, 'lead_import_id');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }
}
