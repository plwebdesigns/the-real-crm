<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\EmailTemplates\EmailTemplateResource;
use App\Filament\Resources\EmailTemplates\Pages\CreateEmailTemplate;
use App\Filament\Resources\EmailTemplates\Pages\EditEmailTemplate;
use App\Models\EmailTemplate;
use App\Models\Location;
use App\Models\User;
use App\Support\LeadEmailMerge;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EmailTemplateResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_template_form_shows_a_button_for_each_merge_field(): void
    {
        $manager = User::factory()->officeManager()->create();

        $component = Livewire::actingAs($manager)->test(CreateEmailTemplate::class);

        foreach (LeadEmailMerge::fields() as $token => $label) {
            $component->assertSee($label);
            $component->assertSeeHtml('data-merge-field="'.$token.'"');
        }
    }

    public function test_office_manager_creates_a_template_for_their_office(): void
    {
        $manager = User::factory()->officeManager()->create();
        $other = Location::factory()->create();

        Livewire::actingAs($manager)
            ->test(CreateEmailTemplate::class)
            ->fillForm([
                'name' => 'Intro',
                'location_id' => $other->id,
                'subject' => 'Hi {first_name}',
                'body' => 'Hello {first_name}, this is {agent_name}.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $template = EmailTemplate::query()->first();

        $this->assertNotNull($template);
        $this->assertSame($manager->location_id, $template->location_id);
        $this->assertSame('Intro', $template->name);
        $this->assertSame('Hi {first_name}', $template->subject);
    }

    public function test_broker_creates_a_template_for_a_chosen_office(): void
    {
        $office = Location::factory()->create();
        $broker = User::factory()->broker()->create();

        Livewire::actingAs($broker)
            ->test(CreateEmailTemplate::class)
            ->fillForm([
                'name' => 'Westside intro',
                'location_id' => $office->id,
                'subject' => 'Hello',
                'body' => 'Body',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($office->id, EmailTemplate::query()->firstOrFail()->location_id);
    }

    public function test_duplicate_template_name_in_one_office_is_rejected(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        EmailTemplate::factory()->recycle($office)->create(['name' => 'Intro']);
        $other = Location::factory()->create();
        EmailTemplate::factory()->recycle($other)->create(['name' => 'Intro']);

        Livewire::actingAs($manager)
            ->test(CreateEmailTemplate::class)
            ->fillForm([
                'name' => 'Intro',
                'subject' => 'Hello',
                'body' => 'Body',
            ])
            ->call('create')
            ->assertHasFormErrors(['name' => 'unique']);

        $this->assertSame(2, EmailTemplate::query()->count());
    }

    public function test_agent_cannot_open_email_templates(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(EmailTemplateResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_office_manager_cannot_open_another_offices_template(): void
    {
        $manager = User::factory()->officeManager()->create();
        $template = EmailTemplate::factory()->create();

        $this->actingAs($manager)
            ->get(EmailTemplateResource::getUrl('edit', ['record' => $template], isAbsolute: false))
            ->assertNotFound();
    }

    public function test_broker_can_open_any_offices_template(): void
    {
        $broker = User::factory()->broker()->create();
        $template = EmailTemplate::factory()->create(['name' => 'Shared intro']);

        $this->actingAs($broker)
            ->get(EmailTemplateResource::getUrl('edit', ['record' => $template], isAbsolute: false))
            ->assertOk();

        Livewire::actingAs($broker)
            ->test(EditEmailTemplate::class, ['record' => $template->getRouteKey()])
            ->fillForm([
                'name' => 'Shared intro',
                'subject' => 'Updated {first_name}',
                'body' => 'Updated body',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Updated {first_name}', $template->fresh()->subject);
    }
}
