<?php

namespace Tests\Feature\Filament;

use App\Enums\TaskType;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\LeadStatuses\LeadStatusResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agent_with_own_leads_finds_their_lead_by_email_and_formatted_phone_only(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create(['name' => 'Downtown']);
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $mine = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Mine',
            'email' => 'ada.mine@example.com',
            'phone' => '555-010-0199',
            'location' => 'Oak Park',
            'lead_status_id' => $status->id,
        ]);
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($location)->create([
            'first_name' => 'Bea',
            'last_name' => 'Theirs',
            'email' => 'bea.theirs@example.com',
            'phone' => '555-010-0188',
            'lead_status_id' => $status->id,
        ]);
        $theirs->agents()->attach($teammate);
        $mine->delete();
        $trashed = $mine;
        $visible = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Visible',
            'email' => 'ada.visible@example.com',
            'phone' => '555-010-0199',
            'location' => 'Oak Park',
            'lead_status_id' => $status->id,
        ]);
        $visible->agents()->attach($agent);

        $this->actingAs($agent);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $byEmail = $this->titles(LeadResource::getGlobalSearchResults('ada.visible@example.com'));
        $byTeammate = $this->titles(LeadResource::getGlobalSearchResults('bea.theirs@example.com'));
        $byPhone = $this->titles(LeadResource::getGlobalSearchResults('555-010-0199'));
        $byDigits = $this->titles(LeadResource::getGlobalSearchResults('5550100199'));
        $byPlace = $this->titles(LeadResource::getGlobalSearchResults('Oak Park'));
        $byTrashed = $this->titles(LeadResource::getGlobalSearchResults('ada.mine@example.com'));

        $this->assertSame(['Ada Visible'], $byEmail);
        $this->assertSame([], $byTeammate);
        $this->assertSame(['Ada Visible'], $byPhone);
        $this->assertSame(['Ada Visible'], $byDigits);
        $this->assertSame(['Ada Visible'], $byPlace);
        $this->assertSame([], $byTrashed);
        $this->assertTrue($trashed->trashed());

        $result = LeadResource::getGlobalSearchResults('ada.visible@example.com')->first();
        $this->assertInstanceOf(GlobalSearchResult::class, $result);
        $this->assertSame('Qualified', $result->details['Status']);
        $this->assertSame('ada.visible@example.com', $result->details['Email']);
        $this->assertArrayNotHasKey('Office', $result->details);
    }

    public function test_office_search_stays_inside_the_viewer_scope_and_brokers_see_every_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $broker = User::factory()->broker()->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $downtownLead = Lead::factory()->recycle($downtown)->create([
            'first_name' => 'Ada',
            'last_name' => 'Downtown',
            'email' => 'ada.downtown@example.com',
            'lead_status_id' => $status->id,
        ]);
        Lead::factory()->recycle($westside)->create([
            'first_name' => 'Bea',
            'last_name' => 'Westside',
            'email' => 'bea.westside@example.com',
            'lead_status_id' => $status->id,
        ]);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $this->assertSame(
            ['Ada Downtown'],
            $this->titles(LeadResource::getGlobalSearchResults('ada.downtown@example.com')),
        );
        $this->assertSame([], $this->titles(LeadResource::getGlobalSearchResults('bea.westside@example.com')));

        $this->actingAs($broker);
        $result = LeadResource::getGlobalSearchResults('ada.downtown@example.com')->first();

        $this->assertInstanceOf(GlobalSearchResult::class, $result);
        $this->assertSame('Downtown', $result->details['Office']);
        $this->assertSame(
            ['Ada Downtown'],
            $this->titles(LeadResource::getGlobalSearchResults('ada.downtown@example.com')),
        );
        $this->assertSame(
            ['Bea Westside'],
            $this->titles(LeadResource::getGlobalSearchResults('bea.westside@example.com')),
        );
        $this->assertTrue($manager->can('view', $downtownLead));
    }

    public function test_sale_and_task_search_follow_the_same_scope_as_the_lists(): void
    {
        $downtown = Location::factory()->agentsSeeOwnLeadsOnly()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $agent = User::factory()->for($downtown)->create();
        $teammate = User::factory()->for($downtown)->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $mine = Lead::factory()->recycle($downtown)->create([
            'first_name' => 'Ada',
            'last_name' => 'Client',
        ]);
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($downtown)->create([
            'first_name' => 'Bea',
            'last_name' => 'Hidden',
        ]);
        $theirs->agents()->attach($teammate);
        $westLead = Lead::factory()->recycle($westside)->create([
            'first_name' => 'Cara',
            'last_name' => 'West',
        ]);
        $mySale = Sale::factory()->withoutAgents()->for($mine)->create([
            'street_address' => '10 Oak Street',
            'city' => 'Miami',
            'state' => 'FL',
            'postal_code' => '33101',
        ]);
        $mySale->agents()->attach($agent, ['commission_percent' => 100]);
        Sale::factory()->withoutAgents()->for($westLead)->create([
            'street_address' => '99 Palm Road',
            'city' => 'Miami',
            'state' => 'FL',
            'postal_code' => '33139',
        ]);
        Task::factory()->for($mine)->for($agent)->create([
            'type' => TaskType::Call,
            'notes' => 'Bring the survey packet',
            'due_at' => '2026-12-09 15:00:00',
        ]);
        Task::factory()->for($theirs)->for($teammate)->create([
            'type' => TaskType::Call,
            'notes' => 'Bring the survey packet',
            'due_at' => '2026-12-09 15:00:00',
        ]);

        $this->actingAs($agent);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $this->assertSame(
            ['10 Oak Street, Miami, FL, 33101'],
            $this->titles(SaleResource::getGlobalSearchResults('10 Oak Street')),
        );
        $this->assertSame(
            ['10 Oak Street, Miami, FL, 33101'],
            $this->titles(SaleResource::getGlobalSearchResults('33101')),
        );
        $this->assertSame(
            ['10 Oak Street, Miami, FL, 33101'],
            $this->titles(SaleResource::getGlobalSearchResults('Ada Client')),
        );
        $this->assertSame([], $this->titles(SaleResource::getGlobalSearchResults('99 Palm Road')));

        $saleResult = SaleResource::getGlobalSearchResults('10 Oak Street')->first();
        $this->assertInstanceOf(GlobalSearchResult::class, $saleResult);
        $this->assertSame('Ada Client', $saleResult->details['Client']);

        $taskTitles = $this->titles(TaskResource::getGlobalSearchResults('Bring the survey packet'));
        $this->assertSame(['Call for Ada Client'], $taskTitles);
        $this->assertSame(['Call for Ada Client'], $this->titles(TaskResource::getGlobalSearchResults('Ada Client')));
        $this->assertNotContains('Call for Bea Hidden', $taskTitles);

        $taskResult = TaskResource::getGlobalSearchResults('Bring the survey packet')->first();
        $this->assertInstanceOf(GlobalSearchResult::class, $taskResult);
        $this->assertSame('Dec 9, 2026', $taskResult->details['Due']);

        $this->actingAs($manager);
        $this->assertSame([], $this->titles(SaleResource::getGlobalSearchResults('99 Palm Road')));
        $this->assertSame(
            ['Call for Bea Hidden'],
            $this->titles(TaskResource::getGlobalSearchResults('Bea Hidden')),
        );
    }

    public function test_agents_cannot_search_the_directory_or_settings_and_managers_stay_in_their_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $agent = User::factory()->for($downtown)->create();
        $local = User::factory()->for($downtown)->create([
            'name' => 'Local Agent',
            'email' => 'local.agent@example.com',
        ]);
        $outsider = User::factory()->for($westside)->create([
            'name' => 'Outside Agent',
            'email' => 'outside.agent@example.com',
        ]);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $broker = User::factory()->broker()->create();
        LeadStatus::factory()->create(['name' => 'Zzzlookup', 'slug' => 'zzzlookup']);

        $this->actingAs($agent);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $this->assertFalse(UserResource::canGloballySearch());
        $this->assertFalse(LeadStatusResource::canGloballySearch());
        $this->assertSame([], $this->providerTitles('local.agent@example.com'));
        $this->assertSame([], $this->providerTitles('Zzzlookup'));

        $this->actingAs($manager);
        $this->assertTrue(UserResource::canGloballySearch());
        $this->assertSame(['Local Agent'], $this->titles(UserResource::getGlobalSearchResults('local.agent@example.com')));
        $this->assertSame([], $this->titles(UserResource::getGlobalSearchResults('outside.agent@example.com')));
        $this->assertTrue(LeadStatusResource::canGloballySearch());
        $this->assertSame(['Zzzlookup'], $this->titles(LeadStatusResource::getGlobalSearchResults('Zzzlookup')));

        $this->actingAs($broker);
        $this->assertSame(['Outside Agent'], $this->titles(UserResource::getGlobalSearchResults('outside.agent@example.com')));
        $this->assertSame(['Local Agent'], $this->titles(UserResource::getGlobalSearchResults('local.agent@example.com')));
    }

    /**
     * @param  iterable<int, GlobalSearchResult>  $results
     * @return list<string>
     */
    private function titles(iterable $results): array
    {
        $titles = [];

        foreach ($results as $result) {
            $titles[] = (string) $result->title;
        }

        sort($titles);

        return $titles;
    }

    /**
     * @return list<string>
     */
    private function providerTitles(string $search): array
    {
        $results = app(DefaultGlobalSearchProvider::class)->getResults($search);

        return $this->titles($results->getCategories()->flatten());
    }
}
