<?php

namespace Tests\Feature\Filament;

use App\Enums\AnalyticsPeriod;
use App\Enums\LeadActivityType;
use App\Enums\SaleType;
use App\Filament\Pages\Analytics;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Widgets\AgentPerformanceTable;
use App\Filament\Widgets\AssignedLeadsTable;
use App\Filament\Widgets\ClosedVolumeChart;
use App\Filament\Widgets\FirmLeadsStatsOverview;
use App\Filament\Widgets\FirmSalesStatsOverview;
use App\Filament\Widgets\LeadSourcePerformanceTable;
use App\Filament\Widgets\LeadsStatsOverview;
use App\Filament\Widgets\LeadTypePerformanceTable;
use App\Filament\Widgets\LocationPerformanceTable;
use App\Filament\Widgets\PendingPipelineForecastChart;
use App\Filament\Widgets\SalesStatsOverview;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Pages\Dashboard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_analytics(): void
    {
        $this->get(Analytics::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_agent_cannot_view_analytics(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(Analytics::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_super_admin_sees_a_location_filter_on_analytics(): void
    {
        $miami = Location::factory()->create(['name' => 'Miami Office']);
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(Analytics::class)
            ->assertSee('All locations')
            ->assertSee('This month')
            ->assertSee('Year to date')
            ->assertSee($miami->name)
            ->assertSeeLivewire(LocationPerformanceTable::class);
    }

    public function test_location_admin_does_not_see_a_location_filter_on_analytics(): void
    {
        $miami = Location::factory()->create(['name' => 'Miami Office']);
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)
            ->test(Analytics::class)
            ->assertDontSee('All locations')
            ->assertDontSee($miami->name)
            ->assertSee('This month')
            ->assertDontSeeLivewire(LocationPerformanceTable::class);
    }

    public function test_admin_can_view_analytics(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(Analytics::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSeeLivewire(FirmSalesStatsOverview::class)
            ->assertSeeLivewire(FirmLeadsStatsOverview::class)
            ->assertSeeLivewire(ClosedVolumeChart::class)
            ->assertSeeLivewire(PendingPipelineForecastChart::class)
            ->assertSeeLivewire(LocationPerformanceTable::class)
            ->assertSeeLivewire(LeadTypePerformanceTable::class)
            ->assertSeeLivewire(AgentPerformanceTable::class)
            ->assertSeeLivewire(LeadSourcePerformanceTable::class)
            ->assertDontSeeLivewire(SalesStatsOverview::class)
            ->assertDontSeeLivewire(LeadsStatsOverview::class)
            ->assertDontSeeLivewire(AssignedLeadsTable::class);
    }

    public function test_personal_dashboard_does_not_include_firm_analytics_widgets(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(Dashboard::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSeeLivewire(SalesStatsOverview::class)
            ->assertDontSeeLivewire(FirmSalesStatsOverview::class)
            ->assertDontSeeLivewire(FirmLeadsStatsOverview::class)
            ->assertDontSeeLivewire(AgentPerformanceTable::class)
            ->assertDontSeeLivewire(LeadSourcePerformanceTable::class)
            ->assertDontSeeLivewire(ClosedVolumeChart::class)
            ->assertDontSeeLivewire(PendingPipelineForecastChart::class)
            ->assertDontSeeLivewire(LocationPerformanceTable::class)
            ->assertDontSeeLivewire(LeadTypePerformanceTable::class);
    }

    public function test_super_admin_can_limit_firm_sales_stats_to_one_location(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $closedStatus = $this->closedStatus();
        Sale::factory()->closed()->withoutAgents()->recycle([$closedStatus, $miami])->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        Sale::factory()->closed()->withoutAgents()->recycle([$closedStatus, $boston])->create([
            'price' => '200000.00',
            'commission_percentage' => '3.0',
        ]);

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class, [
                'pageFilters' => ['location_id' => $miami->id],
            ])
            ->assertSee('Closed sales')
            ->assertSee('1')
            ->assertSee('$450,000.00')
            ->assertDontSee('$200,000.00')
            ->assertDontSee('$650,000.00')
            ->assertSeeHtml(e($this->salesIndexUrl('closed', $miami)));
    }

    public function test_admin_sees_year_to_date_firm_closed_and_pending_sales_stats(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $firstAgent = User::factory()->create();
        $secondAgent = User::factory()->create();
        $closedStatus = $this->closedStatus();
        $pendingStatus = $this->pendingStatus();
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
                'price' => '450000.00',
                'commission_percentage' => '3.0',
            ]),
            $firstAgent,
        );
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
                'price' => '200000.00',
                'commission_percentage' => '3.0',
            ]),
            $secondAgent,
        );
        $this->assignAgent(
            Sale::factory()->pending()->withoutAgents()->recycle($pendingStatus)->create([
                'price' => '300000.00',
                'commission_percentage' => '3.0',
            ]),
            $firstAgent,
        );

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class)
            ->assertSee('Closed sales')
            ->assertSee('2')
            ->assertSee('$650,000.00')
            ->assertSee('Gross commission')
            ->assertSee('$19,500.00')
            ->assertSee('Brokerage fees')
            ->assertSee('$500.00')
            ->assertDontSee('$750.00')
            ->assertSee('Pending sales')
            ->assertSee('1')
            ->assertSee('Jan 1 – Sep 14, 2026')
            ->assertSee('No prior-period data')
            ->assertDontSee('Up from none in the prior period')
            ->assertSee('Open pipeline')
            ->assertSee('$300,000.00')
            ->assertSee('$9,000.00');
    }

    public function test_firm_closed_sales_stats_count_a_split_sale_once(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $firstAgent = User::factory()->create();
        $secondAgent = User::factory()->create();
        $sale = Sale::factory()->closed()->withoutAgents()->recycle($this->closedStatus())->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        $sale->agents()->attach([
            $firstAgent->id => [
                'commission_percent' => 50,
                'net_commission' => SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                    50,
                ),
            ],
            $secondAgent->id => [
                'commission_percent' => 50,
                'net_commission' => SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                    50,
                ),
            ],
        ]);

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class)
            ->assertSee('Closed sales')
            ->assertSee('1')
            ->assertSee('$450,000.00')
            ->assertSee('$13,500.00')
            ->assertSee('$250.00')
            ->assertDontSee('$500.00');
    }

    public function test_firm_sales_stats_do_not_include_last_years_closed_sale(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();
        $closedStatus = $this->closedStatus();
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
                'price' => '450000.00',
                'commission_percentage' => '3.0',
            ]),
            $agent,
        );
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
                'price' => '800000.00',
                'commission_percentage' => '3.0',
                'closed_at' => now()->subYear(),
            ]),
            $agent,
        );

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class)
            ->assertSee('$450,000.00')
            ->assertSee('$13,500.00')
            ->assertSee('$250.00')
            ->assertDontSee('$500.00')
            ->assertDontSee('$800,000.00')
            ->assertDontSee('$24,000.00');
    }

    public function test_firm_sales_stats_link_to_the_matching_sales_list_without_an_agent_filter(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class)
            ->assertSeeHtml(e($this->salesIndexUrl('closed')))
            ->assertSeeHtml(e($this->salesIndexUrl('pending')))
            ->assertDontSeeHtml('filters');
    }

    public function test_super_admin_can_limit_firm_lead_stats_to_one_location(): void
    {
        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        Lead::factory()->asNew()->recycle($miami)->create();
        Lead::factory()->contacted()->recycle($miami)->create();
        Lead::factory()->lost()->recycle($boston)->create();

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class, [
                'pageFilters' => ['location_id' => $miami->id],
            ])
            ->assertSeeInOrder([
                'Total leads',
                '2',
                'Working leads',
                '1',
                'Lost leads',
                '0',
            ])
            ->assertSeeHtml(e($this->leadsIndexUrl('all', $miami)));
    }

    public function test_admin_sees_all_working_lost_and_closed_lead_stats(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();
        $otherAgent = User::factory()->create();
        Lead::factory()->asNew()->create();
        $this->assignLead(Lead::factory()->contacted()->create(), $agent);
        $this->assignLead(Lead::factory()->lost()->create(), $otherAgent);
        $qualified = $this->assignLead(Lead::factory()->qualified()->create(), $otherAgent);
        Sale::factory()->closed()->for($qualified)->create();

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSeeInOrder([
                'Total leads',
                '4',
                'Working leads',
                '2',
                'Lost leads',
                '1',
                'Percent of leads closed',
                '25%',
            ]);
    }

    public function test_firm_lead_stats_link_to_the_matching_leads_list_without_an_agent_filter(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSeeHtml(e($this->leadsIndexUrl('all')))
            ->assertSeeHtml(e($this->leadsIndexUrl('working')))
            ->assertSeeHtml(e($this->leadsIndexUrl('stale')))
            ->assertSeeHtml(e($this->leadsIndexUrl('lost')))
            ->assertSeeHtml(e($this->leadsIndexUrl('closed')))
            ->assertDontSeeHtml('filters');
    }

    public function test_super_admin_can_limit_agent_performance_to_one_location(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $miamiAgent = User::factory()->for($miami)->create(['name' => 'Mia Agent']);
        $bostonAgent = User::factory()->for($boston)->create(['name' => 'Bea Agent']);
        $closedStatus = $this->closedStatus();
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle([$closedStatus, $miami])->create([
                'price' => '450000.00',
                'commission_percentage' => '3.0',
            ]),
            $miamiAgent,
        );
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle([$closedStatus, $boston])->create([
                'price' => '200000.00',
                'commission_percentage' => '3.0',
            ]),
            $bostonAgent,
        );

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class, [
                'pageFilters' => ['location_id' => $miami->id],
            ])
            ->assertCanSeeTableRecords([$miamiAgent])
            ->assertCanNotSeeTableRecords([$bostonAgent, $admin])
            ->assertTableColumnStateSet('closed_volume', '450000.00', $miamiAgent)
            ->assertSeeHtml(e($this->agentSalesIndexUrl($miamiAgent, $miami)));
    }

    public function test_agent_performance_table_shows_each_agents_own_numbers(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $firstAgent = User::factory()->create(['name' => 'Ada Agent']);
        $secondAgent = User::factory()->create(['name' => 'Jordan Agent']);
        $closedStatus = $this->closedStatus();
        $pendingStatus = $this->pendingStatus();
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
                'price' => '450000.00',
                'commission_percentage' => '3.0',
            ]),
            $firstAgent,
        );
        $this->assignAgent(
            Sale::factory()->pending()->withoutAgents()->recycle($pendingStatus)->create([
                'price' => '300000.00',
                'commission_percentage' => '3.0',
            ]),
            $firstAgent,
        );
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
                'price' => '200000.00',
                'commission_percentage' => '3.0',
            ]),
            $secondAgent,
        );
        $this->assignLead(Lead::factory()->contacted()->create(), $firstAgent);
        $this->assignLead(Lead::factory()->lost()->create(), $firstAgent);
        $qualified = $this->assignLead(Lead::factory()->qualified()->create(), $secondAgent);
        Sale::factory()->closed()->for($qualified)->recycle($closedStatus)->create();

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->assertCanSeeTableRecords([$firstAgent, $secondAgent, $admin])
            ->assertTableColumnStateSet('closed_sales_count', 1, $firstAgent)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $firstAgent)
            ->assertTableColumnStateSet('credited_volume', '450000.00', $firstAgent)
            ->assertTableColumnStateSet('brokerage_fee', '250.00', $firstAgent)
            ->assertTableColumnStateSet('net_commission', '13250.00', $firstAgent)
            ->assertTableColumnStateSet('pending_sales_count', 1, $firstAgent)
            ->assertTableColumnStateSet('assigned_leads_count', 2, $firstAgent)
            ->assertTableColumnStateSet('working_leads_count', 1, $firstAgent)
            ->assertTableColumnStateSet('closed_percent', '0%', $firstAgent)
            ->assertTableColumnStateSet('closed_sales_count', 1, $secondAgent)
            ->assertTableColumnStateSet('closed_volume', '200000.00', $secondAgent)
            ->assertTableColumnStateSet('credited_volume', '200000.00', $secondAgent)
            ->assertTableColumnStateSet('brokerage_fee', '250.00', $secondAgent)
            ->assertTableColumnStateSet('net_commission', '5750.00', $secondAgent)
            ->assertTableColumnStateSet('pending_sales_count', 0, $secondAgent)
            ->assertTableColumnStateSet('assigned_leads_count', 1, $secondAgent)
            ->assertTableColumnStateSet('working_leads_count', 1, $secondAgent)
            ->assertTableColumnStateSet('closed_percent', '100%', $secondAgent);
    }

    public function test_agent_performance_table_counts_split_sale_volume_for_each_agent(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $firstAgent = User::factory()->create(['name' => 'Ada Agent']);
        $secondAgent = User::factory()->create(['name' => 'Jordan Agent']);
        $sale = Sale::factory()->closed()->withoutAgents()->recycle($this->closedStatus())->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        $sale->agents()->attach([
            $firstAgent->id => [
                'commission_percent' => 50,
                'net_commission' => SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                    50,
                ),
            ],
            $secondAgent->id => [
                'commission_percent' => 50,
                'net_commission' => SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                    50,
                ),
            ],
        ]);

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $firstAgent)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $secondAgent)
            ->assertTableColumnStateSet('credited_volume', '225000.00', $firstAgent)
            ->assertTableColumnStateSet('credited_volume', '225000.00', $secondAgent)
            ->assertSee('Production volume')
            ->assertSee('Credited volume')
            ->assertTableColumnStateSet('brokerage_fee', '250.00', $firstAgent)
            ->assertTableColumnStateSet('brokerage_fee', '250.00', $secondAgent)
            ->assertTableColumnStateSet('net_commission', '6625.00', $firstAgent)
            ->assertTableColumnStateSet('net_commission', '6625.00', $secondAgent);
    }

    public function test_agent_name_links_to_the_closed_sales_list_for_that_agent(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->assertSeeHtml(e($this->agentSalesIndexUrl($agent)));
    }

    public function test_super_admin_can_limit_lead_source_totals_to_one_location(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $closedStatus = $this->closedStatus();
        $miamiLead = Lead::factory()->qualified()->for($zillow, 'source')->recycle($miami)->create();
        $bostonLead = Lead::factory()->qualified()->for($zillow, 'source')->recycle($boston)->create();
        Sale::factory()->closed()->withoutAgents()->for($miamiLead)->recycle($closedStatus)->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        Sale::factory()->closed()->withoutAgents()->for($bostonLead)->recycle($closedStatus)->create([
            'price' => '200000.00',
            'commission_percentage' => '3.0',
        ]);

        Livewire::actingAs($admin)
            ->test(LeadSourcePerformanceTable::class, [
                'pageFilters' => ['location_id' => $miami->id],
            ])
            ->assertCanSeeTableRecords([$zillow])
            ->assertTableColumnStateSet('closed_sales_count', 1, $zillow)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $zillow)
            ->assertTableColumnStateSet('leads_count', 1, $zillow)
            ->assertSeeHtml(e($this->sourceSalesIndexUrl($zillow, $miami)));
    }

    public function test_lead_source_performance_table_shows_each_sources_own_numbers(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $website = LeadSource::factory()->create(['name' => 'Website']);
        $openHouse = LeadSource::factory()->create(['name' => 'Open House']);
        $closedStatus = $this->closedStatus();
        $pendingStatus = $this->pendingStatus();
        $zillowClosedLead = Lead::factory()->qualified()->for($zillow, 'source')->create();
        $zillowPendingLead = Lead::factory()->contacted()->for($zillow, 'source')->create();
        Sale::factory()->closed()->withoutAgents()->for($zillowClosedLead)->recycle($closedStatus)->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        Sale::factory()->pending()->withoutAgents()->for($zillowPendingLead)->recycle($pendingStatus)->create([
            'price' => '300000.00',
            'commission_percentage' => '3.0',
        ]);
        $websiteClosedLead = Lead::factory()->qualified()->for($website, 'source')->create();
        Sale::factory()->closed()->withoutAgents()->for($websiteClosedLead)->recycle($closedStatus)->create([
            'price' => '200000.00',
            'commission_percentage' => '3.0',
        ]);

        Livewire::actingAs($admin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertCanSeeTableRecords([$zillow, $website, $openHouse])
            ->assertTableColumnStateSet('closed_sales_count', 1, $zillow)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $zillow)
            ->assertTableColumnStateSet('gross_commission', '13500.00', $zillow)
            ->assertTableColumnStateSet('pending_sales_count', 1, $zillow)
            ->assertTableColumnStateSet('leads_count', 2, $zillow)
            ->assertTableColumnStateSet('closed_percent', '50%', $zillow)
            ->assertTableColumnStateSet('closed_sales_count', 1, $website)
            ->assertTableColumnStateSet('closed_volume', '200000.00', $website)
            ->assertTableColumnStateSet('gross_commission', '6000.00', $website)
            ->assertTableColumnStateSet('pending_sales_count', 0, $website)
            ->assertTableColumnStateSet('leads_count', 1, $website)
            ->assertTableColumnStateSet('closed_percent', '100%', $website)
            ->assertTableColumnStateSet('closed_sales_count', 0, $openHouse)
            ->assertTableColumnStateSet('closed_volume', '0.00', $openHouse)
            ->assertTableColumnStateSet('gross_commission', '0.00', $openHouse)
            ->assertTableColumnStateSet('pending_sales_count', 0, $openHouse)
            ->assertTableColumnStateSet('leads_count', 0, $openHouse)
            ->assertTableColumnStateSet('closed_percent', '0%', $openHouse);
    }

    public function test_lead_source_performance_table_does_not_include_last_years_closed_sale(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $closedStatus = $this->closedStatus();
        $thisYearLead = Lead::factory()->qualified()->for($zillow, 'source')->create();
        $lastYearLead = Lead::factory()->qualified()->for($zillow, 'source')->create();
        Sale::factory()->closed()->withoutAgents()->for($thisYearLead)->recycle($closedStatus)->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        Sale::factory()->closed()->withoutAgents()->for($lastYearLead)->recycle($closedStatus)->create([
            'price' => '800000.00',
            'commission_percentage' => '3.0',
            'closed_at' => now()->subYear(),
        ]);

        Livewire::actingAs($admin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertTableColumnStateSet('closed_sales_count', 1, $zillow)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $zillow)
            ->assertTableColumnStateSet('gross_commission', '13500.00', $zillow);
    }

    public function test_lead_source_performance_table_counts_a_split_sale_once(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $firstAgent = User::factory()->create();
        $secondAgent = User::factory()->create();
        $lead = Lead::factory()->qualified()->for($zillow, 'source')->create();
        $sale = Sale::factory()->closed()->withoutAgents()->for($lead)->recycle($this->closedStatus())->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        $sale->agents()->attach([
            $firstAgent->id => [
                'commission_percent' => 50,
                'net_commission' => SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                    50,
                ),
            ],
            $secondAgent->id => [
                'commission_percent' => 50,
                'net_commission' => SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                    50,
                ),
            ],
        ]);

        Livewire::actingAs($admin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertTableColumnStateSet('closed_sales_count', 1, $zillow)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $zillow)
            ->assertTableColumnStateSet('gross_commission', '13500.00', $zillow);
    }

    public function test_location_admin_lead_source_table_counts_only_that_locations_sales(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->admin()->for($miami)->create();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $closedStatus = $this->closedStatus();
        $miamiLead = Lead::factory()->qualified()->for($zillow, 'source')->recycle($miami)->create();
        $bostonLead = Lead::factory()->qualified()->for($zillow, 'source')->recycle($boston)->create();
        Sale::factory()->closed()->withoutAgents()->for($miamiLead)->recycle($closedStatus)->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        Sale::factory()->closed()->withoutAgents()->for($bostonLead)->recycle($closedStatus)->create([
            'price' => '200000.00',
            'commission_percentage' => '3.0',
        ]);

        $sql = str_replace(
            ['`', '"'],
            '',
            LeadSource::query()
                ->withCount([
                    'sales as closed_sales_count' => fn (Builder $sales): Builder => $sales->closedInYear(2026)->visibleTo($admin),
                ])
                ->toSql(),
        );

        $this->assertStringContainsString('sales.location_id', $sql);

        Livewire::actingAs($admin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertTableColumnStateSet('closed_sales_count', 1, $zillow)
            ->assertTableColumnStateSet('closed_volume', '450000.00', $zillow);
    }

    public function test_lead_source_name_links_to_the_closed_sales_list_for_that_source(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($admin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertSeeHtml(e($this->sourceSalesIndexUrl($source)));
    }

    public function test_this_month_compares_closed_volume_with_the_same_days_last_month(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $closedStatus = $this->closedStatus();
        Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
            'price' => '100000.00',
            'commission_percentage' => '3.0',
            'closed_at' => '2026-09-02',
        ]);
        Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
            'price' => '200000.00',
            'commission_percentage' => '3.0',
            'closed_at' => '2026-08-02',
        ]);

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class, [
                'pageFilters' => ['period' => AnalyticsPeriod::Month->value],
            ])
            ->assertSee('$100,000.00')
            ->assertDontSee('$200,000.00')
            ->assertSee('Sep 1 – Sep 14, 2026')
            ->assertSee('50% below prior period');
    }

    public function test_last_year_period_includes_last_years_closed_sale(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();

        Sale::factory()->closed()->withoutAgents()->recycle($this->closedStatus())->create([
            'price' => '800000.00',
            'commission_percentage' => '3.0',
            'closed_at' => '2025-06-01',
        ]);

        Livewire::actingAs($admin)
            ->test(FirmSalesStatsOverview::class, [
                'pageFilters' => ['period' => AnalyticsPeriod::LastYear->value],
            ])
            ->assertSee('$800,000.00')
            ->assertSee('Jan 1 – Dec 31, 2025');
    }

    public function test_lost_leads_with_no_prior_period_use_a_neutral_caption(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        Lead::factory()->lost()->create(['created_at' => '2026-03-01']);

        $description = $this->descriptionFor(
            Livewire::actingAs($admin)->test(FirmLeadsStatsOverview::class)->html(),
            'Lost leads',
        );

        $this->assertStringContainsString('No prior-period data', $description);
        $this->assertStringContainsString('M5 12h14', $description);
        $this->assertStringNotContainsString('fi-color-danger', $description);
        $this->assertStringNotContainsString('fi-color-success', $description);
        $this->assertStringNotContainsString('M2.25 18 9 11.25', $description);
        $this->assertStringNotContainsString('M2.25 6 9 12.75', $description);
        $this->assertStringNotContainsString('Up from none', $description);
    }

    public function test_lost_leads_rising_from_a_prior_period_is_marked_worse(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        Lead::factory()->lost()->create(['created_at' => '2026-03-01']);
        Lead::factory()->lost()->create(['created_at' => '2026-04-01']);
        Lead::factory()->lost()->create(['created_at' => '2025-03-01']);

        $html = Livewire::actingAs($admin)->test(FirmLeadsStatsOverview::class)->html();
        $lost = $this->descriptionFor($html, 'Lost leads');
        $total = $this->descriptionFor($html, 'Total leads');

        $this->assertStringContainsString('100% above prior period', $lost);
        $this->assertStringContainsString('fi-color-danger', $lost);
        $this->assertStringContainsString('M2.25 18 9 11.25', $lost);
        $this->assertStringNotContainsString('fi-color-success', $lost);
        $this->assertStringContainsString('100% above prior period', $total);
        $this->assertStringNotContainsString('fi-color-danger', $total);
        $this->assertStringNotContainsString('fi-color-success', $total);
    }

    public function test_lost_leads_falling_from_a_prior_period_is_marked_better(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        Lead::factory()->lost()->create(['created_at' => '2026-03-01']);
        Lead::factory()->lost()->create(['created_at' => '2025-03-01']);
        Lead::factory()->lost()->create(['created_at' => '2025-04-01']);

        $description = $this->descriptionFor(
            Livewire::actingAs($admin)->test(FirmLeadsStatsOverview::class)->html(),
            'Lost leads',
        );

        $this->assertStringContainsString('50% below prior period', $description);
        $this->assertStringContainsString('fi-color-success', $description);
        $this->assertStringContainsString('M2.25 6 9 12.75', $description);
        $this->assertStringNotContainsString('fi-color-danger', $description);
    }

    public function test_lead_stats_ignore_leads_created_before_the_period(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        Lead::factory()->asNew()->create();
        Lead::factory()->lost()->create(['created_at' => '2025-03-01']);

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSeeInOrder([
                'Total leads',
                '1',
                'Lost leads',
                '0',
            ]);
    }

    public function test_last_year_lead_stats_include_leads_created_last_year(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        Lead::factory()->asNew()->create();
        Lead::factory()->lost()->create(['created_at' => '2025-03-01']);

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class, [
                'pageFilters' => ['period' => AnalyticsPeriod::LastYear->value],
            ])
            ->assertSeeInOrder([
                'Total leads',
                '1',
                'Lost leads',
                '1',
            ]);
    }

    public function test_median_days_to_close_uses_sales_closed_in_the_period(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $lead = Lead::factory()->qualified()->create([
            'created_at' => '2026-09-04',
        ]);
        Sale::factory()->closed()->for($lead)->recycle($this->closedStatus())->create([
            'closed_at' => '2026-09-14',
        ]);

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSee('Median days to close')
            ->assertSee('10 days');
    }

    public function test_stale_working_leads_are_untouched_for_14_days(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();
        Lead::factory()->contacted()->create(['created_at' => now()->subDays(20)]);
        Lead::factory()->contacted()->create(['created_at' => now()->subDays(3)]);
        $touched = Lead::factory()->contacted()->create(['created_at' => now()->subDays(30)]);
        Lead::factory()->lost()->create(['created_at' => now()->subDays(40)]);
        LeadActivity::factory()->create([
            'lead_id' => $touched->id,
            'user_id' => $agent->id,
            'type' => LeadActivityType::Call,
            'happened_at' => now()->subDay(),
        ]);

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSeeInOrder([
                'Stale working leads',
                '1',
            ]);
    }

    public function test_closed_volume_chart_compares_each_month_with_last_year(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $closedStatus = $this->closedStatus();
        Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
            'price' => '450000.00',
            'closed_at' => '2026-09-02',
        ]);
        Sale::factory()->closed()->withoutAgents()->recycle($closedStatus)->create([
            'price' => '125000.00',
            'closed_at' => '2025-09-02',
        ]);

        Livewire::actingAs($admin)
            ->test(ClosedVolumeChart::class)
            ->assertSee('Closed volume')
            ->assertSee('450000')
            ->assertSee('125000')
            ->assertSee('2025')
            ->assertSee('2026');
    }

    public function test_pending_pipeline_forecast_chart_buckets_expected_close_volume_by_month(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $pendingStatus = $this->pendingStatus();
        Sale::factory()->pending()->withoutAgents()->recycle($pendingStatus)->create([
            'price' => '300000.00',
            'expected_close_at' => '2026-09-20',
        ]);
        Sale::factory()->pending()->withoutAgents()->recycle($pendingStatus)->create([
            'price' => '150000.00',
            'expected_close_at' => '2026-11-05',
        ]);
        Sale::factory()->pending()->withoutAgents()->recycle($pendingStatus)->create([
            'price' => '999999.00',
            'expected_close_at' => null,
        ]);
        Sale::factory()->closed()->withoutAgents()->recycle($this->closedStatus())->create([
            'price' => '450000.00',
            'closed_at' => '2026-09-02',
            'expected_close_at' => '2026-09-02',
        ]);

        $component = Livewire::actingAs($admin)
            ->test(PendingPipelineForecastChart::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                ],
            ])
            ->assertSee('Pending pipeline forecast');

        $data = invade($component->instance())->getData();

        $this->assertIsArray($data);

        $this->assertSame(
            ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            $data['labels'],
        );
        $this->assertSame(
            [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 300000.0, 0.0, 150000.0, 0.0],
            $data['datasets'][0]['data'],
        );
    }

    public function test_pending_pipeline_forecast_chart_respects_location_filter(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create(['name' => 'Miami Office']);
        $boston = Location::factory()->create(['name' => 'Boston Office']);
        $admin = User::factory()->superAdmin()->create();
        $pendingStatus = $this->pendingStatus();
        Sale::factory()->pending()->withoutAgents()->recycle([$pendingStatus, $miami])->create([
            'price' => '275000.00',
            'expected_close_at' => '2026-10-15',
        ]);
        Sale::factory()->pending()->withoutAgents()->recycle([$pendingStatus, $boston])->create([
            'price' => '480000.00',
            'expected_close_at' => '2026-10-20',
        ]);

        $data = $this->pendingPipelineForecastData($admin, [
            'period' => AnalyticsPeriod::YearToDate->value,
            'location_id' => $miami->id,
        ]);

        $this->assertSame(
            ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            $data['labels'],
        );
        $this->assertSame(
            [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 275000.0, 0.0, 0.0],
            $data['datasets'][0]['data'],
        );
    }

    public function test_office_admin_pending_pipeline_forecast_excludes_another_locations_sale(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->admin()->for($miami)->create();
        $pendingStatus = $this->pendingStatus();
        Sale::factory()->pending()->withoutAgents()->recycle([$pendingStatus, $miami])->create([
            'price' => '275000.00',
            'expected_close_at' => '2026-10-15',
        ]);
        Sale::factory()->pending()->withoutAgents()->recycle([$pendingStatus, $boston])->create([
            'price' => '480000.00',
            'expected_close_at' => '2026-10-20',
        ]);

        $data = $this->pendingPipelineForecastData($admin, [
            'period' => AnalyticsPeriod::YearToDate->value,
        ]);

        $this->assertSame(
            ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
            $data['labels'],
        );
        $this->assertSame(
            [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 275000.0, 0.0, 0.0],
            $data['datasets'][0]['data'],
        );
    }

    public function test_office_comparison_shows_volume_close_rate_and_pending_pipeline(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create(['name' => 'Miami Office']);
        $boston = Location::factory()->create(['name' => 'Boston Office']);
        $admin = User::factory()->superAdmin()->create();
        Sale::factory()->closed()->withoutAgents()->recycle([$this->closedStatus(), $miami])->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);
        Sale::factory()->pending()->withoutAgents()->recycle([$this->pendingStatus(), $boston])->create([
            'price' => '200000.00',
            'commission_percentage' => '3.0',
        ]);

        Livewire::actingAs($admin)
            ->test(LocationPerformanceTable::class)
            ->assertCanSeeTableRecords([$miami, $boston])
            ->assertTableColumnStateSet('closed_volume', '450000.00', $miami)
            ->assertTableColumnStateSet('closed_volume', '0.00', $boston)
            ->assertTableColumnStateSet('pending_volume', '200000.00', $boston)
            ->assertTableColumnStateSet('closed_percent', '100%', $miami)
            ->assertTableColumnStateSet('closed_percent', '0%', $boston);
    }

    public function test_office_comparison_is_hidden_when_a_location_is_selected(): void
    {
        $miami = Location::factory()->create(['name' => 'Miami Office']);
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(Analytics::class)
            ->assertSeeLivewire(LocationPerformanceTable::class)
            ->set('filters.location_id', $miami->id)
            ->assertDontSeeLivewire(LocationPerformanceTable::class);
    }

    public function test_lead_type_table_splits_volume_and_close_rate(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $closedStatus = $this->closedStatus();
        $buyer = Lead::factory()->qualified()->create(['type' => SaleType::Buyer]);
        Lead::factory()->asNew()->create(['type' => SaleType::Buyer]);
        $seller = Lead::factory()->qualified()->create(['type' => SaleType::Seller]);
        Sale::factory()->closed()->withoutAgents()->for($buyer)->recycle($closedStatus)->create([
            'price' => '450000.00',
        ]);
        Sale::factory()->closed()->withoutAgents()->for($seller)->recycle($closedStatus)->create([
            'price' => '200000.00',
        ]);

        Livewire::actingAs($admin)
            ->test(LeadTypePerformanceTable::class)
            ->assertSee('Buyer')
            ->assertSee('Seller')
            ->assertSee('$450,000.00')
            ->assertSee('$200,000.00')
            ->assertTableColumnStateSet('closed_percent', '50%', ['__key' => 'buyer'])
            ->assertTableColumnStateSet('closed_percent', '100%', ['__key' => 'seller']);
    }

    public function test_agent_closed_percent_sorts_highest_first(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $low = User::factory()->create(['name' => 'Low Agent']);
        $high = User::factory()->create(['name' => 'High Agent']);
        $this->assignLead(Lead::factory()->contacted()->create(), $low);
        $this->assignLead(Lead::factory()->contacted()->create(), $low);
        $qualified = $this->assignLead(Lead::factory()->qualified()->create(), $high);
        Sale::factory()->closed()->for($qualified)->recycle($this->closedStatus())->create();

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->sortTable('closed_percent', 'desc')
            ->assertCanSeeTableRecords([$high, $low], inOrder: true);
    }

    public function test_agent_table_counts_outreach_in_the_period_and_overdue_tasks(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $lead = Lead::factory()->contacted()->create();
        $agent = User::factory()->create([
            'name' => 'Ada Agent',
            'location_id' => $lead->location_id,
        ]);
        $this->assignLead($lead, $agent);
        LeadActivity::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => LeadActivityType::Call,
            'happened_at' => '2026-09-10',
        ]);
        LeadActivity::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => LeadActivityType::Note,
            'happened_at' => '2026-09-10',
        ]);
        LeadActivity::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => LeadActivityType::Call,
            'happened_at' => '2025-09-10',
        ]);
        Task::factory()->for($lead)->for($agent)->create([
            'due_at' => '2026-09-01 09:00:00',
        ]);
        Task::factory()->for($lead)->for($agent)->create([
            'due_at' => '2026-09-20 09:00:00',
        ]);

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->assertTableColumnStateSet('activities_count', 1, $agent)
            ->assertTableColumnStateSet('overdue_tasks_count', 1, $agent);
    }

    public function test_office_admin_speed_to_lead_stat_stays_inside_their_office(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $miamiAdmin = User::factory()->admin()->for($miami)->create();
        $miamiAgent = User::factory()->for($miami)->create();
        $bostonAgent = User::factory()->for($boston)->create();
        $this->touchAssignedLead($miamiAgent, '2026-09-14 10:00:00', '2026-09-14 10:04:00');
        $this->touchAssignedLead($bostonAgent, '2026-09-14 10:00:00', '2026-09-14 12:00:00');
        $waiting = Lead::factory()->recycle($miami)->create([
            'assigned_at' => '2026-09-14 11:00:00',
        ]);
        $this->assignLead($waiting, $miamiAgent);
        LeadActivity::factory()->for($waiting)->create([
            'user_id' => null,
            'type' => LeadActivityType::Note,
            'body' => "Inquiry received via Website\n\nHello",
            'happened_at' => '2026-09-14 11:00:00',
        ]);

        Livewire::actingAs($miamiAdmin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSee('Speed to lead')
            ->assertSee('4 min')
            ->assertSee('Median 4 min')
            ->assertSee('1 waiting')
            ->assertDontSee('2 h');
    }

    public function test_super_admin_speed_to_lead_stat_includes_every_office(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $miamiAgent = User::factory()->create();
        $bostonAgent = User::factory()->create();
        $this->touchAssignedLead($miamiAgent, '2026-09-14 10:00:00', '2026-09-14 10:04:00');
        $this->touchAssignedLead($bostonAgent, '2026-09-14 10:00:00', '2026-09-14 12:00:00');

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class)
            ->assertSee('Speed to lead')
            ->assertSee('1 h 2 min')
            ->assertSee('Median 1 h 2 min');
    }

    public function test_speed_to_lead_stat_follows_the_analytics_period(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();
        $this->touchAssignedLead($agent, '2026-09-01 10:00:00', '2026-09-01 10:10:00');
        $this->touchAssignedLead($agent, '2025-06-01 10:00:00', '2025-06-01 10:04:00');

        Livewire::actingAs($admin)
            ->test(FirmLeadsStatsOverview::class, [
                'pageFilters' => ['period' => AnalyticsPeriod::LastYear->value],
            ])
            ->assertSee('Speed to lead')
            ->assertSee('4 min')
            ->assertDontSee('10 min');
    }

    public function test_agent_table_shows_speed_to_lead_for_each_agent_in_one_query(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $fast = User::factory()->create(['name' => 'Fast Agent']);
        $middle = User::factory()->create(['name' => 'Middle Agent']);
        $slow = User::factory()->create(['name' => 'Slow Agent']);
        $this->touchAssignedLead($fast, '2026-09-14 10:00:00', '2026-09-14 10:04:00');
        $this->touchAssignedLead($middle, '2026-09-14 10:00:00', '2026-09-14 10:28:00');
        $this->touchAssignedLead($slow, '2026-09-14 08:00:00', '2026-09-14 09:12:00');

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->assertSee('Speed to lead')
            ->assertSee('Median 4 min')
            ->assertSee('Median 1 h 12 min')
            ->assertTableColumnStateSet('speed_to_lead', '4 min', $fast)
            ->assertTableColumnStateSet('speed_to_lead', '28 min', $middle)
            ->assertTableColumnStateSet('speed_to_lead', '1 h 12 min', $slow)
            ->assertTableColumnStateSet('speed_to_lead', '—', $admin);

        $speedQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'speed_first_touches'))
            ->count();

        $this->assertLessThanOrEqual(2, $speedQueries);
        $this->assertGreaterThan(0, $speedQueries);
    }

    public function test_office_admin_agent_table_shows_only_their_offices_speed(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $miamiAdmin = User::factory()->admin()->for($miami)->create();
        $miamiAgent = User::factory()->for($miami)->create(['name' => 'Mia Agent']);
        $bostonAgent = User::factory()->for($boston)->create(['name' => 'Bea Agent']);
        $this->touchAssignedLead($miamiAgent, '2026-09-14 10:00:00', '2026-09-14 10:04:00');
        $this->touchAssignedLead($bostonAgent, '2026-09-14 10:00:00', '2026-09-14 12:00:00');

        Livewire::actingAs($miamiAdmin)
            ->test(AgentPerformanceTable::class)
            ->assertCanSeeTableRecords([$miamiAgent, $miamiAdmin])
            ->assertCanNotSeeTableRecords([$bostonAgent])
            ->assertTableColumnStateSet('speed_to_lead', '4 min', $miamiAgent)
            ->assertSee('Median 4 min')
            ->assertDontSee('2 h');
    }

    public function test_agent_speed_to_lead_sorts_slowest_response_first(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $fast = User::factory()->create(['name' => 'Fast Agent']);
        $slow = User::factory()->create(['name' => 'Slow Agent']);
        $this->touchAssignedLead($fast, '2026-09-14 10:00:00', '2026-09-14 10:04:00');
        $this->touchAssignedLead($slow, '2026-09-14 08:00:00', '2026-09-14 09:12:00');

        Livewire::actingAs($admin)
            ->test(AgentPerformanceTable::class)
            ->sortTable('speed_to_lead', 'desc')
            ->assertCanSeeTableRecords([$slow, $fast], inOrder: true);
    }

    public function test_office_admin_lead_source_speed_stays_inside_their_office(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $miamiAdmin = User::factory()->admin()->for($miami)->create();
        $miamiAgent = User::factory()->for($miami)->create();
        $bostonAgent = User::factory()->for($boston)->create();
        $website = LeadSource::factory()->create(['name' => 'Website']);
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $this->touchAssignedLead($miamiAgent, '2026-09-14 10:00:00', '2026-09-14 10:04:00', $website, $miami);
        $this->touchAssignedLead($bostonAgent, '2026-09-14 10:00:00', '2026-09-14 12:00:00', $website, $boston);
        $this->touchAssignedLead($miamiAgent, '2026-09-14 08:00:00', '2026-09-14 09:12:00', $zillow, $miami);

        Livewire::actingAs($miamiAdmin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertSee('Speed to lead')
            ->assertSee('Median 4 min')
            ->assertTableColumnStateSet('speed_to_lead', '4 min', $website)
            ->assertTableColumnStateSet('speed_to_lead', '1 h 12 min', $zillow);
    }

    public function test_super_admin_lead_source_speed_includes_every_office(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $miamiAgent = User::factory()->for($miami)->create();
        $bostonAgent = User::factory()->for($boston)->create();
        $website = LeadSource::factory()->create(['name' => 'Website']);
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $this->touchAssignedLead($miamiAgent, '2026-09-14 10:00:00', '2026-09-14 10:04:00', $website, $miami);
        $this->touchAssignedLead($bostonAgent, '2026-09-14 10:00:00', '2026-09-14 12:00:00', $website, $boston);
        $this->touchAssignedLead($miamiAgent, '2026-09-14 08:00:00', '2026-09-14 09:12:00', $zillow, $miami);

        Livewire::actingAs($superAdmin)
            ->test(LeadSourcePerformanceTable::class)
            ->assertTableColumnStateSet('speed_to_lead', '1 h 2 min', $website)
            ->assertTableColumnStateSet('speed_to_lead', '1 h 12 min', $zillow);
    }

    public function test_agent_performance_table_exports_a_csv(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create(['name' => 'Ada Agent']);
        $this->assignAgent(
            Sale::factory()->closed()->withoutAgents()->recycle($this->closedStatus())->create([
                'price' => '450000.00',
                'commission_percentage' => '3.0',
            ]),
            $agent,
        );

        $component = Livewire::actingAs($admin)->test(AgentPerformanceTable::class);
        $component->callAction(TestAction::make('export')->table());

        $component->assertFileDownloaded('agent-performance.csv');

        $content = base64_decode((string) data_get($component->effects, 'download.content'));

        $this->assertStringContainsString('Ada Agent', $content);
        $this->assertStringContainsString('450000.00', $content);
        $this->assertStringContainsString('Production volume', $content);
    }

    public function test_lead_source_table_exports_a_csv(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $admin = User::factory()->superAdmin()->create();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $lead = Lead::factory()->qualified()->for($zillow, 'source')->create();
        Sale::factory()->closed()->withoutAgents()->for($lead)->recycle($this->closedStatus())->create([
            'price' => '450000.00',
            'commission_percentage' => '3.0',
        ]);

        $component = Livewire::actingAs($admin)->test(LeadSourcePerformanceTable::class);
        $component->callAction(TestAction::make('export')->table());

        $component->assertFileDownloaded('lead-sources.csv');

        $content = base64_decode((string) data_get($component->effects, 'download.content'));

        $this->assertStringContainsString('Zillow', $content);
        $this->assertStringContainsString('450000.00', $content);
    }

    private function descriptionFor(string $html, string $label): string
    {
        $labelPosition = strpos($html, $label);

        $this->assertNotFalse($labelPosition, "Missing stat [{$label}].");

        $descriptionPosition = strpos($html, 'fi-wi-stats-overview-stat-description', $labelPosition);

        $this->assertNotFalse($descriptionPosition, "Missing description for [{$label}].");

        $tagStart = strrpos(substr($html, 0, $descriptionPosition), '<div');
        $end = strpos($html, '</div>', $descriptionPosition);

        $this->assertNotFalse($tagStart);
        $this->assertNotFalse($end);

        return substr($html, $tagStart, $end - $tagStart);
    }

    private function assignLead(Lead $lead, User $agent): Lead
    {
        $lead->agents()->attach($agent);

        return $lead;
    }

    private function touchAssignedLead(
        User $agent,
        string $assignedAt,
        string $happenedAt,
        ?LeadSource $source = null,
        ?Location $location = null,
    ): Lead {
        $lead = Lead::factory()
            ->when($source instanceof LeadSource, fn ($factory) => $factory->for($source, 'source'))
            ->recycle($location ?? $agent->location)
            ->create([
                'assigned_at' => $assignedAt,
            ]);
        $this->assignLead($lead, $agent);
        LeadActivity::factory()->for($lead)->for($agent)->create([
            'type' => LeadActivityType::Call,
            'body' => 'Called the lead',
            'happened_at' => $happenedAt,
        ]);

        return $lead;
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

    private function salesIndexUrl(string $tab, ?Location $location = null): string
    {
        $parameters = [
            'tab' => $tab,
        ];

        if ($location instanceof Location) {
            $parameters['filters'] = [
                'location_id' => [
                    'value' => $location->id,
                ],
            ];
        }

        return SaleResource::getUrl('index', $parameters, isAbsolute: false);
    }

    private function agentSalesIndexUrl(User $agent, ?Location $location = null): string
    {
        $filters = [
            'agents' => [
                'value' => $agent->id,
            ],
        ];

        if ($location instanceof Location) {
            $filters['location_id'] = [
                'value' => $location->id,
            ];
        }

        return SaleResource::getUrl('index', [
            'tab' => 'closed',
            'filters' => $filters,
        ], isAbsolute: false);
    }

    private function sourceSalesIndexUrl(LeadSource $source, ?Location $location = null): string
    {
        $filters = [
            'source' => [
                'value' => $source->id,
            ],
        ];

        if ($location instanceof Location) {
            $filters['location_id'] = [
                'value' => $location->id,
            ];
        }

        return SaleResource::getUrl('index', [
            'tab' => 'closed',
            'filters' => $filters,
        ], isAbsolute: false);
    }

    private function leadsIndexUrl(string $tab, ?Location $location = null): string
    {
        $parameters = [
            'tab' => $tab,
        ];

        if ($location instanceof Location) {
            $parameters['filters'] = [
                'location_id' => [
                    'value' => $location->id,
                ],
            ];
        }

        return LeadResource::getUrl('index', $parameters, isAbsolute: false);
    }

    private function closedStatus(): SaleStatus
    {
        return SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
    }

    private function pendingStatus(): SaleStatus
    {
        return SaleStatus::factory()->create([
            'name' => 'Pending',
            'slug' => 'pending',
        ]);
    }

    /**
     * @param  array<string, mixed>  $pageFilters
     * @return array<string, mixed>
     */
    private function pendingPipelineForecastData(User $user, array $pageFilters): array
    {
        $component = Livewire::actingAs($user)
            ->test(PendingPipelineForecastChart::class, [
                'pageFilters' => $pageFilters,
            ]);

        $data = invade($component->instance())->getData();

        $this->assertIsArray($data);

        return $data;
    }
}
