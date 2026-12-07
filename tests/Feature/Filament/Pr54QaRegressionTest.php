<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Location;
use App\Models\SavedList;
use App\Models\User;
use App\Support\ActionPlanEnroller;
use Filament\Notifications\Livewire\Notifications;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * CRM QA regression tests for PR 54 findings. Each fails at 83cfe28.
 */
class Pr54QaRegressionTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** F1: "Select all" must not say 0 leads in the confirm modal. */
    public function test_f1_select_all_modal_counts_the_real_selection(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        Lead::factory()->count(3)->recycle($location)->create();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->set('isTrackingDeselectedTableRecords', true)
            ->mountTableBulkAction('changeStatus', [])
            ->assertMountedActionModalDontSee('This changes the status of 0 selected leads.')
            ->assertMountedActionModalSee('This changes the status of 3 selected leads.');
    }

    /** F2: a shared list name is plain text in colleagues' notifications. */
    public function test_f2_shared_list_name_is_not_rendered_as_html(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $agent = User::factory()->for($location)->create();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => '<a href="https://evil.example/p">Click</a><img src="https://evil.example/t.gif">',
                'is_shared' => true,
            ]);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callAction('openSavedList', ['saved_list_id' => SavedList::query()->value('id')]);

        $component = new Notifications;
        $component->mount();
        $html = $component->notifications->last()->toEmbeddedHtml();

        $this->assertStringNotContainsString('<a href="https://evil.example', $html);
        $this->assertStringNotContainsString('<img src="https://evil.example', $html);
    }

    /** F3: a list shared with Downtown shows only Downtown leads, even to a broker. */
    public function test_f3_office_pin_limits_a_broker_who_opens_a_shared_list(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $broker = User::factory()->broker()->create();
        $otherBroker = User::factory()->broker()->create();
        $downtownLead = Lead::factory()->recycle($downtown)->create();
        $westsideLead = Lead::factory()->recycle($westside)->create();

        Livewire::actingAs($broker)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', ['name' => 'Downtown hot', 'is_shared' => true, 'location_id' => $downtown->id])
            ->assertHasNoActionErrors();

        Livewire::actingAs($otherBroker)
            ->test(ListLeads::class)
            ->callAction('openSavedList', ['saved_list_id' => SavedList::query()->value('id')])
            ->assertCanSeeTableRecords([$downtownLead])
            ->assertCanNotSeeTableRecords([$westsideLead]);
    }

    /** F4: "Select all" over a big list should not hydrate every lead before the 200 cap. */
    public function test_f4_select_all_does_not_load_every_lead_before_refusing(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $source = LeadSource::factory()->create();
        app(ActionPlanEnroller::class)->withoutAutomaticEnrollment(
            fn () => Lead::factory()->count(600)->recycle($location)->create(),
        );

        $component = Livewire::actingAs($manager)->test(ListLeads::class)
            ->set('isTrackingDeselectedTableRecords', true);

        $hydrated = 0;
        Lead::retrieved(function () use (&$hydrated): void {
            $hydrated++;
        });

        $component->callTableBulkAction('changeSource', [], data: ['lead_source_id' => $source->id]);

        $this->assertSame(0, Lead::query()->where('lead_source_id', $source->id)->count());
        $this->assertLessThanOrEqual(250, $hydrated, "Hydrated {$hydrated} leads to refuse a 600-lead selection.");
    }

    /** F5: a shared list stops being shared when its owner can no longer share with that office. */
    public function test_f5_shared_list_is_hidden_after_the_owner_leaves_the_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $agent = User::factory()->for($downtown)->create();
        $list = SavedList::factory()->shared()->create([
            'user_id' => $manager->id,
            'location_id' => $downtown->id,
            'name' => 'Old office list',
        ]);

        $manager->forceFill(['location_id' => $westside->id])->save();

        $this->assertFalse(
            SavedList::query()->visibleTo($agent)->whereKey($list->id)->exists()
                && $agent->can('view', $list),
            'A list shared by a manager who moved offices is still offered to the old office, and nobody there can delete it.',
        );
    }
}
