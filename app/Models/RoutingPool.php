<?php

namespace App\Models;

use Database\Factories\RoutingPoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['intake_endpoint_id', 'assignment_cursor'])]
class RoutingPool extends Model
{
    /** @use HasFactory<RoutingPoolFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'assignment_cursor' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'assignment_cursor' => 'integer',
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
     * @return BelongsToMany<User, $this>
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withTimestamps();
    }
}
