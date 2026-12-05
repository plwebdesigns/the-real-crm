<?php

namespace Tests\Feature\Filament;

use App\Enums\LeadImportStatus;
use App\Filament\Pages\ImportLeads;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\LeadImports\Pages\ListLeadImports;
use App\Models\LeadImport;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LeadImportIsolationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_downtown_manager_cannot_view_or_undo_a_westside_import(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $westsideImport = LeadImport::factory()->completed()->create([
            'location_id' => $westside->id,
            'status' => LeadImportStatus::Completed,
        ]);
        $localImport = LeadImport::factory()->completed()->create([
            'location_id' => $downtown->id,
            'status' => LeadImportStatus::Completed,
        ]);

        $this->actingAs($manager)
            ->get(LeadImportResource::getUrl('view', ['record' => $westsideImport], isAbsolute: false))
            ->assertNotFound();

        $this->actingAs($manager)
            ->get(route('filament.app.lead-imports.errors', ['leadImport' => $westsideImport->id]))
            ->assertNotFound();

        Livewire::withQueryParams(['import' => $westsideImport->id])
            ->actingAs($manager)
            ->test(ImportLeads::class)
            ->assertNotFound();

        Livewire::actingAs($manager)
            ->test(ListLeadImports::class)
            ->assertCanSeeTableRecords([$localImport])
            ->assertCanNotSeeTableRecords([$westsideImport]);

        $this->assertSame(LeadImportStatus::Completed, $westsideImport->fresh()->status);
    }
}
