<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Sales\Pages\CreateSale;
use App\Filament\Resources\Sales\Pages\EditSale;
use App\Filament\Resources\Sales\RelationManagers\DocumentsRelationManager;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class SaleDocumentChecklistTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_updating_a_sale_to_closed_requires_checklist_documents(): void
    {
        Storage::fake('local');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $sale = $this->assignAgent(
            Sale::factory()->pending()->withoutAgents()->recycle($location)->create(),
            $agent,
        );
        $closedStatus = SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Disclosures',
            'slug' => 'disclosures',
        ]);

        Livewire::actingAs($agent)
            ->test(EditSale::class, ['record' => $sale->getRouteKey()])
            ->fillForm([
                'sale_status_id' => $closedStatus->id,
                'closed_at' => '2026-03-15',
            ])
            ->call('save')
            ->assertHasFormErrors(['sale_status_id']);

        $sale->refresh();

        $this->assertNotSame($closedStatus->id, $sale->sale_status_id);
    }

    public function test_updating_a_sale_to_closed_succeeds_when_required_documents_are_tagged(): void
    {
        Storage::fake('local');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $sale = $this->assignAgent(
            Sale::factory()->pending()->withoutAgents()->recycle($location)->create(),
            $agent,
        );
        $closedStatus = SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Disclosures',
            'slug' => 'disclosures',
        ]);

        $this->attachDocument($sale, $agent, 'contract');
        $this->attachDocument($sale, $agent, 'disclosures');

        Livewire::actingAs($agent)
            ->test(EditSale::class, ['record' => $sale->getRouteKey()])
            ->fillForm([
                'sale_status_id' => $closedStatus->id,
                'closed_at' => '2026-03-15',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sale->refresh();

        $this->assertSame($closedStatus->id, $sale->sale_status_id);
        $this->assertSame('2026-03-15', $sale->closed_at?->toDateString());
    }

    public function test_optional_checklist_items_do_not_block_saving_pending(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $sale = $this->assignAgent(
            Sale::factory()->pending()->withoutAgents()->recycle($location)->create(),
            $agent,
        );
        $pendingStatus = $sale->status;
        SaleDocumentChecklistItem::factory()->for($pendingStatus, 'status')->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
            'is_required' => false,
        ]);

        Livewire::actingAs($agent)
            ->test(EditSale::class, ['record' => $sale->getRouteKey()])
            ->fillForm([
                'sale_status_id' => $pendingStatus->id,
                'street_address' => '999 Checklist Ave',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSee('Recommended documents')
            ->assertSee('Purchase Contract');

        $sale->refresh();

        $this->assertSame('999 Checklist Ave', $sale->street_address);
    }

    public function test_editing_a_closed_sale_without_changing_status_saves(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $closedStatus = SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Disclosures',
            'slug' => 'disclosures',
        ]);
        $sale = $this->assignAgent(
            Sale::factory()->withoutAgents()->recycle($location)->create([
                'sale_status_id' => $closedStatus->id,
                'closed_at' => '2026-03-01',
            ]),
            $agent,
        );

        Livewire::actingAs($agent)
            ->test(EditSale::class, ['record' => $sale->getRouteKey()])
            ->fillForm([
                'sale_status_id' => $closedStatus->id,
                'street_address' => '500 Unchanged Status Rd',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sale->refresh();

        $this->assertSame('500 Unchanged Status Rd', $sale->street_address);
        $this->assertSame($closedStatus->id, $sale->sale_status_id);
        $this->assertSame('2026-03-01', $sale->closed_at?->toDateString());
    }

    public function test_creating_a_closed_sale_requires_checklist_documents_when_templates_exist(): void
    {
        [$agent, $lead, $assignedAgent] = $this->saleFormActors();
        $closedStatus = SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
        SaleDocumentChecklistItem::factory()->for($closedStatus, 'status')->required()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);

        Livewire::actingAs($agent)
            ->test(CreateSale::class)
            ->fillForm($this->validSaleForm($lead, $closedStatus, $assignedAgent, [
                'closed_at' => '2026-03-15',
            ]))
            ->call('create')
            ->assertHasFormErrors(['sale_status_id']);

        $this->assertDatabaseMissing(Sale::class, [
            'street_address' => '123 Main St',
        ]);
    }

    public function test_agent_can_tag_an_upload_with_a_checklist_item(): void
    {
        Storage::fake('local');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $sale = $this->assignAgent(
            Sale::factory()->withoutAgents()->recycle($location)->create(),
            $agent,
        );
        SaleDocumentChecklistItem::factory()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
        ]);
        $file = UploadedFile::fake()->createWithContent('contract.pdf', "%PDF-1.4\n%%EOF");

        Livewire::actingAs($agent)
            ->test(DocumentsRelationManager::class, [
                'ownerRecord' => $sale,
                'pageClass' => EditSale::class,
            ])
            ->callTableAction('create', data: [
                'checklist_item_slug' => 'contract',
                'path' => $file,
            ])
            ->assertHasNoTableActionErrors();

        $document = $sale->documents()->first();

        $this->assertNotNull($document);
        $this->assertSame('contract', $document->checklist_item_slug);
    }

    /**
     * @return array{0: User, 1: Lead, 2: User}
     */
    private function saleFormActors(): array
    {
        $location = Location::factory()->create();

        return [
            User::factory()->for($location)->create(),
            Lead::factory()->recycle($location)->create(),
            User::factory()->for($location)->create(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validSaleForm(Lead $lead, SaleStatus $status, User $assignedAgent, array $overrides = []): array
    {
        return [
            'lead_id' => $lead->id,
            'sale_status_id' => $status->id,
            'street_address' => '123 Main St',
            'city' => 'Austin',
            'state' => 'TX',
            'postal_code' => '78701',
            'price' => '450000.00',
            'commission_percentage' => '3.0',
            'agentAssignments' => [
                [
                    'user_id' => $assignedAgent->id,
                    'commission_percent' => 100,
                ],
            ],
            ...$overrides,
        ];
    }

    private function assignAgent(Sale $sale, User $agent): Sale
    {
        $sale->agents()->attach($agent, [
            'commission_percent' => 100,
            'net_commission' => SaleUser::netCommissionFor(
                Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                100,
            ),
        ]);

        return $sale;
    }

    private function attachDocument(Sale $sale, User $agent, string $slug): SaleDocument
    {
        $path = 'sale-documents/'.$sale->id.'/'.$slug.'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4');

        return SaleDocument::factory()->for($sale)->for($agent)->create([
            'checklist_item_slug' => $slug,
            'path' => $path,
            'original_name' => $slug.'.pdf',
            'mime_type' => 'application/pdf',
            'size' => 8,
        ]);
    }
}
