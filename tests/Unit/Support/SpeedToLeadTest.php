<?php

namespace Tests\Unit\Support;

use App\Enums\AnalyticsPeriod;
use App\Enums\LeadActivityType;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\Location;
use App\Models\User;
use App\Support\SpeedToLead;
use App\Support\SpeedToLeadSummary;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SpeedToLeadTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_summary_averages_minutes_from_assignment_to_the_first_qualifying_activity(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent, $source] = $this->office();
        $other = User::factory()->for($location)->create();

        $fourMinutes = $this->assignedLead($location, $source, $agent, '2026-09-14 10:00:00');
        $this->activity($fourMinutes, $agent, '2026-09-14 09:50:00', 'Called before assignment');
        $this->activity($fourMinutes, $agent, '2026-09-14 10:01:00', "Inquiry received via Website\n\nJust listed.");
        $this->activity($fourMinutes, $other, '2026-09-14 10:02:00', 'Not my lead');
        $this->activity($fourMinutes, $agent, '2026-09-14 10:04:00', 'Called the lead');
        $this->activity($fourMinutes, $agent, '2026-09-14 11:00:00', 'Called again');

        $tenMinutes = $this->assignedLead($location, $source, $agent, '2026-09-14 09:00:00');
        $this->activity($tenMinutes, $agent, '2026-09-14 09:10:00', 'Noted the budget', LeadActivityType::Note);

        $seventyTwoMinutes = $this->assignedLead($location, $source, $agent, '2026-09-14 08:00:00');
        $this->activity($seventyTwoMinutes, $agent, '2026-09-14 09:12:00', 'Left a voicemail');

        $summary = $this->summaryFor($admin);

        $this->assertSame(3, $summary->touchedCount);
        $this->assertSame(0, $summary->waitingCount);
        $this->assertEqualsWithDelta(86 / 3, $summary->averageMinutes, 0.00001);
        $this->assertSame(10.0, $summary->medianMinutes);
        $this->assertSame('29 min', $summary->formattedAverage());
        $this->assertSame('10 min', $summary->formattedMedian());
        $this->assertSame(3, $this->summaryForAgent($admin, $agent)->touchedCount);
    }

    public function test_summary_still_includes_a_teammates_lead_when_agents_see_only_their_own(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent, $source] = $this->office();
        $location->update(['agents_see_own_leads_only' => true]);
        $teammate = User::factory()->for($location)->create();
        $lead = $this->assignedLead($location, $source, $teammate, '2026-09-14 10:00:00');
        $this->activity($lead, $teammate, '2026-09-14 10:12:00', 'Called the lead');

        $this->assertSame(1, $this->summaryFor($admin)->touchedCount);
        $this->assertSame(0, $this->summaryFor($agent)->touchedCount);
    }

    public function test_partial_minutes_are_truncated(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent, $source] = $this->office();
        $lead = $this->assignedLead($location, $source, $agent, '2026-09-14 10:00:00');
        $this->activity($lead, $agent, '2026-09-14 10:01:30', 'Called the lead');

        $summary = $this->summaryFor($admin);

        $this->assertSame(1.0, $summary->averageMinutes);
        $this->assertSame('1 min', $summary->formattedAverage());
    }

    public function test_summary_excludes_unassigned_leads_intake_notes_and_other_agents(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent, $source] = $this->office();
        $other = User::factory()->for($location)->create();

        $qualifying = $this->assignedLead($location, $source, $agent, '2026-09-14 10:00:00');
        $this->activity($qualifying, $agent, '2026-09-14 10:15:00', 'Called the lead');

        $unassigned = Lead::factory()->for($source, 'source')->recycle($location)->create([
            'assigned_at' => null,
        ]);
        $unassigned->agents()->attach($agent);
        $this->activity($unassigned, $agent, '2026-09-14 10:05:00', 'Called the lead');

        $intakeOnly = $this->assignedLead($location, $source, $agent, '2026-09-14 11:00:00');
        $this->activity($intakeOnly, null, '2026-09-14 11:00:00', "Inquiry received via Website\n\nHello");

        $otherAgentOnly = $this->assignedLead($location, $source, $agent, '2026-09-14 11:30:00');
        $this->activity($otherAgentOnly, $other, '2026-09-14 11:32:00', 'Jumped the queue');

        $beforeAssignment = $this->assignedLead($location, $source, $agent, '2026-09-14 12:00:00');
        $this->activity($beforeAssignment, $agent, '2026-09-14 11:30:00', 'Called too early');

        $summary = $this->summaryFor($admin);

        $this->assertSame(1, $summary->touchedCount);
        $this->assertSame(3, $summary->waitingCount);
        $this->assertSame(15.0, $summary->averageMinutes);
        $this->assertSame(15.0, $summary->medianMinutes);
    }

    public function test_a_shared_lead_counts_once_and_for_every_assigned_agent(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $firstAgent, $source] = $this->office();
        $secondAgent = User::factory()->for($location)->create();
        $lead = $this->assignedLead($location, $source, $firstAgent, '2026-09-14 10:00:00');
        $lead->agents()->attach($secondAgent);
        $this->activity($lead, $secondAgent, '2026-09-14 10:04:00', 'Called the lead');
        $this->activity($lead, $firstAgent, '2026-09-14 10:20:00', 'Followed up');

        $summary = $this->summaryFor($admin);
        $first = $this->summaryForAgent($admin, $firstAgent);
        $second = $this->summaryForAgent($admin, $secondAgent);

        $this->assertSame(1, $summary->touchedCount);
        $this->assertSame(4.0, $summary->averageMinutes);
        $this->assertSame(1, $first->touchedCount);
        $this->assertSame(4.0, $first->averageMinutes);
        $this->assertSame(1, $second->touchedCount);
        $this->assertSame(4.0, $second->averageMinutes);
        $this->assertSame(1, app(SpeedToLead::class)->bySource($admin, null, AnalyticsPeriod::YearToDate)[$source->id]->touchedCount);
    }

    public function test_by_source_splits_minutes_for_each_lead_source(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent] = $this->office();
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $website = LeadSource::factory()->create(['name' => 'Website']);

        $this->activity(
            $this->assignedLead($location, $zillow, $agent, '2026-09-14 10:00:00'),
            $agent,
            '2026-09-14 10:04:00',
            'Called the lead',
        );
        $this->activity(
            $this->assignedLead($location, $zillow, $agent, '2026-09-14 09:00:00'),
            $agent,
            '2026-09-14 09:10:00',
            'Called the lead',
        );
        $this->activity(
            $this->assignedLead($location, $website, $agent, '2026-09-14 08:00:00'),
            $agent,
            '2026-09-14 09:12:00',
            'Called the lead',
        );

        $bySource = app(SpeedToLead::class)->bySource($admin, null, AnalyticsPeriod::YearToDate);

        $this->assertSame(2, $bySource[$zillow->id]->touchedCount);
        $this->assertSame(7.0, $bySource[$zillow->id]->averageMinutes);
        $this->assertSame(7.0, $bySource[$zillow->id]->medianMinutes);
        $this->assertSame(1, $bySource[$website->id]->touchedCount);
        $this->assertSame(72.0, $bySource[$website->id]->averageMinutes);
        $this->assertSame('1 h 12 min', $bySource[$website->id]->formattedAverage());
    }

    public function test_office_admin_summary_excludes_another_office(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$miami, $miamiAdmin, $miamiAgent, $source] = $this->office();
        $boston = Location::factory()->create();
        $bostonAgent = User::factory()->for($boston)->create();
        $this->activity(
            $this->assignedLead($miami, $source, $miamiAgent, '2026-09-14 10:00:00'),
            $miamiAgent,
            '2026-09-14 10:04:00',
            'Called the lead',
        );
        $this->activity(
            $this->assignedLead($boston, $source, $bostonAgent, '2026-09-14 10:00:00'),
            $bostonAgent,
            '2026-09-14 12:00:00',
            'Called the lead',
        );

        $summary = $this->summaryFor($miamiAdmin);

        $this->assertSame(1, $summary->touchedCount);
        $this->assertSame(4.0, $summary->averageMinutes);
        $this->assertSame(4.0, $this->summaryForAgent($miamiAdmin, $miamiAgent)->averageMinutes);
        $this->assertSame(0, $this->summaryForAgent($miamiAdmin, $bostonAgent)->touchedCount);
    }

    public function test_super_admin_summary_includes_every_office_until_a_location_is_selected(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$miami, , $miamiAgent, $source] = $this->office();
        $boston = Location::factory()->create();
        $bostonAgent = User::factory()->for($boston)->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $this->activity(
            $this->assignedLead($miami, $source, $miamiAgent, '2026-09-14 10:00:00'),
            $miamiAgent,
            '2026-09-14 10:04:00',
            'Called the lead',
        );
        $this->activity(
            $this->assignedLead($boston, $source, $bostonAgent, '2026-09-14 10:00:00'),
            $bostonAgent,
            '2026-09-14 12:00:00',
            'Called the lead',
        );

        $firm = $this->summaryFor($superAdmin);
        $miamiOnly = $this->summaryFor($superAdmin, $miami->id);

        $this->assertSame(2, $firm->touchedCount);
        $this->assertSame(62.0, $firm->averageMinutes);
        $this->assertSame(62.0, $firm->medianMinutes);
        $this->assertSame('1 h 2 min', $firm->formattedAverage());
        $this->assertSame(1, $miamiOnly->touchedCount);
        $this->assertSame(4.0, $miamiOnly->averageMinutes);
    }

    public function test_summary_follows_the_selected_analytics_period(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent, $source] = $this->office();
        $this->activity(
            $this->assignedLead($location, $source, $agent, '2026-09-01 10:00:00'),
            $agent,
            '2026-09-01 10:10:00',
            'Called the lead',
        );
        $this->activity(
            $this->assignedLead($location, $source, $agent, '2025-06-01 10:00:00'),
            $agent,
            '2025-06-01 10:04:00',
            'Called the lead',
        );

        $yearToDate = $this->summaryFor($admin);
        $lastYear = $this->summaryFor($admin, null, AnalyticsPeriod::LastYear);

        $this->assertSame(1, $yearToDate->touchedCount);
        $this->assertSame(10.0, $yearToDate->averageMinutes);
        $this->assertSame(1, $lastYear->touchedCount);
        $this->assertSame(4.0, $lastYear->averageMinutes);
    }

    public function test_even_counts_use_the_mean_of_the_two_middle_minutes(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        [$location, $admin, $agent, $source] = $this->office();
        $this->activity(
            $this->assignedLead($location, $source, $agent, '2026-09-14 10:00:00'),
            $agent,
            '2026-09-14 10:04:00',
            'Called the lead',
        );
        $this->activity(
            $this->assignedLead($location, $source, $agent, '2026-09-14 08:00:00'),
            $agent,
            '2026-09-14 09:12:00',
            'Called the lead',
        );

        $summary = $this->summaryFor($admin);

        $this->assertSame(2, $summary->touchedCount);
        $this->assertSame(38.0, $summary->averageMinutes);
        $this->assertSame(38.0, $summary->medianMinutes);
    }

    /**
     * @return array<string, array{0: ?float, 1: string}>
     */
    public static function formattedMinutes(): array
    {
        return [
            'empty' => [null, '—'],
            'zero' => [0.0, '0 min'],
            'minutes' => [4.0, '4 min'],
            'rounds half up' => [4.5, '5 min'],
            'exact hour' => [60.0, '1 h'],
            'hours and minutes' => [72.0, '1 h 12 min'],
            'two and a half hours' => [150.2, '2 h 30 min'],
        ];
    }

    #[DataProvider('formattedMinutes')]
    public function test_format_minutes_reads_in_hours_and_minutes(?float $minutes, string $formatted): void
    {
        $this->assertSame($formatted, SpeedToLead::formatMinutes($minutes));
    }

    /**
     * @return array{0: Location, 1: User, 2: User, 3: LeadSource}
     */
    private function office(): array
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $source = LeadSource::factory()->create();

        return [$location, $admin, $agent, $source];
    }

    private function assignedLead(Location $location, LeadSource $source, User $agent, string $assignedAt): Lead
    {
        $lead = Lead::factory()->for($source, 'source')->recycle($location)->create([
            'assigned_at' => $assignedAt,
        ]);
        $lead->agents()->attach($agent);

        return $lead;
    }

    private function activity(
        Lead $lead,
        ?User $user,
        string $happenedAt,
        string $body,
        LeadActivityType $type = LeadActivityType::Call,
    ): LeadActivity {
        return LeadActivity::factory()->for($lead)->create([
            'user_id' => $user?->id,
            'type' => $type,
            'body' => $body,
            'happened_at' => $happenedAt,
        ]);
    }

    private function summaryFor(
        User $viewer,
        ?int $locationId = null,
        AnalyticsPeriod $period = AnalyticsPeriod::YearToDate,
    ): SpeedToLeadSummary {
        return app(SpeedToLead::class)->summary($viewer, $locationId, $period);
    }

    private function summaryForAgent(User $viewer, User $agent): SpeedToLeadSummary
    {
        return app(SpeedToLead::class)->byAgent($viewer, null, AnalyticsPeriod::YearToDate)[$agent->id]
            ?? SpeedToLeadSummary::empty();
    }
}
