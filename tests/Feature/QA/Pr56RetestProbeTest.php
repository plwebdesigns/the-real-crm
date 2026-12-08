<?php

namespace Tests\Feature\QA;

use App\Enums\AnalyticsPeriod;
use App\Enums\AuditEvent;
use App\Filament\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MfaChallenge;
use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\User;
use App\Support\CommissionStatementBuilder;
use App\Support\CsvFormula;
use App\Support\Mfa\MfaAttemptGuard;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\MfaReset;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

/**
 * PR 56 retest probes (head e91aa18). Each test asserts the SECURE / correct
 * behaviour, so a failing test is a finding.
 */
class Pr56RetestProbeTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    private function dash(): string
    {
        return Dashboard::getUrl(panel: 'app', isAbsolute: false);
    }

    // R1: wrong PASSWORDS for a known email must never count toward the MFA lockout.
    public function test_r1_unauthenticated_attacker_cannot_lock_a_victim(): void
    {
        $victim = User::factory()->broker()->create();
        $secret = $this->enableAppMfa($victim);

        for ($i = 0; $i < 40; $i++) {
            RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
            Livewire::test(Login::class)
                ->fillForm(['email' => $victim->email, 'password' => 'wrong-'.$i])
                ->call('authenticate');
        }

        $this->assertFalse(app(MfaAttemptGuard::class)->isLocked($victim));
        $this->assertSame(0, AuditLog::query()->where('event', AuditEvent::MfaLocked->value)->count());
        $this->assertSame(0, $victim->fresh()->notifications()->count());

        RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
        Livewire::test(Login::class)
            ->fillForm(['email' => $victim->email, 'password' => 'password'])
            ->call('authenticate')
            ->fillForm(['app' => ['code' => AppAuthentication::make()->codeWindow(1)->getCurrentCode($victim, $secret)]], 'multiFactorChallengeForm')
            ->call('authenticate')
            ->assertRedirect();
    }

    // R2: lock notifications go to the right people and carry no secret/code/IP.
    public function test_r2_lock_notifications_are_scoped_and_clean(): void
    {
        $a = Location::factory()->create();
        $b = Location::factory()->create();
        $agent = User::factory()->for($a)->create(['name' => 'Victim Agent']);
        $mgrA = User::factory()->officeManager()->for($a)->create();
        $mgrB = User::factory()->officeManager()->for($b)->create();
        $broker = User::factory()->broker()->create();
        $otherAgent = User::factory()->for($a)->create();
        $secret = $this->enableAppMfa($agent);

        $reset = app(MfaReset::class);
        for ($i = 0; $i < 10; $i++) {
            $reset->verifyCode($agent->fresh(), '99999'.$i);
        }

        $this->assertSame(1, $agent->notifications()->count());
        $this->assertSame(1, $mgrA->notifications()->count());
        $this->assertSame(1, $broker->notifications()->count());
        $this->assertSame(0, $mgrB->notifications()->count(), 'other-office manager notified');
        $this->assertSame(0, $otherAgent->notifications()->count(), 'colleague agent notified');

        $blob = json_encode($mgrA->notifications()->first()->data);
        $this->assertStringNotContainsString($secret, $blob);
        $this->assertDoesNotMatchRegularExpression('/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/', $blob);
        $this->assertStringNotContainsString($agent->email, $blob);
    }

    // R3: there must be an unlock path. An admin MFA reset (or break-glass) clears the lock.
    public function test_r3_admin_reset_clears_the_lockout(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $this->enableAppMfa($agent);

        $reset = app(MfaReset::class);
        for ($i = 0; $i < 10; $i++) {
            $reset->verifyCode($agent->fresh(), '99999'.$i);
        }
        $this->assertTrue(app(MfaAttemptGuard::class)->isLocked($agent));

        $reset->reset($manager, $agent->fresh());
        $secret = $this->enableAppMfa($agent->fresh());
        $this->actingAs($agent);

        $code = AppAuthentication::make()->codeWindow(1)->getCurrentCode($agent, $secret);
        $this->assertTrue($reset->verifyCode($agent->fresh(), $code),
            'After an admin reset and fresh enrollment the user is still locked out by the old lock');
    }

    public function test_r3b_break_glass_command_clears_the_lockout(): void
    {
        $agent = User::factory()->create();
        $this->enableAppMfa($agent);
        $reset = app(MfaReset::class);
        for ($i = 0; $i < 10; $i++) {
            $reset->verifyCode($agent->fresh(), '99999'.$i);
        }
        $this->artisan('mfa:reset', ['email' => $agent->email, '--force' => true])->assertSuccessful();
        $this->assertFalse(app(MfaAttemptGuard::class)->isLocked($agent->fresh()),
            'mfa:reset left the lock in place');
    }

    // R4: a failing mail transport must not turn a wrong code into a 500 or skip the audit row.
    public function test_r4_mail_failure_does_not_break_the_lockout(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 1,
        ]);
        $agent = User::factory()->create();
        $this->enableAppMfa($agent);
        $reset = app(MfaReset::class);

        for ($i = 0; $i < 10; $i++) {
            $reset->verifyCode($agent->fresh(), '99999'.$i);
        }

        $this->assertTrue(app(MfaAttemptGuard::class)->isLocked($agent));
    }

    // R5: demo mode must not be able to switch MFA off in production.
    public function test_r5_demo_mode_is_ignored_in_production(): void
    {
        $this->app['env'] = 'production';
        config(['security.demo_mode' => true, 'security.mfa_enforcement' => true]);

        $broker = User::factory()->broker()->create();
        $this->enableAppMfa($broker);

        $this->actingAs($broker)->get($this->dash())->assertRedirect(MfaChallenge::getUrl());
    }

    // R6: ordinary commission CSV output is not altered (net is floored at 0, so no negatives today).
    public function test_r6_commission_csv_numbers_are_not_prefixed(): void
    {
        $this->travelTo('2026-09-14 12:00:00');
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $status = SaleStatus::factory()->create(['name' => 'Closed', 'slug' => 'closed']);
        $sale = Sale::factory()->closed()->withoutAgents()->recycle([$status, $location])->create([
            'price' => '400000.00', 'commission_percentage' => '3.0', 'closed_at' => '2026-06-01',
        ]);
        $sale->agents()->attach($agent, [
            'commission_percent' => 100,
            'net_commission' => SaleUser::netCommissionFor(Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee), 100),
        ]);
        $builder = app(CommissionStatementBuilder::class);
        $csv = $builder->csvContents($builder->lines($admin, $agent, AnalyticsPeriod::YearToDate));
        $this->assertStringContainsString('12000.00', $csv);
        $this->assertStringNotContainsString("'1", $csv);
    }

    // R6b (info): the helper prefixes ANY cell starting with "-" or "+", including real negative numbers.
    public function test_r6b_helper_leaves_numeric_values_alone(): void
    {
        $this->assertSame('-125.00', CsvFormula::cell('-125.00'));
        $this->assertSame('-125.5', CsvFormula::cell(-125.5));
        $this->assertSame("'=1+1", CsvFormula::cell('=1+1'));
        $this->assertSame("'-1+1", CsvFormula::cell('-1+1'));
        $this->assertSame("'\tx", CsvFormula::cell("\tx"));
        $this->assertSame("'\rx", CsvFormula::cell("\rx"));
    }

    // R7: Livewire replay from a required-role user who never enrolled is stopped.
    public function test_r7_livewire_replay_blocked_for_unenrolled_required_role(): void
    {
        config(['security.mfa_enforcement' => true]);
        $officeA = Location::factory()->create();
        $officeB = Location::factory()->create();
        $agent = User::factory()->for($officeA)->create();
        $broker = User::factory()->broker()->create();
        Lead::factory()->create(['location_id' => $officeB->id, 'first_name' => 'Zebulonsecret']);

        $html = $this->actingAs($agent)->get('/leads')->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $m);
        $snapshot = null;
        foreach ($m[1] as $raw) {
            $d = html_entity_decode($raw, ENT_QUOTES);
            if (str_contains($d, 'ListLeads')) {
                $snapshot = $d;
                break;
            }
        }
        $this->assertNotNull($snapshot);
        auth()->logout();
        $this->flushSession();

        $this->actingAs($broker)->get('/leads')->assertRedirect(route('filament.app.auth.multi-factor-authentication.set-up-required'));
        $response = $this->actingAs($broker)->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
            '_token' => csrf_token(),
            'components' => [['snapshot' => $snapshot, 'updates' => (object) [], 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]],
        ]);
        $this->assertStringNotContainsString('Zebulonsecret', (string) $response->getContent());
    }

    // R8: the pass flag is bound to the password; changing the password forces a new challenge.
    public function test_r8_password_change_invalidates_the_passed_flag(): void
    {
        $user = User::factory()->broker()->create();
        $this->enableAppMfa($user);
        $this->actingAs($user);
        app(MfaConfirmation::class)->pass($user);
        $this->get($this->dash())->assertOk();

        $user->forceFill(['password' => Hash::make('new-password-123')])->save();
        $status = $this->actingAs($user->fresh())->get($this->dash())->status();
        $this->assertSame(302, $status); // redirected to login or the challenge, never served
    }

    // R9: a flag minted for user A is useless for user B in the same session.
    public function test_r9_pass_flag_is_user_bound(): void
    {
        $a = User::factory()->broker()->create();
        $b = User::factory()->broker()->create();
        $this->enableAppMfa($a);
        $this->enableAppMfa($b);
        $this->actingAs($a);
        app(MfaConfirmation::class)->pass($a);
        $this->actingAs($b)->get($this->dash())->assertRedirect(MfaChallenge::getUrl());
    }

    // R10: the password branch of the token step-up has no brute-force limit.
    public function test_r10_token_step_up_password_guessing_is_throttled(): void
    {
        $user = User::factory()->create();
        $throttled = false;
        for ($i = 0; $i < 30; $i++) {
            $t = Livewire::actingAs($user)->test(PersonalAccessTokensWidget::class)
                ->callAction(TestAction::make('createToken')->table(), [
                    'name' => 'x', 'full_access' => true, 'current_password' => 'guess-'.$i,
                ]);
            if (str_contains(json_encode($t->errors()->toArray()), 'Too many') || RateLimiter::attempts('filament-multi-factor-challenge:'.$user->id) > 0) {
                $throttled = true;
                break;
            }
        }
        $this->assertTrue($throttled, '30 wrong password guesses via the token modal were never throttled');
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    // R11: deactivation writes one revoke row per token (I3).
    public function test_r11_deactivation_audits_each_token(): void
    {
        $user = User::factory()->create();
        $user->createToken('one');
        $user->createToken('two');
        AuditLog::query()->getQuery()->delete();
        $user->deactivate();
        $this->assertSame(2, AuditLog::query()->where('subject_type', 'api_token')->where('event', AuditEvent::Deleted->value)->count());
    }

    // R12: recovery code usage logged correctly (F9) and regeneration still logged.
    public function test_r12_recovery_code_used_event(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $user->saveAppAuthenticationRecoveryCodes([Hash::make('aaa-bbb'), Hash::make('ccc-ddd')]);
        AuditLog::query()->getQuery()->delete();
        $this->actingAs($user);
        $this->assertTrue(app(MfaReset::class)->verifyCode($user->fresh(), 'aaa-bbb'));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::MfaRecoveryCodeUsed->value)->count());
        $this->assertSame(0, AuditLog::query()->where('event', AuditEvent::MfaRecoveryCodesRegenerated->value)->count());
    }

    // R13: wider TOTP window really is closed: a code from 2 steps ago is rejected.
    public function test_r13_totp_window_is_one_step(): void
    {
        $user = User::factory()->create();
        $secret = $this->enableAppMfa($user);
        $g = new Google2FA;
        $old = $g->oathTotp($secret, $g->getTimestamp() - 2);
        $this->actingAs($user);
        $this->assertFalse(app(MfaReset::class)->verifyCode($user->fresh(), $old), 'code 60s old accepted');
        $ok = $g->oathTotp($secret, $g->getTimestamp() - 1);
        $this->assertTrue(app(MfaReset::class)->verifyCode($user->fresh(), $ok), 'code 30s old rejected');
    }

    // R14: demo mode hides IP/UA and masks email in audit rows.
    public function test_r14_demo_mode_privacy(): void
    {
        config(['security.demo_mode' => true]);
        $user = User::factory()->broker()->create();
        Livewire::test(Login::class)->fillForm(['email' => 'jane.doe@gmail.com', 'password' => 'nope'])->call('authenticate');
        $row = AuditLog::query()->where('event', AuditEvent::LoginFailed->value)->latest('id')->firstOrFail();
        $this->assertNull($row->ip_address);
        $this->assertNull($row->user_agent);
        $this->assertSame('j***@gmail.com', $row->metadata['email'] ?? null);
        $this->assertStringNotContainsString('jane.doe', json_encode($row->toArray()));
    }

    // R15: an agent who confirmed with their password (token step-up) and then enables MFA
    // must not be bounced between the gate and the challenge page (redirect loop).
    public function test_r15_no_redirect_loop_after_enrolling_mfa_inside_the_step_up_window(): void
    {
        $agent = User::factory()->create();
        $this->actingAs($agent)->withSession([MfaConfirmation::STEP_UP_KEY => now()->getTimestamp()]);
        $this->get($this->dash())->assertOk();

        $this->enableAppMfa($agent); // user turns MFA on from the profile page

        $first = $this->get($this->dash());
        $first->assertRedirect(MfaChallenge::getUrl());

        $second = $this->get(MfaChallenge::getUrl(panel: 'app', isAbsolute: false));
        $location = parse_url((string) $second->headers->get('Location'), PHP_URL_PATH);
        $this->assertNotSame($this->dash(), is_string($location) && $location !== '' ? $location : null,
            'challenge page redirects straight back to the dashboard, which redirects to the challenge: loop');
        $this->assertTrue(in_array($second->status(), [200], true), 'challenge page must render, got '.$second->status());
    }

    // R16: same loop after a password change inside the step-up window (pass flag is bound to the password hash).
    public function test_r16_no_redirect_loop_after_password_change_inside_the_step_up_window(): void
    {
        $user = User::factory()->broker()->create();
        $this->enableAppMfa($user);
        $this->actingAs($user);
        app(MfaConfirmation::class)->pass($user);
        app(MfaConfirmation::class)->confirm();
        $this->get($this->dash())->assertOk();

        $user->forceFill(['password' => Hash::make('another-pass-123')])->save();
        $this->actingAs($user->fresh())->withSession([
            'password_hash_web' => $user->fresh()->getAuthPassword(),
            MfaConfirmation::SESSION_KEY => session(MfaConfirmation::SESSION_KEY),
            MfaConfirmation::STEP_UP_KEY => now()->getTimestamp(),
        ]);

        $this->get($this->dash())->assertRedirect(MfaChallenge::getUrl());
        $second = $this->get(MfaChallenge::getUrl(panel: 'app', isAbsolute: false));
        $this->assertSame(200, $second->status(), 'challenge page must render, got '.$second->status());
    }
}
