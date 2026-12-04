<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use Closure;
use Illuminate\Support\Collection;

class SaleDocumentChecklist
{
    /**
     * Memo of checklist reads for this instance. The container scopes the
     * class to the request so the sale form and document table share it.
     *
     * @var array<string, mixed>
     */
    private array $cache = [];

    /**
     * Checklist template rows for a sale status, ordered for display.
     *
     * @return Collection<int, SaleDocumentChecklistItem>
     */
    public function itemsForStatus(SaleStatus|int|string|null $status): Collection
    {
        $statusId = $this->statusId($status);

        return $this->remember('items:'.($statusId ?? 'none'), function () use ($statusId): Collection {
            if ($statusId === null) {
                return collect();
            }

            return SaleDocumentChecklistItem::query()
                ->where('sale_status_id', $statusId)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();
        });
    }

    /**
     * Distinct checklist slugs already attached to the sale's documents.
     *
     * @return Collection<int, string>
     */
    public function attachedSlugs(Sale $sale): Collection
    {
        if (! $sale->exists) {
            return collect();
        }

        $saleId = (int) $sale->getKey();

        return $this->remember('attached:'.$saleId, function () use ($sale): Collection {
            return $sale->documents()
                ->whereNotNull('checklist_item_slug')
                ->pluck('checklist_item_slug')
                ->filter(fn (mixed $slug): bool => is_string($slug) && $slug !== '')
                ->unique()
                ->values();
        });
    }

    /**
     * Missing required items, missing recommended items, and summary lines.
     *
     * The sale form reads this from several fields in one request.
     *
     * @return array{missingRequired: Collection<int, SaleDocumentChecklistItem>, missingOptional: Collection<int, SaleDocumentChecklistItem>, lines: list<string>}
     */
    public function gaps(Sale $sale, SaleStatus|int|string|null $status): array
    {
        $saleKey = $sale->exists ? (int) $sale->getKey() : 'new';
        $statusId = $this->statusId($status);

        return $this->remember(
            'gaps:'.$saleKey.':'.($statusId ?? 'none'),
            function () use ($sale, $status): array {
                return [
                    'missingRequired' => $this->missingRequired($sale, $status),
                    'missingOptional' => $this->missingOptional($sale, $status),
                    'lines' => $this->summaryLines($sale, $status),
                ];
            },
        );
    }

    /**
     * Required template items still missing an attached document.
     *
     * @return Collection<int, SaleDocumentChecklistItem>
     */
    public function missingRequired(Sale $sale, SaleStatus|int|string|null $status): Collection
    {
        $attached = $this->attachedSlugs($sale);

        return $this->itemsForStatus($status)
            ->where('is_required', true)
            ->reject(fn (SaleDocumentChecklistItem $item): bool => $attached->contains($item->slug))
            ->values();
    }

    /**
     * Optional (prompt-only) template items still missing an attached document.
     *
     * @return Collection<int, SaleDocumentChecklistItem>
     */
    public function missingOptional(Sale $sale, SaleStatus|int|string|null $status): Collection
    {
        $attached = $this->attachedSlugs($sale);

        return $this->itemsForStatus($status)
            ->where('is_required', false)
            ->reject(fn (SaleDocumentChecklistItem $item): bool => $attached->contains($item->slug))
            ->values();
    }

    /**
     * Human-readable checklist lines for the selected status.
     *
     * @return list<string>
     */
    public function summaryLines(Sale $sale, SaleStatus|int|string|null $status): array
    {
        $attached = $this->attachedSlugs($sale);

        return $this->itemsForStatus($status)
            ->map(function (SaleDocumentChecklistItem $item) use ($attached): string {
                $mark = $attached->contains($item->slug) ? '✓' : '○';
                $requirement = $item->is_required ? 'required' : 'recommended';

                return "{$mark} {$item->name} ({$requirement})";
            })
            ->all();
    }

    /**
     * Validation error when required docs for the target status are missing.
     */
    public function validationMessage(Sale $sale, SaleStatus|int|string|null $status): ?string
    {
        $missing = $this->missingRequired($sale, $status);

        if ($missing->isEmpty()) {
            return null;
        }

        $names = $missing->pluck('name')->join(', ', ', and ');

        return "Attach the required document(s) before using this status: {$names}.";
    }

    /**
     * Labels keyed by slug across every status template (for document tagging).
     *
     * @return array<string, string>
     */
    public function slugOptions(): array
    {
        return $this->remember('slug-options', function (): array {
            return SaleDocumentChecklistItem::query()
                ->orderBy('name')
                ->orderBy('sort_order')
                ->get()
                ->unique('slug')
                ->sortBy('name')
                ->mapWithKeys(
                    fn (SaleDocumentChecklistItem $item): array => [$item->slug => $item->name],
                )
                ->all();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $resolve
     * @return T
     */
    private function remember(string $key, Closure $resolve): mixed
    {
        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $resolve();
        }

        return $this->cache[$key];
    }

    private function statusId(SaleStatus|int|string|null $status): ?int
    {
        if ($status instanceof SaleStatus) {
            return $status->getKey();
        }

        if (is_numeric($status)) {
            return (int) $status;
        }

        return null;
    }
}
