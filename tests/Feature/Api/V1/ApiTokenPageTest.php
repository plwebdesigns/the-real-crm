<?php

namespace Tests\Feature\Api\V1;

use App\Filament\Pages\EditProfile;
use App\Filament\Pages\IntegrationTokens;
use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ApiTokenPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_agent_can_create_a_personal_token_and_the_secret_is_not_stored(): void
    {
        $agent = User::factory()->create();

        $component = Livewire::actingAs($agent)->test(PersonalAccessTokensWidget::class);
        $component->callAction(TestAction::make('createToken')->table(), [
            'name' => 'Phone',
            'full_access' => true,
            'current_password' => 'password',
        ]);

        $plain = $component->get('plainTextToken');
        $this->assertIsString($plain);
        $this->assertNotSame('', $plain);

        $stored = PersonalAccessToken::query()->first();
        $this->assertNotNull($stored);
        $this->assertFalse($stored->is_integration);
        $this->assertNotSame($plain, $stored->token);
        $this->assertSame(hash('sha256', explode('|', $plain, 2)[1]), $stored->token);

        auth()->logout();
        $this->app['auth']->forgetGuards();

        $this->withToken($plain)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $agent->id);

        $component->assertDontSee($stored->token);
    }

    public function test_profile_page_lists_api_tokens(): void
    {
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(EditProfile::class)
            ->assertSee('API tokens');
    }

    public function test_an_agent_cannot_open_integration_tokens(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(IntegrationTokens::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_office_manager_integration_token_is_pinned_to_their_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();

        $component = Livewire::actingAs($manager)->test(IntegrationTokens::class);
        $component->callAction(TestAction::make('createIntegrationToken')->table(), [
            'name' => 'Zapier',
            'full_access' => true,
            'location_id' => $westside->id,
            'current_password' => 'password',
        ]);

        $token = PersonalAccessToken::query()->first();
        $this->assertNotNull($token);
        $this->assertTrue($token->is_integration);
        $this->assertSame($downtown->id, $token->location_id);
        $this->assertSame($manager->id, $token->tokenable_id);
    }

    public function test_broker_can_create_a_firm_wide_integration_token_and_revoke_it(): void
    {
        $broker = User::factory()->broker()->create();

        $component = Livewire::actingAs($broker)->test(IntegrationTokens::class);
        $component->callAction(TestAction::make('createIntegrationToken')->table(), [
            'name' => 'Website',
            'full_access' => false,
            'abilities' => ['leads:read', 'lookups:read'],
            'current_password' => 'password',
        ]);

        $token = PersonalAccessToken::query()->first();
        $this->assertNotNull($token);
        $this->assertNull($token->location_id);
        $this->assertSame(['leads:read', 'lookups:read'], $token->abilities);

        $component->callAction(TestAction::make('revoke')->table($token));

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }
}
