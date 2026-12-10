<?php

namespace Tests\Feature\Mfa;

use App\Filament\Auth\Login;
use App\Filament\Pages\EditProfile;
use App\Models\User;
use App\Notifications\Mfa\EmailAuthenticationCode;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

class MfaEnrollmentTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    public function test_profile_shows_the_authenticator_app_and_hides_email_codes_by_default(): void
    {
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(EditProfile::class)
            ->assertSee('Authenticator app')
            ->assertDontSee('Email verification codes');
    }

    public function test_profile_shows_email_codes_when_the_flag_is_on(): void
    {
        config(['security.mfa_email_codes' => true]);

        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(EditProfile::class)
            ->assertSee('Authenticator app')
            ->assertSee('Email verification codes');
    }

    public function test_app_setup_stores_a_secret_and_eight_recovery_codes(): void
    {
        $user = User::factory()->create();
        $provider = Filament::getPanel('app')->getMultiFactorAuthenticationProviders()['app'];

        $this->assertInstanceOf(AppAuthentication::class, $provider);
        $this->assertTrue($provider->isRecoverable());
        $this->assertSame(8, $provider->getRecoveryCodeCount());

        $secret = $provider->generateSecret();
        $codes = $provider->generateRecoveryCodes();
        $this->actingAs($user);
        $provider->saveSecret($user, $secret);
        $provider->saveRecoveryCodes($user, $codes);

        $user->refresh();

        $this->assertSame($secret, $user->getAppAuthenticationSecret());
        $this->assertCount(8, $user->getAppAuthenticationRecoveryCodes() ?? []);
        $this->assertTrue($user->hasEnabledMfa());
        $this->assertStringNotContainsString($secret, json_encode($user->toArray()) ?: '');
    }

    public function test_a_recovery_code_signs_the_user_in_once(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $used = 'recovery-code-used';
        $kept = 'recovery-code-kept';
        $user->saveAppAuthenticationRecoveryCodes([
            Hash::make($used),
            Hash::make($kept),
        ]);

        $this->assertTrue(
            AppAuthentication::make()->recoverable()->verifyRecoveryCode($used, $user->fresh()),
        );
        $this->assertFalse(
            AppAuthentication::make()->recoverable()->verifyRecoveryCode($used, $user->fresh()),
        );
        $this->assertCount(1, $user->fresh()->getAppAuthenticationRecoveryCodes() ?? []);
    }

    public function test_login_with_mfa_requires_a_valid_code(): void
    {
        $user = User::factory()->create();
        $secret = $this->enableAppMfa($user);

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNoRedirect()
            ->fillForm([
                'app' => [
                    'code' => AppAuthentication::make()->getCurrentCode($user, $secret),
                ],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_five_wrong_codes_are_rate_limited(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);

        $component = Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate');

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $component
                ->fillForm([
                    'app' => ['code' => '000000'],
                ], 'multiFactorChallengeForm')
                ->call('authenticate');
        }

        $this->assertGuest();
    }

    public function test_email_codes_are_sent_immediately_when_enabled(): void
    {
        config(['security.mfa_email_codes' => true]);

        $user = User::factory()->create();
        $user->toggleEmailAuthentication(true);

        Notification::fake();

        $sent = EmailAuthentication::make()
            ->codeNotification(EmailAuthenticationCode::class)
            ->generateCodesUsing(fn (): string => '123456')
            ->sendCode($user);

        $this->assertTrue($sent);
        $this->assertFalse(is_subclass_of(EmailAuthenticationCode::class, ShouldQueue::class));
        Notification::assertSentTo($user, EmailAuthenticationCode::class);
    }
}
