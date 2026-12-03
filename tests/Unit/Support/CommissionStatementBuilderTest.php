<?php

namespace Tests\Unit\Support;

use App\Enums\AnalyticsPeriod;
use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\User;
use App\Support\CommissionStatementBuilder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class CommissionStatementBuilderTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_lines_include_gross_fee_and_net_shares_for_the_agent(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $viewer = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $sale = Sale::factory()->closed()->withoutAgents()->recycle([$this->closedStatus(), $location])->create([
            'price' => '400000.00',
            'commission_percentage' => '3.0',
            'closed_at' => '2026-06-01',
        ]);
        $this->assignAgent($sale, $agent, 50);

        $lines = app(CommissionStatementBuilder::class)->lines(
            $viewer,
            $agent,
            AnalyticsPeriod::YearToDate,
        );

        $this->assertCount(1, $lines);

        $line = $lines->first();
        $this->assertSame(50, $line->commission_percent);
        $this->assertSame('6000.00', $line->grossCommissionShare());
        $this->assertSame('125.00', $line->brokerageFeeShare());
        $this->assertSame('5875.00', (string) $line->net_commission);
    }

    public function test_agent_cannot_access_another_agents_statement(): void
    {
        $location = Location::factory()->create();
        $viewer = User::factory()->for($location)->create();
        $other = User::factory()->for($location)->create();

        $this->assertFalse(
            app(CommissionStatementBuilder::class)->viewerCanAccessAgent($viewer, $other),
        );
    }

    public function test_csv_contents_include_totals_row(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $sale = Sale::factory()->closed()->withoutAgents()->recycle([$this->closedStatus(), $location])->create([
            'price' => '400000.00',
            'commission_percentage' => '3.0',
            'closed_at' => '2026-06-01',
            'street_address' => '123 Main St',
        ]);
        $this->assignAgent($sale, $agent, 100);

        $builder = app(CommissionStatementBuilder::class);
        $lines = $builder->lines($admin, $agent, AnalyticsPeriod::YearToDate);
        $csv = $builder->csvContents($lines);

        $this->assertStringContainsString('123 Main St', $csv);
        $this->assertStringContainsString('12000.00', $csv);
        $this->assertStringContainsString('250.00', $csv);
        $this->assertStringContainsString('11750.00', $csv);
        $this->assertStringContainsString('Totals', $csv);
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
