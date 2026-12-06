<?php

namespace App\Models;

use App\Support\SaleMilestoneScheduler;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class SaleUser extends Pivot
{
    public $incrementing = true;

    protected $fillable = [
        'sale_id',
        'user_id',
        'commission_percent',
        'net_commission',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'commission_percent' => 'integer',
            'net_commission' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SaleUser $assignment): void {
            $assignment->net_commission = self::netCommissionFor(
                Sale::remainingCommissionFor(
                    $assignment->sale?->gross_commission,
                    $assignment->sale?->brokerage_fee,
                ),
                $assignment->commission_percent,
            );
        });

        static::saved(function (SaleUser $assignment): void {
            self::syncDeadlineTasks($assignment);
        });

        static::deleted(function (SaleUser $assignment): void {
            self::syncDeadlineTasks($assignment);
        });
    }

    private static function syncDeadlineTasks(SaleUser $assignment): void
    {
        $sale = $assignment->sale;

        if (! $sale instanceof Sale) {
            return;
        }

        app(SaleMilestoneScheduler::class)->syncTasks($sale);
    }

    public static function netCommissionFor(mixed $grossCommission, mixed $percent): string
    {
        return self::shareOf($grossCommission, $percent);
    }

    /**
     * Agent's proportional share of a sale amount at their commission percent.
     */
    public static function shareOf(mixed $amount, mixed $percent): string
    {
        return number_format(round(((float) $amount) * ((float) $percent) / 100, 2), 2, '.', '');
    }

    public function grossCommissionShare(): string
    {
        return self::shareOf($this->sale?->gross_commission, $this->commission_percent);
    }

    public function brokerageFeeShare(): string
    {
        return self::shareOf($this->sale?->brokerage_fee, $this->commission_percent);
    }

    /**
     * Rounded share of sales.price for one sale_user row.
     *
     * The expression expects the sales table to be joined to sale_user.
     */
    public static function priceShareExpression(): string
    {
        return 'round(sales.price * sale_user.commission_percent / 100.0, 2)';
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
