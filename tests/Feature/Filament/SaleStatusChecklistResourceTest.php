<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\SaleStatuses\Pages\ManageSaleStatuses;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SaleStatusChecklistResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_create_a_sale_status_with_checklist_items(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageSaleStatuses::class)
            ->callAction('create', [
                'name' => 'Under Contract',
                'slug' => 'under-contract',
                'checklistItems' => [
                    [
                        'name' => 'Purchase Contract',
                        'slug' => 'contract',
                        'is_required' => true,
                        'sort_order' => 1,
                    ],
                    [
                        'name' => 'Disclosures',
                        'slug' => 'disclosures',
                        'is_required' => false,
                        'sort_order' => 2,
                    ],
                ],
            ])
            ->assertHasNoActionErrors();

        $status = SaleStatus::query()->where('slug', 'under-contract')->first();

        $this->assertNotNull($status);
        $this->assertDatabaseHas(SaleDocumentChecklistItem::class, [
            'sale_status_id' => $status->id,
            'slug' => 'contract',
            'is_required' => true,
        ]);
        $this->assertDatabaseHas(SaleDocumentChecklistItem::class, [
            'sale_status_id' => $status->id,
            'slug' => 'disclosures',
            'is_required' => false,
        ]);
    }

    public function test_admin_can_edit_checklist_items_on_an_existing_sale_status(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $status = SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);

        Livewire::actingAs($admin)
            ->test(ManageSaleStatuses::class)
            ->callTableAction('edit', $status, [
                'name' => 'Closed',
                'slug' => 'closed',
                'checklistItems' => [
                    [
                        'name' => 'Purchase Contract',
                        'slug' => 'contract',
                        'is_required' => true,
                        'sort_order' => 1,
                    ],
                ],
            ])
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas(SaleDocumentChecklistItem::class, [
            'sale_status_id' => $status->id,
            'slug' => 'contract',
            'is_required' => true,
        ]);
    }

    public function test_lookup_seeder_adds_default_pending_and_closed_checklists(): void
    {
        $this->seed(LookupSeeder::class);

        $pending = SaleStatus::query()->where('slug', 'pending')->firstOrFail();
        $closed = SaleStatus::query()->where('slug', 'closed')->firstOrFail();

        $this->assertSame(
            ['contract', 'disclosures'],
            $pending->checklistItems()->orderBy('sort_order')->pluck('slug')->all(),
        );
        $this->assertSame(
            [false, false],
            $pending->checklistItems()->orderBy('sort_order')->pluck('is_required')->all(),
        );
        $this->assertSame(
            ['contract', 'disclosures'],
            $closed->checklistItems()->orderBy('sort_order')->pluck('slug')->all(),
        );
        $this->assertSame(
            [true, true],
            $closed->checklistItems()->orderBy('sort_order')->pluck('is_required')->all(),
        );
    }
}
