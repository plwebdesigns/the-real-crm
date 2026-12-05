<?php

namespace Tests\Feature;

use App\Enums\ActionPlanTrigger;
use App\Enums\LeadActivityType;
use App\Enums\LeadImportAssignmentMode;
use App\Enums\LeadImportDuplicateMode;
use App\Enums\LeadImportStatus;
use App\Enums\SaleType;
use App\Jobs\ProcessLeadImport;
use App\Models\ActionPlan;
use App\Models\ActionPlanEnrollment;
use App\Models\ActionPlanStep;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadImport;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\Sale;
use App\Models\User;
use App\Notifications\LeadImportFinished;
use App\Notifications\NewLeadAssigned;
use App\Support\ActionPlanEnroller;
use App\Support\CsvTableReader;
use App\Support\FreeText;
use App\Support\LeadImportFields;
use App\Support\LeadImportUndo;
use App\Support\ParsedCsv;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LeadImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_vendor_presets_map_documented_headers_and_leave_the_rest(): void
    {
        $followUpBoss = $this->parsedSample('follow-up-boss-all-columns-sample.csv');
        $boldtrail = $this->parsedSample('boldtrail-kvcore-sample.csv');
        $native = $this->parsedSample('the-real-crm-leads.csv');

        $followUpBossMap = LeadImportFields::applyBuiltin('follow_up_boss', $followUpBoss->headers);
        $boldtrailMap = LeadImportFields::applyBuiltin('boldtrail', $boldtrail->headers);
        $nativeMap = LeadImportFields::applyBuiltin('the_real_crm', $native->headers);

        $this->assertSame('email', $followUpBossMap['Email 1']);
        $this->assertSame('status', $followUpBossMap['Stage']);
        $this->assertSame('activity_call', $followUpBossMap['Calls']);
        $this->assertSame('activity_text', $followUpBossMap['Texts']);
        $this->assertSame('activity_note', $followUpBossMap['Notes']);
        $this->assertSame('activity_note', $followUpBossMap['Notes 1']);
        $this->assertArrayNotHasKey('Tags', $followUpBossMap);
        $this->assertSame('phone', $boldtrailMap['Cell']);
        $this->assertArrayNotHasKey('Home Phone', $boldtrailMap);
        $this->assertSame('type', $boldtrailMap['Deal Type']);
        $this->assertSame('activity_note', $boldtrailMap['Agent Notes']);
        $this->assertArrayNotHasKey('Hashtags', $boldtrailMap);
        $this->assertSame('first_name', $nativeMap['First Name']);
        $this->assertSame('date_added', $nativeMap['Date Added']);
    }

    public function test_skip_leaves_a_trashed_lead_trashed_and_update_restores_it(): void
    {
        [$office, $manager] = $this->office();
        $existing = Lead::factory()->recycle($office)->create([
            'email' => 'ada@example.com',
            'first_name' => 'Old',
            'last_name' => 'Name',
            'notes' => 'Keep me',
        ]);
        $existing->delete();
        $csv = "First Name,Last Name,Email,Notes\nAda,Lovelace,ada@example.com,Fresh note\n";

        $skipped = $this->importCsv($manager, $office, $csv, $this->map($csv), [
            'duplicate_mode' => LeadImportDuplicateMode::Skip,
        ]);

        $this->assertSame(LeadImportStatus::Completed, $skipped->status);
        $this->assertSame(0, $skipped->created_count);
        $this->assertSame(1, $skipped->skipped_count);
        $this->assertSame('duplicate_trashed', $skipped->rows()->first()?->reason);
        $this->assertNotNull($existing->fresh()?->deleted_at);
        $this->assertSame('Old', $existing->fresh()?->first_name);

        $updated = $this->importCsv($manager, $office, $csv, $this->map($csv), [
            'duplicate_mode' => LeadImportDuplicateMode::Update,
        ]);

        $restored = $existing->fresh();
        $this->assertSame(1, $updated->updated_count);
        $this->assertNull($restored?->deleted_at);
        $this->assertSame('Ada', $restored?->first_name);
        $this->assertSame('Fresh note', $restored?->notes);
        $this->assertSame($office->id, $restored?->location_id);
    }

    public function test_a_second_row_with_the_same_email_is_a_duplicate_of_the_first(): void
    {
        [$office, $manager] = $this->office();
        $csv = "First Name,Last Name,Email\nAda,Lovelace,ada@example.com\nGrace,Hopper,ADA@example.com\n";

        $import = $this->importCsv($manager, $office, $csv, $this->map($csv));

        $this->assertSame(1, $import->created_count);
        $this->assertSame(1, $import->skipped_count);
        $this->assertSame(1, Lead::query()->count());
        $this->assertSame('ada@example.com', Lead::query()->first()?->email_normalized);
    }

    public function test_unknown_status_fails_and_blank_status_uses_the_default(): void
    {
        [$office, $manager] = $this->office();
        LeadStatus::query()->firstOrCreate(['slug' => 'qualified'], ['name' => 'Qualified']);
        $csv = "First Name,Last Name,Email,Status,Type\nBad,Status,bad@example.com,Not A Status,buyer\nBlank,Status,blank@example.com,,renter\n";
        $mapping = $this->map($csv);
        $mapping['Status'] = 'status';
        $mapping['Type'] = 'type';

        $import = $this->importCsv($manager, $office, $csv, $mapping);
        $lead = Lead::query()->where('email', 'blank@example.com')->first();

        $this->assertSame(1, $import->failed_count);
        $this->assertSame(1, $import->created_count);
        $this->assertStringContainsString('Not A Status', (string) $import->rows()->where('outcome', 'failed')->value('reason'));
        $this->assertSame('new', $lead?->status?->slug);
        $this->assertSame(SaleType::Rental, $lead?->type);
    }

    public function test_column_assignment_matches_email_warns_on_an_ambiguous_name_and_round_robin_skips_ineligible_agents(): void
    {
        Notification::fake();

        [$office, $manager] = $this->office();
        $ada = User::factory()->for($office)->create([
            'name' => 'Ada Agent',
            'email' => 'ada.agent@example.com',
        ]);
        User::factory()->for($office)->create(['name' => 'Sam Lee']);
        User::factory()->for($office)->create(['name' => 'Sam Lee']);
        $paused = User::factory()->paused()->for($office)->create(['name' => 'Paused Agent']);
        $active = User::factory()->for($office)->create(['name' => 'Active Agent']);

        $columnCsv = "First Name,Last Name,Email,Agent\nAda,Lovelace,ada@example.com,ada.agent@example.com\nSam,Lee,sam@example.com,Sam Lee\n";
        $columnMap = $this->map($columnCsv);
        $columnMap['Agent'] = 'agent';
        $column = $this->importCsv($manager, $office, $columnCsv, $columnMap, [
            'notify_agents' => true,
        ]);

        $adaLead = Lead::query()->where('email', 'ada@example.com')->first();
        $samLead = Lead::query()->where('email', 'sam@example.com')->first();
        $this->assertTrue($adaLead?->agents->contains($ada));
        $this->assertNotNull($adaLead?->assigned_at);
        $this->assertSame(0, $samLead?->agents()->count());
        $this->assertStringContainsString('More than one agent', implode(' ', $column->rows()->where('row_number', 2)->first()?->warnings ?? []));
        Notification::assertSentTo($ada, NewLeadAssigned::class);
        $this->assertSame(0, $adaLead?->tasks()->count());

        $roundCsv = "First Name,Last Name,Email\nOne,Lead,one@example.com\nTwo,Lead,two@example.com\n";
        $round = $this->importCsv($manager, $office, $roundCsv, $this->map($roundCsv), [
            'assignment_mode' => LeadImportAssignmentMode::RoundRobin,
            'notify_agents' => false,
            'options' => [
                'headers' => ['First Name', 'Last Name', 'Email'],
                'round_robin_agent_ids' => [$paused->id, $active->id, $manager->id],
            ],
        ]);

        $this->assertTrue(Lead::query()->where('email', 'one@example.com')->first()?->agents->contains($active));
        $this->assertTrue(Lead::query()->where('email', 'two@example.com')->first()?->agents->contains($active));
        $this->assertNull($paused->fresh()->last_assigned_at);
        $this->assertSame(0, $round->failed_count);
        Notification::assertSentTo($manager, LeadImportFinished::class);
    }

    public function test_action_plans_stay_off_unless_the_batch_enrolls_created_leads_only(): void
    {
        [$office, $manager] = $this->office();
        $plan = ActionPlan::factory()->create([
            'location_id' => $office->id,
            'trigger_type' => ActionPlanTrigger::NewLead,
        ]);
        ActionPlanStep::factory()->create([
            'action_plan_id' => $plan->id,
            'offset_minutes' => 60,
        ]);
        LeadStatus::query()->firstOrCreate(['slug' => 'new'], ['name' => 'New']);
        $qualified = LeadStatus::query()->firstOrCreate(['slug' => 'qualified'], ['name' => 'Qualified']);
        ActionPlan::factory()->create([
            'location_id' => $office->id,
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => $qualified->id,
        ]);
        ActionPlanStep::factory()->create([
            'action_plan_id' => ActionPlan::query()->where('trigger_type', ActionPlanTrigger::StatusChange)->value('id'),
        ]);
        Lead::factory()->recycle($office)->create([
            'email' => 'existing@example.com',
            'lead_status_id' => LeadStatus::query()->where('slug', 'new')->value('id'),
        ]);
        $csv = "First Name,Last Name,Email,Status\nNew,Lead,new@example.com,New\nOld,Lead,existing@example.com,Qualified\n";
        $mapping = $this->map($csv);
        $mapping['Status'] = 'status';

        $quiet = $this->importCsv($manager, $office, $csv, $mapping, [
            'duplicate_mode' => LeadImportDuplicateMode::Update,
        ]);

        $this->assertSame(0, ActionPlanEnrollment::query()->count());
        $this->assertSame(1, $quiet->created_count);
        $this->assertSame(1, $quiet->updated_count);

        Lead::query()->where('email', 'new@example.com')->forceDelete();
        $enrolled = $this->importCsv($manager, $office, $csv, $mapping, [
            'duplicate_mode' => LeadImportDuplicateMode::Update,
            'enroll_action_plans' => true,
        ]);
        $created = Lead::query()->where('email', 'new@example.com')->first();
        $updated = Lead::query()->where('email', 'existing@example.com')->first();

        $this->assertSame(1, $enrolled->created_count);
        $this->assertSame(1, $created?->actionPlanEnrollments()->count());
        $this->assertSame(0, $updated?->actionPlanEnrollments()->count());
        $this->assertSame($manager->id, $created?->tasks()->value('user_id'));
    }

    public function test_notes_become_activities_dates_are_kept_and_long_notes_are_shortened(): void
    {
        [$office, $manager] = $this->office();
        $long = str_repeat('n', FreeText::MAX_LENGTH + 1);
        $csv = "First Name,Last Name,Email,Notes,Date Added\nAda,Lovelace,ada@example.com,\"First block\n\nSecond block\",2022-05-01\nLong,Note,long@example.com,\"{$long}\",\n";
        $mapping = $this->map($csv);
        $mapping['Notes'] = 'activity_note';
        $mapping['Date Added'] = 'date_added';

        $import = $this->importCsv($manager, $office, $csv, $mapping);
        $ada = Lead::query()->where('email', 'ada@example.com')->first();
        $longLead = Lead::query()->where('email', 'long@example.com')->first();

        $this->assertSame('2022-05-01 00:00:00', $ada?->created_at?->format('Y-m-d H:i:s'));
        $this->assertSame('ada@example.com', $ada?->email_normalized);
        $this->assertSame(['First block', 'Second block'], $ada?->activities()->orderBy('id')->pluck('body')->all());
        $this->assertSame(LeadActivityType::Note, $ada?->activities()->first()?->type);
        $this->assertNull($ada?->activities()->first()?->user_id);
        $this->assertSame(FreeText::MAX_LENGTH, mb_strlen((string) $longLead?->activities()->value('body')));
        $this->assertSame(2, $import->created_count);
        $this->assertSame(0, $import->failed_count);
    }

    public function test_two_hundred_row_chunks_finish_a_250_row_file(): void
    {
        [$office, $manager] = $this->office();
        $lines = ['First Name,Last Name,Email'];

        for ($row = 1; $row <= 250; $row++) {
            $lines[] = "Ada,Lead{$row},ada{$row}@example.com";
        }

        $csv = implode("\n", $lines)."\n";
        $import = $this->importCsv($manager, $office, $csv, $this->map($csv));

        $this->assertSame(LeadImportStatus::Completed, $import->status);
        $this->assertSame(2, $import->chunks_processed);
        $this->assertSame(250, $import->created_count);
        $this->assertSame(250, Lead::query()->count());
        $this->assertSame(0, $import->failed_count);
    }

    public function test_undo_soft_deletes_created_leads_reverts_snapshots_and_removes_import_activities(): void
    {
        [$office, $manager] = $this->office();
        $existing = Lead::factory()->recycle($office)->create([
            'email' => 'existing@example.com',
            'first_name' => 'Before',
            'last_name' => 'Lead',
            'notes' => 'Original notes',
        ]);
        $plan = ActionPlan::factory()->create([
            'location_id' => $office->id,
            'trigger_type' => ActionPlanTrigger::NewLead,
        ]);
        ActionPlanStep::factory()->create(['action_plan_id' => $plan->id]);
        $csv = "First Name,Last Name,Email,Notes\nCreated,Lead,created@example.com,Imported note\nBefore,Changed,existing@example.com,Imported notes\nSold,Lead,sold@example.com,Sale note\n";
        $mapping = $this->map($csv);
        $mapping['Notes'] = 'activity_note';
        $import = $this->importCsv($manager, $office, $csv, $mapping, [
            'duplicate_mode' => LeadImportDuplicateMode::Update,
            'enroll_action_plans' => true,
        ]);
        $created = Lead::query()->where('email', 'created@example.com')->firstOrFail();
        $sold = Lead::query()->where('email', 'sold@example.com')->firstOrFail();
        Sale::factory()->withoutAgents()->create(['lead_id' => $sold->id]);
        $existing->refresh();
        $existing->forceFill(['first_name' => 'Edited later'])->save();

        app(LeadImportUndo::class)->undo($import->fresh());

        $this->assertSame(LeadImportStatus::Undone, $import->fresh()->status);
        $this->assertNotNull(Lead::withTrashed()->find($created->id)?->deleted_at);
        $this->assertNull($sold->fresh()?->deleted_at);
        $this->assertSame('Edited later', $existing->fresh()?->first_name);
        $this->assertSame('Original notes', $existing->fresh()?->notes);
        $this->assertSame(0, LeadActivity::query()->where('body', 'Imported note')->count());
        $this->assertSame(0, $created->activeActionPlanEnrollments()->count());
        $this->assertSame(0, $created->tasks()->count());
        $this->assertStringContainsString('has a sale', (string) $import->fresh()->options['undo_notes'][0]);
    }

    public function test_import_does_not_reuse_intake_external_id(): void
    {
        [$office, $manager] = $this->office();
        $csv = "First Name,Last Name,Email,External\nAda,Lovelace,ada@example.com,vendor-1\n";
        $mapping = $this->map($csv);
        $mapping['External'] = 'external_id';

        $import = $this->importCsv($manager, $office, $csv, $mapping);
        $lead = Lead::query()->first();

        $this->assertNull($lead?->external_id);
        $this->assertSame('vendor-1', $import->rows()->first()?->external_id);
    }

    public function test_suppressing_enrollment_does_not_change_a_normal_create(): void
    {
        $enroller = app(ActionPlanEnroller::class);
        $enroller->withoutAutomaticEnrollment(function () use ($enroller): void {
            $this->assertTrue($enroller->automaticEnrollmentSuppressed());
        });

        $location = Location::factory()->create();
        $status = LeadStatus::query()->firstOrCreate(['slug' => 'new'], ['name' => 'New']);
        $source = LeadSource::query()->firstOrCreate(['slug' => 'csv-import'], ['name' => 'CSV Import']);
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'trigger_type' => ActionPlanTrigger::NewLead,
        ]);
        ActionPlanStep::factory()->create(['action_plan_id' => $plan->id]);
        $lead = Lead::factory()->recycle($location)->create([
            'lead_status_id' => $status->id,
            'lead_source_id' => $source->id,
        ]);
        $enroller->flushNewLead($lead->fresh());

        $this->assertSame(1, $lead->actionPlanEnrollments()->count());
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $mapping
     */
    private function importCsv(User $manager, Location $office, string $csv, array $mapping, array $extra = []): LeadImport
    {
        Storage::fake('local');
        $parsed = app(CsvTableReader::class)->parseString($csv);
        $path = 'lead-imports/test.csv';
        Storage::disk('local')->put($path, $csv);
        $status = LeadStatus::query()->firstOrCreate(['slug' => 'new'], ['name' => 'New']);
        $source = LeadSource::query()->firstOrCreate(['slug' => 'csv-import'], ['name' => 'CSV Import']);
        $options = $extra['options'] ?? ['headers' => $parsed->headers];
        unset($extra['options']);

        $import = LeadImport::factory()->create([
            'location_id' => $office->id,
            'user_id' => $manager->id,
            'stored_path' => $path,
            'delimiter' => $parsed->delimiter,
            'status' => LeadImportStatus::Pending,
            'mapping' => $mapping,
            'options' => $options,
            'total_rows' => count($parsed->rows),
            'default_lead_status_id' => $status->id,
            'default_lead_source_id' => $source->id,
            'duplicate_mode' => LeadImportDuplicateMode::Skip,
            'assignment_mode' => LeadImportAssignmentMode::Column,
            'notify_agents' => false,
            'enroll_action_plans' => false,
            ...$extra,
        ]);

        ProcessLeadImport::dispatch($import->id);

        return $import->fresh();
    }

    /**
     * @return array{0: Location, 1: User}
     */
    private function office(): array
    {
        $office = Location::factory()->create(['name' => 'Downtown']);
        $manager = User::factory()->officeManager()->for($office)->create();

        return [$office, $manager];
    }

    /**
     * @return array<string, string>
     */
    private function map(string $csv): array
    {
        $parsed = app(CsvTableReader::class)->parseString($csv);
        $mapping = [];

        foreach (['First Name' => 'first_name', 'Last Name' => 'last_name', 'Email' => 'email', 'Phone' => 'phone', 'Notes' => 'notes'] as $header => $target) {
            if (in_array($header, $parsed->headers, true)) {
                $mapping[$header] = $target;
            }
        }

        return $mapping;
    }

    private function parsedSample(string $filename): ParsedCsv
    {
        return app(CsvTableReader::class)->parseString((string) file_get_contents(base_path('docs/imports/'.$filename)));
    }
}
