<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\EditProfile;
use App\Filament\Pages\Leaderboard;
use App\Filament\Pages\Today;
use App\Filament\Resources\ActionPlans\ActionPlanResource;
use App\Filament\Resources\IntakeEndpoints\IntakeEndpointResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\LeadStatuses\LeadStatusResource;
use App\Filament\Resources\LeadStatuses\Pages\ManageLeadStatuses;
use App\Filament\Resources\Locations\LocationResource;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\ActionPlan;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BrokerAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_broker_login_lands_on_analytics_and_hides_today_and_the_dashboard(): void
    {
        $broker = User::factory()->broker()->create();

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $broker->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect(Analytics::getUrl());

        $this->actingAs($broker)
            ->get(Dashboard::getUrl(isAbsolute: false))
            ->assertRedirect(Analytics::getUrl());

        $this->actingAs($broker)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertForbidden();

        $html = $this->actingAs($broker)
            ->get(Analytics::getUrl(isAbsolute: false))
            ->assertOk()
            ->getContent();

        $this->assertDoesNotMatchRegularExpression(
            '/fi-sidebar-item-label\b[^>]*>\s*Today\s*</s',
            (string) $html,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/fi-sidebar-item-label\b[^>]*>\s*Dashboard\s*</s',
            (string) $html,
        );
    }

    public function test_broker_sees_location_filters_on_analytics_and_the_leaderboard(): void
    {
        $office = Location::factory()->create(['name' => 'Miami Office']);
        $broker = User::factory()->broker()->create();

        Livewire::actingAs($broker)
            ->test(Analytics::class)
            ->assertOk()
            ->assertSee('All locations')
            ->assertSee($office->name);

        Livewire::actingAs($broker)
            ->test(Leaderboard::class)
            ->assertOk()
            ->assertSee('All locations')
            ->assertSee($office->name);
    }

    public function test_broker_is_forbidden_on_create_and_edit_for_firm_records(): void
    {
        $broker = User::factory()->broker()->create();
        $lead = Lead::factory()->create();
        $sale = Sale::factory()->create();
        $task = Task::factory()->create();
        $plan = ActionPlan::factory()->create();
        $endpoint = IntakeEndpoint::factory()->create();
        $agent = User::factory()->create();

        $pages = [
            [LeadResource::class, $lead],
            [SaleResource::class, $sale],
            [TaskResource::class, $task],
            [ActionPlanResource::class, $plan],
            [IntakeEndpointResource::class, $endpoint],
            [UserResource::class, $agent],
        ];

        foreach ($pages as [$resource, $record]) {
            $this->actingAs($broker)
                ->get($resource::getUrl('index', isAbsolute: false))
                ->assertOk();

            $this->actingAs($broker)
                ->get($resource::getUrl('create', isAbsolute: false))
                ->assertForbidden();

            $this->actingAs($broker)
                ->get($resource::getUrl('edit', ['record' => $record], isAbsolute: false))
                ->assertForbidden();
        }
    }

    public function test_broker_can_view_lookups_and_locations_without_a_create_action(): void
    {
        $broker = User::factory()->broker()->create();

        $this->actingAs($broker)
            ->get(LeadStatusResource::getUrl(isAbsolute: false))
            ->assertOk();

        Livewire::actingAs($broker)
            ->test(ManageLeadStatuses::class)
            ->assertActionHidden('create');

        $this->actingAs($broker)
            ->get(LocationResource::getUrl(isAbsolute: false))
            ->assertOk();

        Livewire::actingAs($broker)
            ->test(ManageLocations::class)
            ->assertActionHidden('create')
            ->assertTableActionHidden('edit', Location::factory()->create());
    }

    public function test_broker_intake_list_does_not_show_the_secret(): void
    {
        $broker = User::factory()->broker()->create();
        $secret = 'broker-must-not-see-this-secret';
        $endpoint = IntakeEndpoint::factory()->create(['name' => 'Website intake']);
        $endpoint->issueSecret($secret);

        $html = $this->actingAs($broker)
            ->get(IntakeEndpointResource::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSee('Website intake')
            ->assertDontSee('Rotate secret')
            ->assertDontSee($secret)
            ->getContent();

        $this->assertStringNotContainsString($secret, (string) $html);

        $this->actingAs($broker)
            ->get(IntakeEndpointResource::getUrl('edit', ['record' => $endpoint], isAbsolute: false))
            ->assertForbidden();
    }

    public function test_broker_can_edit_their_own_profile_and_cannot_change_their_role(): void
    {
        $broker = User::factory()->broker()->create([
            'receives_task_reminder_emails' => false,
        ]);

        Livewire::actingAs($broker)
            ->test(EditProfile::class)
            ->fillForm([
                'receives_task_reminder_emails' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $broker->refresh();

        $this->assertTrue($broker->receives_task_reminder_emails);
        $this->assertTrue($broker->isBroker());
        $this->assertNull($broker->location_id);
    }
}
