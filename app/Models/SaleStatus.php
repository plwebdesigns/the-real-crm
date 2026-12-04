<?php

namespace App\Models;

use Database\Factories\SaleStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'slug'])]
class SaleStatus extends Model
{
    /** @use HasFactory<SaleStatusFactory> */
    use HasFactory;

    /**
     * @return HasMany<Sale, $this>
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /**
     * @return HasMany<SaleDocumentChecklistItem, $this>
     */
    public function checklistItems(): HasMany
    {
        return $this->hasMany(SaleDocumentChecklistItem::class)
            ->orderBy('sort_order')
            ->orderBy('name');
    }
}
