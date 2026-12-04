<?php

namespace Tests\Feature\Models;

use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SaleDocumentChecklistItemTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_checklist_items_belong_to_a_sale_status(): void
    {
        $status = SaleStatus::factory()->create();
        $item = SaleDocumentChecklistItem::factory()->for($status, 'status')->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);

        $this->assertTrue($item->status->is($status));
        $this->assertTrue($status->checklistItems->contains($item));
    }

    public function test_deleting_a_sale_status_cascades_checklist_items(): void
    {
        $status = SaleStatus::factory()->create();
        $item = SaleDocumentChecklistItem::factory()->for($status, 'status')->create();

        $status->delete();

        $this->assertDatabaseMissing(SaleDocumentChecklistItem::class, [
            'id' => $item->id,
        ]);
    }

    public function test_slug_must_be_unique_per_sale_status(): void
    {
        $status = SaleStatus::factory()->create();
        SaleDocumentChecklistItem::factory()->for($status, 'status')->create([
            'slug' => 'contract',
        ]);

        $this->expectException(QueryException::class);

        SaleDocumentChecklistItem::factory()->for($status, 'status')->create([
            'slug' => 'contract',
        ]);
    }

    public function test_same_slug_may_exist_on_different_statuses(): void
    {
        $pending = SaleStatus::factory()->create(['slug' => 'pending']);
        $closed = SaleStatus::factory()->create(['slug' => 'closed']);

        SaleDocumentChecklistItem::factory()->for($pending, 'status')->create([
            'slug' => 'contract',
        ]);
        SaleDocumentChecklistItem::factory()->for($closed, 'status')->create([
            'slug' => 'contract',
        ]);

        $this->assertSame(2, SaleDocumentChecklistItem::query()->where('slug', 'contract')->count());
    }
}
