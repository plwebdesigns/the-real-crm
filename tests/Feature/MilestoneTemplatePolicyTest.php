<?php

namespace Tests\Feature;

use App\Enums\MilestoneAnchor;
use App\Filament\Resources\MilestoneTemplates\MilestoneTemplateResource;
use App\Filament\Resources\MilestoneTemplates\Pages\CreateMilestoneTemplate;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MilestoneTemplatePolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_downtown_manager_cannot_edit_a_westside_template(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $template = MilestoneTemplate::factory()->create([
            'location_id' => $westside->id,
        ]);

        $this->assertFalse($manager->can('view', $template));
        $this->assertFalse($manager->can('update', $template));
        $this->assertFalse($manager->can('delete', $template));

        $this->actingAs($manager)
            ->get(MilestoneTemplateResource::getUrl('edit', ['record' => $template], isAbsolute: false))
            ->assertNotFound();
    }

    public function test_a_broker_can_edit_a_template_in_any_office(): void
    {
        $broker = User::factory()->broker()->create();
        $template = MilestoneTemplate::factory()->create();

        $this->assertTrue($broker->can('viewAny', MilestoneTemplate::class));
        $this->assertTrue($broker->can('create', MilestoneTemplate::class));
        $this->assertTrue($broker->can('view', $template));
        $this->assertTrue($broker->can('update', $template));
        $this->assertTrue($broker->can('delete', $template));

        $this->actingAs($broker)
            ->get(MilestoneTemplateResource::getUrl('edit', ['record' => $template], isAbsolute: false))
            ->assertOk();
    }

    public function test_an_agent_cannot_open_milestone_templates(): void
    {
        $agent = User::factory()->create();
        $template = MilestoneTemplate::factory()->create([
            'location_id' => $agent->location_id,
        ]);

        $this->assertFalse($agent->can('viewAny', MilestoneTemplate::class));
        $this->assertFalse($agent->can('view', $template));
        $this->assertFalse($agent->can('update', $template));

        $this->actingAs($agent)
            ->get(MilestoneTemplateResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_an_office_manager_can_edit_their_own_template(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $template = MilestoneTemplate::factory()->create([
            'location_id' => $location->id,
            'name' => 'Downtown contract',
        ]);

        $this->assertTrue($manager->can('update', $template));

        $this->actingAs($manager)
            ->get(MilestoneTemplateResource::getUrl('edit', ['record' => $template], isAbsolute: false))
            ->assertOk()
            ->assertSee('Downtown contract');
    }

    public function test_an_office_manager_creates_a_template_for_their_office_only(): void
    {
        $manager = User::factory()->officeManager()->create();
        $other = Location::factory()->create();

        Livewire::actingAs($manager)
            ->test(CreateMilestoneTemplate::class)
            ->fillForm([
                'name' => 'Buyer contract',
                'location_id' => $other->id,
                'is_default' => true,
                'steps' => [
                    [
                        'name' => 'Inspection',
                        'anchor' => MilestoneAnchor::Contract->value,
                        'offset_days' => 12,
                        'is_required' => true,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $template = MilestoneTemplate::query()->where('name', 'Buyer contract')->first();

        $this->assertNotNull($template);
        $this->assertSame($manager->location_id, $template->location_id);
        $this->assertTrue($template->is_default);
        $this->assertSame('inspection', $template->steps()->first()?->slug);
        $this->assertSame(12, $template->steps()->first()?->offset_days);
    }
}
