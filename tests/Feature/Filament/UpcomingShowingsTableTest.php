<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Today;
use App\Filament\Widgets\MilestonesDueTable;
use App\Filament\Widgets\UpcomingShowingsTable;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Showing;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UpcomingShowingsTableTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_today_lists_the_viewers_showings_from_earlier_today_through_seven_days(): void
    {
        $this->travelTo('2026-06-15 15:00:00');
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $other = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Casey',
            'last_name' => 'Buyer',
        ]);

        $earlier = Showing::factory()->for($lead)->create([
            'user_id' => $agent->id,
            'starts_at' => '2026-06-15 09:00:00',
        ]);
        $tomorrow = Showing::factory()->for($lead)->create([
            'user_id' => $agent->id,
            'starts_at' => '2026-06-16 11:00:00',
        ]);
        $yesterday = Showing::factory()->for($lead)->create([
            'user_id' => $agent->id,
            'starts_at' => '2026-06-14 11:00:00',
        ]);
        $tooFar = Showing::factory()->for($lead)->create([
            'user_id' => $agent->id,
            'starts_at' => '2026-06-23 11:00:00',
        ]);
        $someoneElse = Showing::factory()->for($lead)->create([
            'user_id' => $other->id,
            'starts_at' => '2026-06-16 12:00:00',
            'address' => '99 Other Agent Way',
        ]);

        $this->actingAs($agent)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSeeLivewire(UpcomingShowingsTable::class)
            ->assertSeeLivewire(MilestonesDueTable::class);

        Livewire::actingAs($agent)
            ->test(UpcomingShowingsTable::class)
            ->assertSee('Casey Buyer')
            ->assertCanSeeTableRecords([$earlier, $tomorrow])
            ->assertCanNotSeeTableRecords([$yesterday, $tooFar, $someoneElse]);
    }
}
