<?php

namespace Tests\Feature\Filament;

use App\Enums\AnalyticsPeriod;
use App\Filament\Pages\CommissionStatements;
use App\Filament\Widgets\CommissionStatementTable;
use App\Mail\CommissionStatementMail;
use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class CommissionStatementsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_commission_statements(): void
    {
        $this->get(CommissionStatements::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_agent_can_view_their_own_statement_page(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $agent = User::factory()->create(['name' => 'Ada Agent']);

        $this->actingAs($agent)
            ->get(CommissionStatements::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSeeLivewire(CommissionStatementTable::class)
            ->assertSee('Year to date')
            ->assertDontSee('All locations');
    }

    public function test_agent_table_only_shows_their_closed_sales_for_the_period(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $partner = User::factory()->for($location)->create(['name' => 'Pat Partner']);
        $closedStatus = $this->closedStatus();

        $ownSale = $this->closedSale($location, $closedStatus, '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($ownSale, $agent, 100);

        $partnerSale = $this->closedSale($location, $closedStatus, '500000.00', '2026-07-01', '200 Partner St');
        $this->assignAgent($partnerSale, $partner, 100);

        $oldSale = $this->closedSale($location, $closedStatus, '300000.00', '2025-06-01', '300 Old St');
        $this->assignAgent($oldSale, $agent, 100);

        $ownLine = SaleUser::query()->where('sale_id', $ownSale->id)->where('user_id', $agent->id)->firstOrFail();

        Livewire::actingAs($agent)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $agent->id,
                ],
            ])
            ->assertCanSeeTableRecords([$ownLine])
            ->assertSee('100 Own St')
            ->assertDontSee('200 Partner St')
            ->assertDontSee('300 Old St')
            ->assertActionHidden(TestAction::make('email')->table())
            ->assertActionVisible(TestAction::make('export')->table());
    }

    public function test_broker_statement_includes_their_own_split_and_can_be_emailed(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create(['name' => 'Miami Office']);
        $broker = User::factory()->broker()->create(['name' => 'Riley Broker']);
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $closed = $this->closedStatus();
        $ownSale = $this->closedSale($location, $closed, '400000.00', '2026-06-01', '18 Broker Lane');
        $this->assignAgent($ownSale, $broker, 100);
        $agentSale = $this->closedSale($location, $closed, '500000.00', '2026-07-01', '100 Agent St');
        $this->assignAgent($agentSale, $agent, 100);
        $ownLine = SaleUser::query()->where('sale_id', $ownSale->id)->where('user_id', $broker->id)->firstOrFail();

        Livewire::actingAs($broker)
            ->test(CommissionStatements::class)
            ->assertSee('All locations')
            ->assertSee('Miami Office')
            ->assertSee('Riley Broker');

        Livewire::actingAs($broker)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $broker->id,
                ],
            ])
            ->assertCanSeeTableRecords([$ownLine])
            ->assertSee('18 Broker Lane')
            ->assertDontSee('100 Agent St')
            ->assertActionVisible(TestAction::make('export')->table())
            ->assertActionVisible(TestAction::make('email')->table());
    }

    public function test_admin_can_view_another_agents_statement_in_their_office(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $sale = $this->closedSale($location, $this->closedStatus(), '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($sale, $agent, 100);
        $line = SaleUser::query()->where('sale_id', $sale->id)->where('user_id', $agent->id)->firstOrFail();

        Livewire::actingAs($admin)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $agent->id,
                ],
            ])
            ->assertCanSeeTableRecords([$line])
            ->assertSee('Commission statement · Ada Agent')
            ->assertTableColumnStateSet('gross_share', '12000.00', $line)
            ->assertTableColumnStateSet('fee_share', '250.00', $line)
            ->assertTableColumnStateSet('net_commission', '11750.00', $line);
    }

    public function test_admin_cannot_view_an_agent_from_another_office(): void
    {
        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->admin()->for($miami)->create();
        $bostonAgent = User::factory()->for($boston)->create();
        $sale = $this->closedSale($boston, $this->closedStatus(), '400000.00', '2026-06-01');
        $this->assignAgent($sale, $bostonAgent, 100);

        Livewire::actingAs($admin)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $bostonAgent->id,
                ],
            ])
            ->assertCanNotSeeTableRecords(
                SaleUser::query()->where('user_id', $bostonAgent->id)->get(),
            );
    }

    public function test_super_admin_sees_location_and_agent_filters(): void
    {
        $miami = Location::factory()->create(['name' => 'Miami Office']);
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(CommissionStatements::class)
            ->assertSee('All locations')
            ->assertSee($miami->name)
            ->assertSee('Agent')
            ->assertSee('Select an agent')
            ->assertSee('This month')
            ->assertSee('Year to date');
    }

    public function test_super_admin_without_a_selected_agent_sees_an_empty_statement(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create(['name' => 'Sam Super']);
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $closedStatus = $this->closedStatus();

        $agentSale = $this->closedSale($location, $closedStatus, '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($agentSale, $agent, 100);
        $superAdminSale = $this->closedSale($location, $closedStatus, '250000.00', '2026-07-01', '900 Super St');
        $this->assignAgent($superAdminSale, $superAdmin, 100);

        $agentLine = SaleUser::query()->where('sale_id', $agentSale->id)->where('user_id', $agent->id)->firstOrFail();
        $superAdminLine = SaleUser::query()->where('sale_id', $superAdminSale->id)->where('user_id', $superAdmin->id)->firstOrFail();

        $page = Livewire::actingAs($superAdmin)->test(CommissionStatements::class);

        $page->assertSetStrict('filters.agent_id', null);
        $this->assertNull($page->instance()->selectedAgent());

        Livewire::actingAs($superAdmin)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => $page->get('filters'),
            ])
            ->assertSee('Select an agent to view their commission statement')
            ->assertDontSee('Commission statement · Sam Super')
            ->assertDontSee('100 Own St')
            ->assertDontSee('900 Super St')
            ->assertCountTableRecords(0)
            ->assertCanNotSeeTableRecords([$agentLine, $superAdminLine])
            ->assertActionHidden(TestAction::make('export')->table())
            ->assertActionHidden(TestAction::make('email')->table());
    }

    public function test_super_admin_sees_an_agents_lines_after_selecting_them(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create(['name' => 'Sam Super']);
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $partner = User::factory()->for($location)->create(['name' => 'Pat Partner']);
        $closedStatus = $this->closedStatus();

        $agentSale = $this->closedSale($location, $closedStatus, '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($agentSale, $agent, 100);
        $partnerSale = $this->closedSale($location, $closedStatus, '500000.00', '2026-07-01', '200 Partner St');
        $this->assignAgent($partnerSale, $partner, 100);
        $superAdminSale = $this->closedSale($location, $closedStatus, '250000.00', '2026-08-01', '900 Super St');
        $this->assignAgent($superAdminSale, $superAdmin, 100);

        $line = SaleUser::query()->where('sale_id', $agentSale->id)->where('user_id', $agent->id)->firstOrFail();

        $page = Livewire::actingAs($superAdmin)
            ->test(CommissionStatements::class)
            ->set('filters.agent_id', $agent->id);

        $this->assertSame($agent->id, $page->instance()->selectedAgent()?->id);

        Livewire::actingAs($superAdmin)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => $page->get('filters'),
            ])
            ->assertCanSeeTableRecords([$line])
            ->assertSee('100 Own St')
            ->assertSee('Commission statement · Ada Agent')
            ->assertDontSee('200 Partner St')
            ->assertDontSee('900 Super St')
            ->assertDontSee('Select an agent to view their commission statement')
            ->assertActionVisible(TestAction::make('export')->table())
            ->assertActionVisible(TestAction::make('email')->table());
    }

    public function test_office_admin_statement_defaults_to_their_own_lines(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create(['name' => 'Olivia Office']);
        $sale = $this->closedSale($location, $this->closedStatus(), '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($sale, $admin, 100);
        $line = SaleUser::query()->where('sale_id', $sale->id)->where('user_id', $admin->id)->firstOrFail();

        $page = Livewire::actingAs($admin)->test(CommissionStatements::class);

        $page->assertSet('filters.agent_id', $admin->id);
        $this->assertSame($admin->id, $page->instance()->selectedAgent()?->id);

        Livewire::actingAs($admin)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                ],
            ])
            ->assertCanSeeTableRecords([$line])
            ->assertSee('100 Own St')
            ->assertSee('Commission statement · Olivia Office')
            ->assertDontSee('Select an agent to view their commission statement')
            ->assertActionVisible(TestAction::make('export')->table())
            ->assertActionVisible(TestAction::make('email')->table());
    }

    public function test_statement_exports_a_csv(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $sale = $this->closedSale($location, $this->closedStatus(), '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($sale, $agent, 100);

        $component = Livewire::actingAs($agent)->test(CommissionStatementTable::class, [
            'pageFilters' => [
                'period' => AnalyticsPeriod::YearToDate->value,
                'agent_id' => $agent->id,
            ],
        ]);
        $component->callAction(TestAction::make('export')->table());

        $component->assertFileDownloaded('commission-statement-ada-agent-ytd.csv');

        $content = base64_decode((string) data_get($component->effects, 'download.content'));

        $this->assertStringContainsString('100 Own St', $content);
        $this->assertStringContainsString('12000.00', $content);
        $this->assertStringContainsString('Net commission', $content);
        $this->assertStringContainsString('Totals', $content);
    }

    public function test_statement_can_be_emailed_to_the_agent(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        Mail::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create([
            'name' => 'Ada Agent',
            'email' => 'ada@example.com',
        ]);
        $sale = $this->closedSale($location, $this->closedStatus(), '400000.00', '2026-06-01', '100 Own St');
        $this->assignAgent($sale, $agent, 100);

        Livewire::actingAs($admin)
            ->test(CommissionStatementTable::class, [
                'pageFilters' => [
                    'period' => AnalyticsPeriod::YearToDate->value,
                    'agent_id' => $agent->id,
                ],
            ])
            ->callAction(TestAction::make('email')->table());

        Mail::assertQueued(CommissionStatementMail::class, function (CommissionStatementMail $mail) use ($agent): bool {
            return $mail->hasTo($agent->email)
                && $mail->agent->is($agent)
                && $mail->period === AnalyticsPeriod::YearToDate
                && $mail->saleCount === 1
                && $mail->totals['net'] === '11750.00'
                && str_contains($mail->csvContents, '100 Own St');
        });
    }

    private function closedSale(
        Location $location,
        SaleStatus $status,
        string $price,
        string $closedAt,
        string $streetAddress = '123 Main St',
    ): Sale {
        return Sale::factory()->closed()->withoutAgents()->recycle([$status, $location])->create([
            'price' => $price,
            'commission_percentage' => '3.0',
            'closed_at' => $closedAt,
            'street_address' => $streetAddress,
        ]);
    }

    private function assignAgent(Sale $sale, User $agent, int $percent = 100): Sale
    {
        $sale->agents()->attach($agent, [
            'commission_percent' => $percent,
            'net_commission' => SaleUser::netCommissionFor(
                Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                $percent,
            ),
        ]);

        return $sale;
    }

    private function closedStatus(): SaleStatus
    {
        return SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
    }
}
