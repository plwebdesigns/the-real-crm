<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use Illuminate\Support\Collection;

class SaleDocumentChecklist
{
    /**
     * Checklist template rows for a sale status, ordered for display.
     *
     * @return Collection<int, SaleDocumentChecklistItem>
     */
    public function itemsForStatus(SaleStatus|int|string|null $status): Collection
    {
        $statusId = $this->statusId($status);

        if ($statusId === null) {
            return collect();
        }

        return SaleDocumentChecklistItem::query()
            ->where('sale_status_id', $statusId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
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

        return $sale->documents()
            ->whereNotNull('checklist_item_slug')
            ->pluck('checklist_item_slug')
            ->filter(fn (mixed $slug): bool => is_string($slug) && $slug !== '')
            ->unique()
            ->values();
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
