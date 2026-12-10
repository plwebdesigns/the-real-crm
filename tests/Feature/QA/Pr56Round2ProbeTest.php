<?php

namespace Tests\Feature\QA;

use App\Filament\Auth\Login;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaAttemptGuard;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\MfaReset;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

class Pr56Round2ProbeTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    public function test_s2_demo_mode_ignored_for_any_production_spelling(): void
    {
        config(['security.demo_mode' => true]);
        foreach (['production', 'Production', 'PRODUCTION', 'prod'] as $env) {
            $this->app['env'] = $env;
            $this->assertFalse(DemoPrivacy::enabled(), "demo mode honoured when APP_ENV={$env}");
        }
        $this->app['env'] = 'staging';
        $this->assertTrue(DemoPrivacy::enabled());
    }

    public function test_s5_password_failures_do_not_throttle_mfa_codes(): void
    {
        $u = User::factory()->create();
        $g = app(MfaAttemptGuard::class);
        for ($i = 0; $i < 5; $i++) {
            $g->recordPasswordFailure($u);
        }
        $this->assertFalse($g->tooManyPerMinute($u), 'password failures consumed the MFA-code minute budget');
    }

    public function test_padded_production_spelling_ignores_demo_mode_and_logs_a_warning(): void
    {
        $messages = [];
        Log::listen(function (MessageLogged $event) use (&$messages): void {
            $messages[] = $event->level.' '.$event->message;
        });

        config(['security.demo_mode' => true]);
        $this->app['env'] = '  PROD  ';

        $this->assertFalse(DemoPrivacy::enabled());
        $this->assertTrue(
            collect($messages)->contains(fn (string $message): bool => str_contains($message, 'warning') && str_contains($message, 'MFA_DEMO_MODE')),
        );
    }

    public function test_cached_config_still_ignores_demo_mode_for_prod(): void
    {
        $cache = $this->artisanProcess([
            'APP_ENV' => 'prod',
            'MFA_DEMO_MODE' => 'true',
        ], 'config:cache');

        $script = tempnam(sys_get_temp_dir(), 'demo-privacy');

        try {
            $this->assertTrue($cache->successful(), $cache->errorOutput()."\n".$cache->output());

            /** @var array<string, mixed> $cached */
            $cached = require base_path('bootstrap/cache/config.php');

            $this->assertSame('prod', $cached['app']['env']);
            $this->assertTrue($cached['security']['demo_mode']);

            file_put_contents($script, <<<'PHP'
<?php

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo \App\Support\Audit\DemoPrivacy::enabled() ? 'enabled' : 'ignored';
PHP);

            $check = Process::path(base_path())
                ->timeout(60)
                ->env(array_merge($this->inheritedEnvironment(), [
                    'APP_ENV' => '',
                ]))
                ->run([PHP_BINARY, $script]);

            $this->assertTrue($check->successful(), $check->errorOutput()."\n".$check->output());
            $this->assertSame('ignored', trim($check->output()));
        } finally {
            if (is_string($script) && is_file($script)) {
                unlink($script);
            }

            $this->artisanProcess([], 'config:clear');

            $cachedConfig = base_path('bootstrap/cache/config.php');

            if (is_file($cachedConfig)) {
                unlink($cachedConfig);
            }
        }
    }

    public function test_locked_login_challenge_renders_the_lockout_message_for_totp_and_recovery(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00', 'America/New_York'));

        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $reset = app(MfaReset::class);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $reset->verifyCode($user->fresh(), '99999'.$attempt);
        }

        $challenge = Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertSee('Verify your identity')
            ->assertSee('Enter the 6-digit code from the authenticator app')
            ->assertSee('Multi-factor verification is locked until Jun 15, 2026 1:00 PM')
            ->assertSee('Ask an office manager or broker to unlock it.');

        $challenge
            ->fillForm([
                'app' => ['code' => '000000'],
            ], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertSee('Enter the 6-digit code from the authenticator app')
            ->assertSee('Multi-factor verification is locked until Jun 15, 2026 1:00 PM');

        $challenge
            ->fillForm([
                'app' => ['useRecoveryCode' => true],
            ], 'multiFactorChallengeForm')
            ->assertSee('Or, enter a recovery code')
            ->assertSee('Multi-factor verification is locked until Jun 15, 2026 1:00 PM');

        $this->assertGuest();
    }

    public function test_five_password_failures_block_the_next_correct_password_for_that_user_only(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $guard = app(MfaAttemptGuard::class);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $guard->recordPasswordFailure($user);
        }

        $this->assertTrue($guard->tooManyPasswordAttempts($user));
        $this->assertFalse($guard->tooManyPasswordAttempts($other));
        $this->assertFalse($guard->passwordIsLocked($user));
        $this->assertFalse($guard->tooManyPerMinute($user));

        $this->assertPasswordError(
            $this->attemptToken($user, 'password'),
            'Too many attempts. Try again in a minute.',
        );

        $this->assertSame(0, PersonalAccessToken::query()->count());

        $this->attemptToken($other, 'password');

        $this->assertSame(1, PersonalAccessToken::query()->count());
    }

    public function test_ten_password_failures_in_an_hour_lock_confirmation_for_that_user_only(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00', 'America/New_York'));

        $user = User::factory()->create();
        $other = User::factory()->create();
        $guard = app(MfaAttemptGuard::class);

        for ($attempt = 0; $attempt < 9; $attempt++) {
            $guard->recordPasswordFailure($user);
        }

        $this->assertFalse($guard->passwordIsLocked($user));

        $guard->recordPasswordFailure($user);

        $this->assertTrue($guard->passwordIsLocked($user));
        $this->assertFalse($guard->isLocked($user));
        $this->assertFalse($guard->passwordIsLocked($other));
        $this->assertSame(
            'Password confirmation is locked until Jun 15, 2026 1:00 PM. Ask an office manager or broker to unlock it.',
            $guard->passwordAttemptMessage($user),
        );

        $this->assertPasswordError(
            $this->attemptToken($user, 'password'),
            'Password confirmation is locked until Jun 15, 2026 1:00 PM. Ask an office manager or broker to unlock it.',
        );

        $this->assertSame(0, PersonalAccessToken::query()->count());

        $this->attemptToken($other, 'password');

        $this->assertSame(1, PersonalAccessToken::query()->count());
    }

    public function test_twenty_password_failures_in_a_day_lock_confirmation_until_the_next_day(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00', 'America/New_York'));

        $user = User::factory()->create();
        $guard = app(MfaAttemptGuard::class);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $guard->recordPasswordFailure($user);
        }

        $this->travel(61)->minutes();
        $this->assertFalse($guard->passwordIsLocked($user));

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $guard->recordPasswordFailure($user);
        }

        $this->assertTrue($guard->passwordIsLocked($user));
        $this->assertSame(
            'Password confirmation is locked until Jun 16, 2026 1:01 PM. Ask an office manager or broker to unlock it.',
            $guard->passwordLockoutMessage($user),
        );

        $this->assertPasswordError(
            $this->attemptToken($user, 'password'),
            'Password confirmation is locked until Jun 16, 2026 1:01 PM. Ask an office manager or broker to unlock it.',
        );

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_unlock_clears_the_target_users_password_counters_and_leaves_the_admins(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $guard = app(MfaAttemptGuard::class);

        $this->fromIp('203.0.113.10');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $guard->recordPasswordFailure($agent);
        }

        $this->fromIp('203.0.113.11');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $guard->recordPasswordFailure($agent);
        }

        $this->assertTrue($guard->passwordIsLocked($agent));

        $this->fromIp('127.0.0.1');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $guard->recordPasswordFailure($manager);
        }

        Livewire::actingAs($manager)
            ->test(ListUsers::class)
            ->callAction(TestAction::make('unlockMfa')->table($agent));

        $this->fromIp('203.0.113.10');
        $this->assertFalse($guard->tooManyPasswordAttempts($agent));
        $this->fromIp('203.0.113.11');
        $this->assertFalse($guard->tooManyPasswordAttempts($agent));
        $this->assertFalse($guard->passwordIsLocked($agent));

        $this->fromIp('127.0.0.1');
        $this->assertTrue($guard->tooManyPasswordAttempts($manager));

        $this->attemptToken($agent, 'password');

        $this->assertSame(1, PersonalAccessToken::query()->count());

        session()->forget(MfaConfirmation::STEP_UP_KEY);
        $this->fromIp('127.0.0.1');
        $this->assertPasswordError(
            $this->attemptToken($manager, 'password'),
            'Too many attempts. Try again in a minute.',
        );

        $this->assertSame(1, PersonalAccessToken::query()->count());
    }

    public function test_reset_mfa_and_the_break_glass_command_clear_the_target_users_password_counters(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $breakGlass = User::factory()->create(['email' => 'break-glass-password@example.com']);
        $bystander = User::factory()->create();
        $guard = app(MfaAttemptGuard::class);

        $this->fromIp('203.0.113.30');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $guard->recordPasswordFailure($agent);
            $guard->recordPasswordFailure($breakGlass);
            $guard->recordPasswordFailure($bystander);
        }

        $this->fromIp('198.51.100.40');

        Livewire::actingAs($manager)
            ->test(ListUsers::class)
            ->callAction(TestAction::make('resetMfa')->table($agent));

        $this->artisan('mfa:reset', [
            'email' => $breakGlass->email,
            '--force' => true,
        ])->assertSuccessful();

        $this->fromIp('203.0.113.30');
        $this->assertFalse($guard->passwordIsLocked($agent));
        $this->assertFalse($guard->tooManyPasswordAttempts($agent));
        $this->assertFalse($guard->passwordIsLocked($breakGlass));
        $this->assertFalse($guard->tooManyPasswordAttempts($breakGlass));
        $this->assertTrue($guard->passwordIsLocked($bystander));
    }

    private function assertPasswordError(Testable $component, string $message): void
    {
        $errors = collect($component->errors()->all());

        $this->assertTrue(
            $errors->contains($message),
            'Password confirmation did not show ['.$message.']. Saw: '.$errors->implode(' | '),
        );
    }

    private function attemptToken(User $user, string $password): Testable
    {
        return Livewire::actingAs($user)
            ->test(PersonalAccessTokensWidget::class)
            ->callAction(TestAction::make('createToken')->table(), [
                'name' => 'Phone',
                'full_access' => true,
                'current_password' => $password,
            ]);
    }

    private function fromIp(string $ip): void
    {
        $this->app['request']->server->set('REMOTE_ADDR', $ip);
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function artisanProcess(array $environment, string ...$arguments): ProcessResult
    {
        return Process::path(base_path())
            ->timeout(180)
            ->env(array_merge($this->inheritedEnvironment(), $environment))
            ->run([PHP_BINARY, 'artisan', ...$arguments]);
    }

    /**
     * @return array<string, string>
     */
    private function inheritedEnvironment(): array
    {
        $inherited = getenv();

        if (! is_array($inherited)) {
            return [];
        }

        return array_filter($inherited, is_string(...));
    }
}
