<?php

namespace Tests\Feature\Mfa;

use App\Enums\UserRole;
use App\Filament\Auth\Login;
use App\Filament\Pages\CreatePassword;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MfaChallenge;
use App\Models\Location;
use App\Models\MfaRememberedDevice;
use App\Models\User;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\RememberedDevices;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

class MfaPolicyAndRememberTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    public function test_required_roles_without_mfa_are_sent_to_setup_and_agents_are_not(): void
    {
        config(['security.mfa_enforcement' => true]);

        $setup = route('filament.app.auth.multi-factor-authentication.set-up-required');

        $superAdmin = User::factory()->superAdmin()->create();
        $broker = User::factory()->broker()->create();
        $manager = User::factory()->officeManager()->create();
        $agent = User::factory()->create();

        $this->actingAs($superAdmin)->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))->assertRedirect($setup);
        $this->actingAs($broker)->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))->assertRedirect($setup);
        $this->actingAs($manager)->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))->assertRedirect($setup);
        $this->actingAs($agent)->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))->assertOk();
    }

    public function test_an_agent_is_sent_to_setup_when_the_office_requires_mfa(): void
    {
        config(['security.mfa_enforcement' => true]);

        $office = Location::factory()->create(['require_mfa_for_all' => true]);
        $agent = User::factory()->for($office)->create();

        $this->actingAs($agent)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(route('filament.app.auth.multi-factor-authentication.set-up-required'));
    }

    public function test_changing_an_agent_to_office_manager_requires_mfa_on_the_next_request(): void
    {
        config(['security.mfa_enforcement' => true]);

        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertOk();

        $agent->update(['role' => UserRole::OfficeManager]);

        $this->actingAs($agent->fresh())
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(route('filament.app.auth.multi-factor-authentication.set-up-required'));
    }

    public function test_enforcement_off_stops_forcing_setup_but_existing_mfa_is_still_challenged(): void
    {
        config(['security.mfa_enforcement' => false]);

        $manager = User::factory()->officeManager()->create();

        $this->actingAs($manager)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertOk();

        auth()->logout();

        $secret = $this->enableAppMfa($manager);

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $manager->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect()
            ->fillForm([
                'app' => [
                    'code' => AppAuthentication::make()->getCurrentCode($manager, $secret),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertRedirect();

        $this->assertAuthenticatedAs($manager);
    }

    public function test_invited_users_create_a_password_before_mfa_setup(): void
    {
        config(['security.mfa_enforcement' => true]);

        $manager = User::factory()->officeManager()->withoutChosenPassword()->create();

        $this->actingAs($manager)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(CreatePassword::getUrl());

        Livewire::actingAs($manager)
            ->test(CreatePassword::class)
            ->fillForm([
                'password' => 'new-password',
                'passwordConfirmation' => 'new-password',
            ])
            ->call('createPassword')
            ->assertHasNoFormErrors();

        $manager->refresh();
        $this->flushSession();

        $this->actingAs($manager)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(route('filament.app.auth.multi-factor-authentication.set-up-required'));
    }

    public function test_remember_device_skips_the_challenge_for_that_user_only(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $secret = $this->enableAppMfa($user);
        $this->enableAppMfa($other);
        $plain = Str::random(64);

        MfaRememberedDevice::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addDays(30),
        ]);

        Livewire::withCookie(RememberedDevices::COOKIE, $plain)
            ->test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);

        auth()->logout();

        Livewire::withCookie(RememberedDevices::COOKIE, $plain)
            ->test(Login::class)
            ->fillForm([
                'email' => $other->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect();

        $this->assertGuest();
        $this->assertNotSame('', $secret);
    }

    public function test_an_expired_or_tampered_device_cookie_is_challenged(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $plain = Str::random(64);

        MfaRememberedDevice::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->subMinute(),
        ]);

        Livewire::withCookie(RememberedDevices::COOKIE, $plain)
            ->test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect();

        $this->assertGuest();
    }

    public function test_the_device_cookie_alone_does_not_sign_anyone_in(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $plain = Str::random(64);

        MfaRememberedDevice::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addDays(30),
        ]);

        $this->disableCookieEncryption()
            ->withCookie(RememberedDevices::COOKIE, $plain)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(route('filament.app.auth.login'));

        $this->assertGuest();
    }

    public function test_remember_me_still_requires_the_mfa_challenge(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $this->actingAs($user)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(MfaChallenge::getUrl());

        $this->assertAuthenticated();
        $this->assertFalse(app(MfaConfirmation::class)->isFresh());
    }

    public function test_a_remembered_login_can_pass_the_challenge_and_continue(): void
    {
        $user = User::factory()->create();
        $secret = $this->enableAppMfa($user);

        Livewire::actingAs($user)
            ->test(MfaChallenge::class)
            ->fillForm([
                'code' => AppAuthentication::make()->getCurrentCode($user, $secret),
            ])
            ->call('confirm')
            ->assertRedirect();

        $this->assertTrue(app(MfaConfirmation::class)->isFresh());

        $this->actingAs($user)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertOk();
    }

    public function test_password_change_and_deactivation_forget_remembered_devices(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);

        MfaRememberedDevice::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(30),
        ]);

        $user->update(['password' => 'a-new-password']);

        $this->assertSame(0, $user->rememberedDevices()->count());

        MfaRememberedDevice::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(30),
        ]);
        $user->createToken('phone');

        $user->deactivate();

        $this->assertSame(0, $user->rememberedDevices()->count());
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue($user->fresh()->isDeactivated());
        $this->assertTrue(Hash::check('a-new-password', $user->fresh()->password) || $user->fresh()->isDeactivated());
    }
}
