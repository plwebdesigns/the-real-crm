<?php

namespace Tests\Feature\Audit;

use App\Enums\AnalyticsPeriod;
use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Widgets\AgentPerformanceTable;
use App\Filament\Widgets\CommissionStatementTable;
use App\Filament\Widgets\LeadSourcePerformanceTable;
use App\Models\AuditLog;
use App\Models\LeadDocument;
use App\Models\LeadImport;
use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleStatus;
use App\Models\User;
use App\Support\Audit\AuditLogCsvExporter;
use App\Support\Mfa\MfaConfirmation;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

class AuditLogAccessAndExportTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    public function test_office_managers_cannot_see_another_office_or_firm_rows(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $this->enableAppMfa($manager);
        session([MfaConfirmation::SESSION_KEY => now()->getTimestamp()]);
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $agent = User::factory()->for($downtown)->create();

        $local = AuditLog::factory()->create([
            'location_id' => $downtown->id,
            'actor_name' => 'Downtown Actor',
            'subject_label' => 'Downtown record',
            'occurred_at' => now()->subDay(),
        ]);
        $other = AuditLog::factory()->create([
            'location_id' => $westside->id,
            'actor_name' => 'Westside Actor',
            'subject_label' => 'Westside record',
            'occurred_at' => now()->subDay(),
        ]);
        $firm = AuditLog::factory()->create([
            'location_id' => null,
            'actor_name' => 'Firm Actor',
            'subject_label' => 'Firm record',
            'occurred_at' => now()->subDay(),
        ]);

        $this->actingAs($manager)->withSession([
            MfaConfirmation::SESSION_KEY => now()->getTimestamp(),
        ]);

        $visible = AuditLogResource::getEloquentQuery()->pluck('id');
        $this->assertTrue($visible->contains($local->id));
        $this->assertFalse($visible->contains($other->id));
        $this->assertFalse($visible->contains($firm->id));

        $this->get(AuditLogResource::getUrl('index', panel: 'app', isAbsolute: false))->assertOk();
        $this->get(AuditLogResource::getUrl('view', ['record' => $other], panel: 'app', isAbsolute: false))->assertNotFound();
        $this->get(AuditLogResource::getUrl('view', ['record' => $firm], panel: 'app', isAbsolute: false))->assertNotFound();
        $this->get(AuditLogResource::getUrl('view', ['record' => $local], panel: 'app', isAbsolute: false))->assertOk();

        Livewire::actingAs($manager)
            ->test(ListAuditLogs::class)
            ->searchTable('Westside')
            ->assertCanNotSeeTableRecords([$other, $firm])
            ->searchTable('Downtown')
            ->assertCanSeeTableRecords([$local]);

        $csv = $this->csvFor($manager);
        $this->assertStringContainsString('Downtown record', $csv);
        $this->assertStringNotContainsString('Westside record', $csv);
        $this->assertStringNotContainsString('Firm record', $csv);

        $this->actingAs($broker);
        $brokerIds = AuditLogResource::getEloquentQuery()->pluck('id');
        $this->assertTrue($brokerIds->contains($local->id));
        $this->assertTrue($brokerIds->contains($other->id));
        $this->assertTrue($brokerIds->contains($firm->id));

        $this->actingAs($superAdmin);
        $adminIds = AuditLogResource::getEloquentQuery()->pluck('id');
        $this->assertTrue($adminIds->contains($other->id));
        $this->assertTrue($adminIds->contains($firm->id));

        $this->actingAs($agent);
        $this->assertFalse(AuditLogResource::canAccess());
        $this->get(AuditLogResource::getUrl('index', panel: 'app', isAbsolute: false))->assertForbidden();
    }

    public function test_exports_and_document_downloads_write_an_exported_row(): void
    {
        $this->travelTo('2026-09-14 12:00:00');
        Storage::fake('local');
        Mail::fake();

        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create(['name' => 'Ada Agent']);
        $manager = User::factory()->officeManager()->for($office)->create();
        $closed = SaleStatus::factory()->create(['name' => 'Closed', 'slug' => 'closed']);
        $sale = Sale::factory()->closed()->withoutAgents()->recycle([$closed, $office])->create([
            'price' => '400000.00',
            'commission_percentage' => '3.0',
            'closed_at' => '2026-06-01',
        ]);
        $sale->agents()->attach($agent->id, ['commission_percent' => 100]);

        Livewire::actingAs($agent)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $agent->id,
                ],
            ])
            ->callAction(TestAction::make('export')->table());

        $this->assertExport('commission_statement');

        Livewire::actingAs($manager)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $agent->id,
                ],
            ])
            ->callAction(TestAction::make('email')->table());

        $this->assertExport('commission_statement_email');

        Livewire::actingAs($manager)
            ->test(AgentPerformanceTable::class)
            ->callAction(TestAction::make('export')->table());

        $this->assertExport('agent_performance');

        Livewire::actingAs($manager)
            ->test(LeadSourcePerformanceTable::class)
            ->callAction(TestAction::make('export')->table());

        $this->assertExport('lead_source_performance');

        $import = LeadImport::factory()->completed()->create([
            'location_id' => $office->id,
            'user_id' => $manager->id,
        ]);

        $this->actingAs($manager)
            ->get(route('filament.app.lead-imports.errors', ['leadImport' => $import->id]))
            ->assertOk();

        $this->assertExport('import_error_report');

        $leadDocument = LeadDocument::factory()->create([
            'disk' => 'local',
            'path' => 'lead-documents/sample.pdf',
            'mime_type' => 'application/pdf',
            'original_name' => 'sample.pdf',
        ]);
        Storage::disk('local')->put('lead-documents/sample.pdf', "%PDF-1.4\n");
        $this->actingAs(User::factory()->superAdmin()->create())->get($leadDocument->viewUrl())->assertOk();
        $this->assertExport('lead_document');

        $saleDocument = SaleDocument::factory()->create([
            'disk' => 'local',
            'path' => 'sale-documents/sample.pdf',
            'mime_type' => 'application/pdf',
            'original_name' => 'sale.pdf',
        ]);
        Storage::disk('local')->put('sale-documents/sample.pdf', "%PDF-1.4\n");
        $this->actingAs(User::factory()->superAdmin()->create())->get($saleDocument->viewUrl())->assertOk();
        $this->assertExport('sale_document');

        $this->actingAs($manager);
        app(AuditLogCsvExporter::class)->download(AuditLog::query()->where('location_id', $office->id));
        $this->assertExport('audit_log');
    }

    public function test_retention_prune_deletes_only_rows_older_than_the_configured_months(): void
    {
        $old = AuditLog::factory()->create(['occurred_at' => now()->subMonths(25)]);
        $kept = AuditLog::factory()->create(['occurred_at' => now()->subMonths(23)]);

        $this->artisan('model:prune', [
            '--model' => [AuditLog::class],
        ])->assertSuccessful();

        $this->assertNull($old->fresh());
        $this->assertNotNull($kept->fresh());
        $this->assertTrue(
            AuditLog::query()->where('event', AuditEvent::Pruned)->where('channel', AuditChannel::System)->exists(),
        );
    }

    private function csvFor(User $user): string
    {
        $this->actingAs($user);
        $response = app(AuditLogCsvExporter::class)->download(AuditLogResource::getEloquentQuery());

        ob_start();
        $response->sendContent();
        $csv = ob_get_clean();

        return is_string($csv) ? $csv : '';
    }

    private function assertExport(string $type): void
    {
        $this->assertTrue(
            AuditLog::query()
                ->where('event', AuditEvent::Exported)
                ->where('metadata->export_type', $type)
                ->exists(),
            "Missing exported row for {$type}.",
        );
    }
}
