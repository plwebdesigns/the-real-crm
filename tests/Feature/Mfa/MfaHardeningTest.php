<?php

namespace Tests\Feature\Mfa;

use App\Enums\AuditEvent;
use App\Filament\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EditProfile;
use App\Filament\Pages\MfaChallenge;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Widgets\RememberedDevicesWidget;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\MfaRememberedDevice;
use App\Models\User;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaAttemptGuard;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\MfaReset;
use App\Support\Mfa\RememberedDevices;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

class MfaHardeningTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    public function test_ten_failed_codes_lock_verification_and_notify_the_user_and_office_manager(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $this->enableAppMfa($agent);

        $reset = app(MfaReset::class);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->assertFalse($reset->verifyCode($agent->fresh(), '000000'));
        }

        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::MfaLocked->value)->count());
        $this->assertSame(1, $agent->fresh()->notifications()->count());
        $this->assertSame(1, $manager->fresh()->notifications()->count());
        $this->assertFalse($reset->verifyCode($agent->fresh(), '000000'));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::MfaLocked->value)->count());
    }

    public function test_demo_mode_skips_mfa_and_blocks_remembered_devices(): void
    {
        config([
            'security.demo_mode' => true,
            'security.mfa_enforcement' => true,
        ]);

        $broker = User::factory()->broker()->create();
        $this->enableAppMfa($broker);

        $this->actingAs($broker)
            ->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertOk();

        $this->actingAs($broker)
            ->get(EditProfile::getUrl(panel: 'app', isAbsolute: false))
            ->assertSee('turned off on this demo');

        app(RememberedDevices::class)->remember($broker);

        $this->assertSame(0, MfaRememberedDevice::query()->count());
    }

    public function test_demo_mode_masks_a_failed_login_and_drops_the_ip_and_user_agent(): void
    {
        config(['security.demo_mode' => true]);

        Livewire::test(Login::class)
            ->fillForm([
                'email' => 'jane@example.com',
                'password' => 'not-the-password',
            ])
            ->call('authenticate');

        $log = AuditLog::query()->where('event', AuditEvent::LoginFailed->value)->firstOrFail();

        $this->assertSame('j***@example.com', $log->metadata['email'] ?? null);
        $this->assertNull($log->ip_address);
        $this->assertNull($log->user_agent);
    }

    public function test_remembered_devices_table_shows_a_short_browser_label_and_remove(): void
    {
        $user = User::factory()->create();
        $user->rememberedDevices()->create([
            'token_hash' => hash('sha256', 'device'),
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'expires_at' => now()->addDay(),
        ]);

        Livewire::actingAs($user)
            ->test(RememberedDevicesWidget::class)
            ->assertSee('Chrome on macOS')
            ->assertSee('Remove')
            ->assertSee('fi-ta-table-stacked-on-mobile')
            ->assertDontSee('Mozilla/5.0');
    }

    public function test_production_ignores_demo_mode_and_logs_a_warning(): void
    {
        $messages = [];
        Log::listen(function (MessageLogged $event) use (&$messages): void {
            $messages[] = $event->level.' '.$event->message;
        });

        $this->app['env'] = 'production';
        config(['security.demo_mode' => true]);

        $this->assertFalse(DemoPrivacy::enabled());
        $this->get('/login')->assertOk();

        $this->assertTrue(
            collect($messages)->contains(fn (string $message): bool => str_contains($message, 'warning') && str_contains($message, 'MFA_DEMO_MODE')),
        );
    }

    public function test_unlock_mfa_clears_the_lock_without_removing_the_authenticator(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $secret = $this->enableAppMfa($agent);
        $reset = app(MfaReset::class);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $reset->verifyCode($agent->fresh(), '99999'.$attempt);
        }

        Livewire::actingAs($manager)
            ->test(ListUsers::class)
            ->assertActionVisible(TestAction::make('unlockMfa')->table($agent))
            ->callAction(TestAction::make('unlockMfa')->table($agent));

        $this->assertFalse(app(MfaAttemptGuard::class)->isLocked($agent->fresh()));
        $this->assertSame($secret, $agent->fresh()->getAppAuthenticationSecret());
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::MfaUnlocked->value)->count());
    }

    public function test_finishing_enrollment_sets_the_pass_flag(): void
    {
        $user = User::factory()->broker()->create();
        $this->actingAs($user);

        $provider = Filament::getPanel('app')->getMultiFactorAuthenticationProviders()['app'];
        $provider->saveSecret($user, $provider->generateSecret());

        $setup = collect($provider->getActions())->first(
            fn ($action): bool => $action->getName() === 'setUpAppAuthentication',
        );
        $setup->callAfter();

        $this->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))->assertOk();
        $this->assertTrue(app(MfaConfirmation::class)->isFresh());
    }

    public function test_saving_a_profile_password_refreshes_the_pass_flag(): void
    {
        $user = User::factory()->broker()->create();
        $this->enableAppMfa($user);
        $this->actingAs($user);
        app(MfaConfirmation::class)->pass($user);

        Livewire::actingAs($user)
            ->test(EditProfile::class)
            ->fillForm([
                'password' => 'new-password-123',
                'passwordConfirmation' => 'new-password-123',
                'currentPassword' => 'password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))->assertOk();
    }

    public function test_a_fresh_step_up_without_the_pass_flag_does_not_loop(): void
    {
        $user = User::factory()->broker()->create();
        $this->enableAppMfa($user);

        $this->actingAs($user)->withSession([
            MfaConfirmation::STEP_UP_KEY => now()->getTimestamp(),
        ]);

        $this->get(Dashboard::getUrl(panel: 'app', isAbsolute: false))
            ->assertRedirect(MfaChallenge::getUrl());

        $this->get(MfaChallenge::getUrl(panel: 'app', isAbsolute: false))->assertOk();
    }
}
