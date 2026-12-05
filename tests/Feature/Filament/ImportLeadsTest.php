<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\ImportLeads;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\LeadImports\Pages\ListLeadImports;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadImportPreset;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use App\Support\LeadImportFields;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ImportLeadsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_agent_cannot_open_import_or_history_and_a_manager_can_run_one(): void
    {
        Storage::fake('local');
        $office = Location::factory()->create();
        LeadStatus::query()->create(['name' => 'New', 'slug' => 'new']);
        LeadSource::query()->create(['name' => 'CSV Import', 'slug' => 'csv-import']);
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $csv = "First Name,Last Name,Email\nAda,Lovelace,ada@example.com\n";

        $this->actingAs($agent)
            ->get(ImportLeads::getUrl(isAbsolute: false))
            ->assertForbidden();

        $this->actingAs($agent)
            ->get(LeadImportResource::getUrl(isAbsolute: false))
            ->assertForbidden();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertActionHidden('import');

        $this->actingAs($manager)
            ->post(route('filament.app.lead-imports.store'), [
                'file' => UploadedFile::fake()->createWithContent('leads.csv', $csv),
                'delimiter' => 'comma',
                'location_id' => Location::factory()->create()->id,
            ])
            ->assertRedirect();

        $import = LeadImport::query()->first();
        $this->assertSame($office->id, $import?->location_id);

        Livewire::withQueryParams(['import' => $import?->id])
            ->actingAs($manager)
            ->test(ImportLeads::class)
            ->call('applyBuiltin', 'the_real_crm')
            ->call('showPreview')
            ->assertHasNoFormErrors()
            ->assertSet('step', 'preview')
            ->assertSee('1 ready to create')
            ->call('confirmImport')
            ->assertSee('Completed');

        $this->assertSame(1, Lead::query()->count());
        $this->assertSame('ada@example.com', Lead::query()->first()?->email_normalized);

        Livewire::actingAs($manager)
            ->test(ListLeadImports::class)
            ->assertCanSeeTableRecords([$import]);
    }

    public function test_a_broker_must_choose_an_office_and_can_save_a_preset(): void
    {
        Storage::fake('local');
        $office = Location::factory()->create(['name' => 'Downtown']);
        LeadStatus::query()->create(['name' => 'New', 'slug' => 'new']);
        $broker = User::factory()->broker()->create();
        $csv = "First Name,Last Name,Email\nAda,Lovelace,ada@example.com\n";

        $this->actingAs($broker)
            ->post(route('filament.app.lead-imports.store'), [
                'file' => UploadedFile::fake()->createWithContent('leads.csv', $csv),
            ])
            ->assertSessionHasErrors('location_id');

        $this->actingAs($broker)
            ->post(route('filament.app.lead-imports.store'), [
                'file' => UploadedFile::fake()->createWithContent('leads.csv', $csv),
                'location_id' => $office->id,
            ])
            ->assertRedirect();

        $import = LeadImport::query()->firstOrFail();

        Livewire::withQueryParams(['import' => $import->id])
            ->actingAs($broker)
            ->test(ImportLeads::class)
            ->set('data.preset_name', 'Downtown FUB')
            ->call('applyBuiltin', 'the_real_crm')
            ->call('savePreset');

        $preset = LeadImportPreset::query()->first();
        $this->assertSame('Downtown FUB', $preset?->name);
        $this->assertSame($office->id, $preset?->location_id);
        $this->assertSame(
            LeadImportFields::applyBuiltin('the_real_crm', ['First Name', 'Last Name', 'Email']),
            $preset?->mapping,
        );
    }

    public function test_the_sample_csv_downloads_for_an_importer(): void
    {
        $manager = User::factory()->officeManager()->create();
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(route('filament.app.lead-imports.samples', ['sample' => 'the-real-crm-leads.csv']))
            ->assertForbidden();

        $this->actingAs($manager)
            ->get(route('filament.app.lead-imports.samples', ['sample' => 'the-real-crm-leads.csv']))
            ->assertOk()
            ->assertDownload('the-real-crm-leads.csv');
    }
}
