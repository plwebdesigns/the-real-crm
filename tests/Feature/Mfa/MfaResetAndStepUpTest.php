<?php

namespace Tests\Feature\Mfa;

use App\Enums\AuditEvent;
use App\Filament\Pages\IntegrationTokens;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\MfaRememberedDevice;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Mfa\MfaConfirmation;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Api\V1\InteractsWithApiV1;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

class MfaResetAndStepUpTest extends TestCase
{
    use InteractsWithApiV1;
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    public function test_office_manager_can_reset_an_agent_in_their_office_only(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $agent = User::factory()->for($downtown)->create();
        $otherAgent = User::factory()->for($westside)->create();
        $peer = User::factory()->officeManager()->for($downtown)->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertTrue($manager->can('resetMfa', $agent));
        $this->assertFalse($manager->can('resetMfa', $otherAgent));
        $this->assertFalse($manager->can('resetMfa', $peer));
        $this->assertFalse($manager->can('resetMfa', $broker));
        $this->assertFalse($manager->can('resetMfa', $superAdmin));
        $this->assertFalse($manager->can('resetMfa', $manager));

        $secret = $this->enableAppMfa($agent);
        MfaRememberedDevice::query()->create([
            'user_id' => $agent->id,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(30),
        ]);
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $agent->id,
            'payload' => 'test',
            'last_activity' => time(),
        ]);

        Livewire::actingAs($manager)
            ->test(ListUsers::class)
            ->assertActionVisible(TestAction::make('resetMfa')->table($agent))
            ->callAction(TestAction::make('resetMfa')->table($agent));

        $agent->refresh();

        $this->assertNull($agent->getAppAuthenticationSecret());
        $this->assertSame(0, $agent->rememberedDevices()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $agent->id)->count());
        $this->assertTrue(AuditLog::query()->where('event', AuditEvent::MfaResetByAdmin)->where('subject_id', $agent->id)->exists());
        $this->assertStringNotContainsString($secret, AuditLog::query()->where('event', AuditEvent::MfaResetByAdmin)->first()?->toJson() ?? '');
    }

    public function test_a_broker_can_reset_anyone_except_themselves(): void
    {
        $broker = User::factory()->broker()->create();
        $otherBroker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();

        $this->assertTrue($broker->can('resetMfa', $otherBroker));
        $this->assertTrue($broker->can('resetMfa', $superAdmin));
        $this->assertTrue($broker->can('resetMfa', $agent));
        $this->assertFalse($broker->can('resetMfa', $broker));
    }

    public function test_a_wrong_code_does_not_create_a_token_and_a_recent_confirmation_skips_the_prompt(): void
    {
        $agent = User::factory()->create();
        $secret = $this->enableAppMfa($agent);

        Livewire::actingAs($agent)->test(PersonalAccessTokensWidget::class)
            ->callAction(TestAction::make('createToken')->table(), [
                'name' => 'Phone',
                'full_access' => true,
                'mfa_code' => '000000',
            ]);

        $this->assertSame(0, PersonalAccessToken::query()->count());

        Livewire::actingAs($agent)->test(PersonalAccessTokensWidget::class)
            ->callAction(TestAction::make('createToken')->table(), [
                'name' => 'Phone',
                'full_access' => true,
                'mfa_code' => AppAuthentication::make()->getCurrentCode($agent, $secret),
            ]);

        $this->assertSame(1, PersonalAccessToken::query()->count());

        session([MfaConfirmation::STEP_UP_KEY => now()->getTimestamp()]);

        Livewire::actingAs($agent)
            ->test(PersonalAccessTokensWidget::class)
            ->callAction(TestAction::make('createToken')->table(), [
                'name' => 'Laptop',
                'full_access' => true,
            ]);

        $this->assertSame(2, PersonalAccessToken::query()->count());
    }

    public function test_a_user_without_mfa_must_confirm_their_password_to_create_a_token(): void
    {
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(PersonalAccessTokensWidget::class)
            ->callAction(TestAction::make('createToken')->table(), [
                'name' => 'Phone',
                'full_access' => true,
                'current_password' => 'not-the-password',
            ]);

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_an_api_token_works_without_an_mfa_challenge(): void
    {
        $manager = User::factory()->officeManager()->create();
        $this->enableAppMfa($manager);

        $this->api($manager)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $manager->id);
    }

    public function test_integration_token_creation_asks_for_a_code(): void
    {
        $manager = User::factory()->officeManager()->create();
        $secret = $this->enableAppMfa($manager);

        Livewire::actingAs($manager)
            ->test(IntegrationTokens::class)
            ->callAction(TestAction::make('createIntegrationToken')->table(), [
                'name' => 'Zapier',
                'full_access' => true,
                'mfa_code' => '000000',
            ]);

        $this->assertSame(0, PersonalAccessToken::query()->where('is_integration', true)->count());

        Livewire::actingAs($manager)
            ->test(IntegrationTokens::class)
            ->callAction(TestAction::make('createIntegrationToken')->table(), [
                'name' => 'Zapier',
                'full_access' => true,
                'mfa_code' => AppAuthentication::make()->getCurrentCode($manager, $secret),
            ]);

        $this->assertSame(1, PersonalAccessToken::query()->where('is_integration', true)->count());
    }

    public function test_break_glass_command_clears_mfa_for_a_locked_out_super_admin(): void
    {
        $admin = User::factory()->superAdmin()->create(['email' => 'locked@example.com']);
        $this->enableAppMfa($admin);

        $this->artisan('mfa:reset', [
            'email' => 'locked@example.com',
            '--force' => true,
        ])->assertSuccessful();

        $this->assertNull($admin->fresh()->getAppAuthenticationSecret());
        $this->assertTrue(
            AuditLog::query()->where('event', AuditEvent::MfaResetByAdmin)->where('subject_id', $admin->id)->exists(),
        );
    }
}
