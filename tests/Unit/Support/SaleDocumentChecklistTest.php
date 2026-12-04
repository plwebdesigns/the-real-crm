<?php

namespace Tests\Unit\Support;

use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use App\Support\SaleDocumentChecklist;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SaleDocumentChecklistTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_missing_required_items_exclude_attached_slugs(): void
    {
        Storage::fake('local');

        $status = SaleStatus::factory()->create(['slug' => 'closed']);
        SaleDocumentChecklistItem::factory()->for($status, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
            'sort_order' => 1,
        ]);
        SaleDocumentChecklistItem::factory()->for($status, 'status')->required()->create([
            'name' => 'Disclosures',
            'slug' => 'disclosures',
            'sort_order' => 2,
        ]);

        $sale = Sale::factory()->for($status, 'status')->create();
        $this->attachDocument($sale, 'contract');

        $checklist = app(SaleDocumentChecklist::class);
        $missing = $checklist->missingRequired($sale, $status);

        $this->assertSame(['disclosures'], $missing->pluck('slug')->all());
        $this->assertStringContainsString('Disclosures', (string) $checklist->validationMessage($sale, $status));
        $this->assertNull($checklist->validationMessage($sale, SaleStatus::factory()->create()));
    }

    public function test_missing_optional_items_are_prompt_only(): void
    {
        $status = SaleStatus::factory()->create(['slug' => 'pending']);
        SaleDocumentChecklistItem::factory()->for($status, 'status')->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
            'is_required' => false,
        ]);

        $sale = Sale::factory()->for($status, 'status')->create();
        $checklist = app(SaleDocumentChecklist::class);

        $this->assertSame(['contract'], $checklist->missingOptional($sale, $status)->pluck('slug')->all());
        $this->assertTrue($checklist->missingRequired($sale, $status)->isEmpty());
        $this->assertNull($checklist->validationMessage($sale, $status));
    }

    public function test_slug_options_are_unique_by_slug(): void
    {
        $pending = SaleStatus::factory()->create(['slug' => 'pending']);
        $closed = SaleStatus::factory()->create(['slug' => 'closed']);

        SaleDocumentChecklistItem::factory()->for($pending, 'status')->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);
        SaleDocumentChecklistItem::factory()->for($closed, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);
        SaleDocumentChecklistItem::factory()->for($closed, 'status')->required()->create([
            'name' => 'Disclosures',
            'slug' => 'disclosures',
        ]);

        $options = app(SaleDocumentChecklist::class)->slugOptions();

        $this->assertSame([
            'disclosures' => 'Disclosures',
            'contract' => 'Purchase Contract',
        ], $options);
    }

    public function test_summary_lines_mark_attached_and_missing_items(): void
    {
        Storage::fake('local');

        $status = SaleStatus::factory()->create();
        SaleDocumentChecklistItem::factory()->for($status, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
            'sort_order' => 1,
        ]);
        SaleDocumentChecklistItem::factory()->for($status, 'status')->create([
            'name' => 'Disclosures',
            'slug' => 'disclosures',
            'is_required' => false,
            'sort_order' => 2,
        ]);

        $sale = Sale::factory()->recycle(Location::factory()->create())->for($status, 'status')->create();
        $this->attachDocument($sale, 'contract');

        $lines = app(SaleDocumentChecklist::class)->summaryLines($sale, $status);

        $this->assertSame([
            '✓ Purchase Contract (required)',
            '○ Disclosures (recommended)',
        ], $lines);
    }

    private function attachDocument(Sale $sale, string $slug): SaleDocument
    {
        $path = 'sale-documents/'.$sale->id.'/'.$slug.'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4');

        return SaleDocument::factory()->for($sale)->create([
            'checklist_item_slug' => $slug,
            'path' => $path,
            'original_name' => $slug.'.pdf',
            'mime_type' => 'application/pdf',
            'size' => 8,
        ]);
    }
}
