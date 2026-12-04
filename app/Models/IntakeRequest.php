<?php

namespace App\Models;

use Database\Factories\IntakeRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'intake_endpoint_id',
    'external_id',
    'payload',
    'lead_id',
    'duplicate',
    'processed_at',
])]
class IntakeRequest extends Model
{
    /** @use HasFactory<IntakeRequestFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'duplicate' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'duplicate' => 'boolean',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IntakeEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(IntakeEndpoint::class, 'intake_endpoint_id');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
