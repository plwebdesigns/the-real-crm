<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\Today;
use App\Filament\Widgets\AssignedLeadsTable;
use App\Filament\Widgets\MyTasksTable;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use Filament\Pages\Dashboard;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TodayTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_today(): void
    {
        $this->get(Today::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_agent_can_view_today_with_due_tasks_and_stale_leads_widgets(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSee('Today')
            ->assertSeeLivewire(MyTasksTable::class)
            ->assertSeeLivewire(AssignedLeadsTable::class);

        Livewire::actingAs($agent)
            ->test(Today::class)
            ->assertSee('Due today')
            ->assertSee('Stale leads')
            ->assertDontSee('My tasks')
            ->assertDontSee('My leads');
    }

    public function test_office_admin_can_view_today(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSee('Today');
    }

    public function test_super_admin_cannot_access_today(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_super_admin_navigation_hides_today(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $html = $this->actingAs($admin)
            ->get(Analytics::getUrl(isAbsolute: false))
            ->assertOk()
            ->getContent();

        $this->assertDoesNotMatchRegularExpression(
            '/fi-sidebar-item-label\b[^>]*>\s*Today\s*</s',
            $html,
        );
    }

    public function test_personal_dashboard_keeps_full_task_and_lead_widgets(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(Dashboard::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSeeLivewire(MyTasksTable::class)
            ->assertSeeLivewire(AssignedLeadsTable::class);

        Livewire::actingAs($agent)
            ->test(MyTasksTable::class)
            ->assertSee('My tasks')
            ->assertDontSee('Due today');

        Livewire::actingAs($agent)
            ->test(AssignedLeadsTable::class)
            ->assertSee('My leads')
            ->assertDontSee('Stale leads');
    }

    public function test_due_today_widget_lists_overdue_and_today_tasks_only(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        Task::factory()->for($lead)->for($agent)->create([
            'notes' => 'Overdue follow-up call.',
            'due_at' => '2026-09-13 09:00:00',
        ]);
        Task::factory()->for($lead)->for($agent)->create([
            'notes' => 'Due later today.',
            'due_at' => '2026-09-14 18:00:00',
        ]);
        Task::factory()->for($lead)->for($agent)->create([
            'notes' => 'Due tomorrow.',
            'due_at' => '2026-09-15 10:00:00',
        ]);
        Task::factory()->for($lead)->for($agent)->completed()->create([
            'notes' => 'Already finished today.',
            'due_at' => '2026-09-14 08:00:00',
        ]);

        Livewire::actingAs($agent)
            ->test(MyTasksTable::class, ['dueThroughToday' => true])
            ->assertSee('Due today')
            ->assertSee('Overdue follow-up call.')
            ->assertSee('Due later today.')
            ->assertDontSee('Due tomorrow.')
            ->assertDontSee('Already finished today.');
    }

    public function test_stale_leads_widget_lists_only_stale_assigned_working_leads(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $agent = User::factory()->create();
        $otherAgent = User::factory()->create();
        $staleLead = Lead::factory()->contacted()->create([
            'first_name' => 'Stale',
            'last_name' => 'Seller',
            'created_at' => now()->subDays(20),
        ]);
        $freshLead = Lead::factory()->contacted()->create([
            'first_name' => 'Fresh',
            'last_name' => 'Buyer',
            'created_at' => now()->subDays(3),
        ]);
        $otherStaleLead = Lead::factory()->contacted()->create([
            'first_name' => 'Other',
            'last_name' => 'Office',
            'created_at' => now()->subDays(20),
        ]);
        $staleLead->agents()->attach($agent);
        $freshLead->agents()->attach($agent);
        $otherStaleLead->agents()->attach($otherAgent);

        Livewire::actingAs($agent)
            ->test(AssignedLeadsTable::class, ['onlyStale' => true])
            ->assertSee('Stale leads')
            ->assertTableColumnExists('location', function (TextColumn $column): bool {
                return $column->getLabel() === 'Property location';
            })
            ->assertCanSeeTableRecords([$staleLead])
            ->assertCanNotSeeTableRecords([$freshLead, $otherStaleLead]);
    }
}
