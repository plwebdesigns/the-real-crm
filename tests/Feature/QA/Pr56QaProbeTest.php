<?php

namespace Tests\Feature\QA;

use App\Enums\AuditEvent;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MfaChallenge;
use App\Filament\Pages\OfficeSettings;
use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Audit\AuditLogCsvExporter;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\MfaReset;
use App\Support\Mfa\RememberedDevices;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithAppMfa;
use Tests\TestCase;

/**
 * PR 56 QA probes. Each test asserts the SECURE / correct behaviour,
 * so a failing test is a finding.
 */
class Pr56QaProbeTest extends TestCase
{
    use InteractsWithAppMfa;
    use LazilyRefreshDatabase;

    private function dash(): string
    {
        return Dashboard::getUrl(panel: 'app', isAbsolute: false);
    }

    // Q1: a session that passed MFA at login should stay usable; it should not be
    // re-challenged every 15 minutes (step-up window reused as session gate).
    public function test_q1_mfa_session_is_not_rechallenged_after_step_up_window(): void
    {
        $broker = User::factory()->broker()->create();
        $this->enableAppMfa($broker);

        $this->actingAs($broker)
            ->withSession([MfaConfirmation::SESSION_KEY => now()->getTimestamp()])
            ->get($this->dash())
            ->assertOk();

        $this->travel(16)->minutes();

        $this->get($this->dash())->assertOk();
    }

    // Q2: Livewire update requests must also enforce the MFA challenge. Take a
    // valid ListLeads snapshot from another (agent) session, then replay it from
    // a session that has NOT passed MFA.
    public function test_q2_livewire_update_requires_mfa_challenge(): void
    {
        $officeA = Location::factory()->create();
        $officeB = Location::factory()->create();
        $agent = User::factory()->for($officeA)->create();
        $broker = User::factory()->broker()->create();
        $this->enableAppMfa($broker);
        Lead::factory()->create(['location_id' => $officeB->id, 'first_name' => 'Zebulonsecret', 'last_name' => 'Westside']);

        $html = $this->actingAs($agent)->get('/leads')->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $m);
        $snapshot = null;
        foreach ($m[1] as $raw) {
            $decoded = html_entity_decode($raw, ENT_QUOTES);
            if (str_contains($decoded, 'list-leads') || str_contains($decoded, 'ListLeads')) {
                $snapshot = $decoded;
                break;
            }
        }
        $this->assertNotNull($snapshot, 'no ListLeads snapshot found');

        auth()->logout();
        $this->flushSession();

        // Broker has MFA but this session never passed the challenge (e.g. restored by remember-me).
        $this->actingAs($broker)->get('/leads')->assertRedirect(MfaChallenge::getUrl());

        $updateUri = app('livewire')->getUpdateUri();
        $response = $this->actingAs($broker)->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                '_token' => csrf_token(),
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => (object) [],
                    'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
                ]],
            ]);

        $this->assertSame(200, $response->status());
        $html = (string) data_get($response->json(), 'components.0.effects.html');
        $this->assertStringNotContainsString('Zebulonsecret', $html,
            'Livewire update rendered broker-only data without an MFA challenge');
    }

    // Q3: a required-role user who has not enrolled must not reach panel
    // authenticated routes (document download) before setting up MFA.
    public function test_q3_required_setup_applies_to_document_downloads(): void
    {
        config(['security.mfa_enforcement' => true]);
        Storage::fake('local');
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $path = 'lead-documents/'.$lead->id.'/id.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 secret');
        $doc = LeadDocument::factory()->for($lead)->for($manager)->create([
            'path' => $path, 'original_name' => 'id.pdf', 'mime_type' => 'application/pdf', 'size' => 15,
        ]);

        $this->actingAs($manager)->get($this->dash())
            ->assertRedirect(route('filament.app.auth.multi-factor-authentication.set-up-required'));

        $this->actingAs($manager)->get($doc->viewUrl())
            ->assertRedirect(route('filament.app.auth.multi-factor-authentication.set-up-required'));
    }

    // Q4: a remembered device is not an MFA challenge, so it must not open the
    // 15-minute step-up window that lets you mint an API token without a code.
    public function test_q4_remembered_device_does_not_grant_token_step_up(): void
    {
        $user = User::factory()->broker()->create();
        $this->enableAppMfa($user);
        $plain = 'qa-device-token-'.str_repeat('x', 40);
        $user->rememberedDevices()->create([
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addDays(30),
        ]);

        $this->actingAs($user)->withCookie(RememberedDevices::COOKIE, $plain)
            ->get($this->dash())->assertOk();

        $this->assertFalse(app(MfaConfirmation::class)->isFresh(),
            'Remembered device opened the token step-up window without a code');
    }

    // Q5: break-glass mfa:reset should not attribute the reset to an arbitrary super admin.
    public function test_q5_break_glass_reset_is_not_attributed_to_a_super_admin(): void
    {
        $admin = User::factory()->superAdmin()->create(['name' => 'Innocent Admin']);
        $target = User::factory()->create();
        $this->enableAppMfa($target);

        $this->artisan('mfa:reset', ['email' => $target->email, '--force' => true])->assertSuccessful();

        $row = AuditLog::query()->where('event', AuditEvent::MfaResetByAdmin->value)->latest('id')->firstOrFail();
        $this->assertNull($row->actor_user_id, 'Break-glass reset recorded as done by super admin #'.$row->actor_user_id);
    }

    public function test_q5b_unknown_email_fails_cleanly(): void
    {
        $this->artisan('mfa:reset', ['email' => 'nobody@example.test', '--force' => true])->assertFailed();
    }

    // Q6: using a recovery code should remove it (single use) and must not be
    // logged as "recovery codes regenerated".
    public function test_q6_using_a_recovery_code_is_single_use_and_not_logged_as_regeneration(): void
    {
        $user = User::factory()->create();
        $this->enableAppMfa($user);
        $codes = ['qa-recovery-one', 'qa-recovery-two'];
        $user->saveAppAuthenticationRecoveryCodes(array_map(fn ($c) => Hash::make($c), $codes));
        AuditLog::query()->getQuery()->delete();

        $this->actingAs($user);
        $reset = app(MfaReset::class);
        $this->assertTrue($reset->verifyCode($user->fresh(), 'qa-recovery-one'));
        $this->assertFalse($reset->verifyCode($user->fresh(), 'qa-recovery-one'), 'recovery code reusable');
        $stored = (array) $user->fresh()->getAppAuthenticationRecoveryCodes();
        $this->assertCount(1, $stored);
        $this->assertStringStartsWith('$2y$', $stored[0]);

        $this->assertSame(0, AuditLog::query()->where('event', AuditEvent::MfaRecoveryCodesRegenerated->value)->count(),
            'Using a recovery code was logged as regenerating recovery codes');
    }

    // Q7: CSV export should neutralise spreadsheet formulas in attacker-controlled labels.
    public function test_q7_audit_csv_export_neutralises_formulas(): void
    {
        $broker = User::factory()->broker()->create();
        $office = Location::factory()->create();
        Lead::factory()->create(['location_id' => $office->id, 'first_name' => '=HYPERLINK("http://evil.test","x")', 'last_name' => '']);

        $this->actingAs($broker)->withSession([MfaConfirmation::SESSION_KEY => now()->getTimestamp()]);
        $exporter = app(AuditLogCsvExporter::class);
        $response = $exporter->download(AuditLog::query());
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringNotContainsString(',"=HYPERLINK', $csv);
    }

    // Q8: secrets never in audit rows, API output or logs.
    public function test_q8_secret_and_recovery_codes_are_encrypted_hidden_and_not_audited(): void
    {
        $user = User::factory()->create();
        $secret = $this->enableAppMfa($user);
        $codes = ['AAAA-BBBB-CCCC', 'DDDD-EEEE-FFFF'];
        $user->saveAppAuthenticationRecoveryCodes(array_map(fn ($c) => Hash::make($c), $codes));

        $raw = \DB::table('users')->where('id', $user->id)->first();
        $this->assertStringNotContainsString($secret, (string) $raw->app_authentication_secret);
        $this->assertArrayNotHasKey('app_authentication_secret', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('app_authentication_recovery_codes', $user->fresh()->toArray());

        $dump = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString($secret, $dump);
        $this->assertStringNotContainsString((string) $raw->app_authentication_secret, $dump);
        $this->assertStringNotContainsString((string) $raw->app_authentication_recovery_codes, $dump);

        $log = @file_get_contents(storage_path('logs/laravel.log')) ?: '';
        $this->assertStringNotContainsString($secret, $log);
    }

    // Q9: immutability through the model and mass operations.
    public function test_q9_audit_rows_cannot_be_updated_or_deleted_through_the_model(): void
    {
        $row = AuditLog::factory()->create();
        try {
            $row->update(['event' => 'login']);
            $this->fail('update allowed');
        } catch (\RuntimeException) {
        }
        try {
            $row->delete();
            $this->fail('delete allowed');
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseHas('audit_logs', ['id' => $row->id]);
    }

    // Q10: office manager cannot open another office's or a firm-level row, and forged filters don't widen scope.
    public function test_q10_office_manager_scope(): void
    {
        $a = Location::factory()->create();
        $b = Location::factory()->create();
        $mgr = User::factory()->officeManager()->for($a)->create();
        $own = AuditLog::factory()->create(['location_id' => $a->id, 'subject_label' => 'OwnRowLabel']);
        $other = AuditLog::factory()->create(['location_id' => $b->id, 'subject_label' => 'OtherOfficeLabel']);
        $firm = AuditLog::factory()->create(['location_id' => null, 'subject_label' => 'FirmLevelLabel']);

        $this->actingAs($mgr);
        $this->get('/audit-logs/'.$own->id)->assertOk();
        $this->get('/audit-logs/'.$other->id)->assertNotFound();
        $this->get('/audit-logs/'.$firm->id)->assertNotFound();
        $body = $this->get('/audit-logs?tableFilters[location_id][value]='.$b->id.'&tableFilters[occurred_at][from]=')->assertOk()->getContent();
        $this->assertStringNotContainsString('OtherOfficeLabel', $body);
        $this->assertStringNotContainsString('FirmLevelLabel', $body);

        $agent = User::factory()->for($a)->create();
        $this->actingAs($agent)->get('/audit-logs')->assertForbidden();
        $this->assertContains($this->actingAs($agent)->get('/audit-logs/'.$own->id)->status(), [403, 404]);
    }

    // Q11: retention prunes only rows older than 24 months.
    public function test_q11_prune_boundary(): void
    {
        $old = AuditLog::factory()->create(['occurred_at' => now()->subMonths(24)->subDay()]);
        $edge = AuditLog::factory()->create(['occurred_at' => now()->subMonths(24)->addDay()]);
        Artisan::call('model:prune', ['--model' => [AuditLog::class]]);
        $this->assertDatabaseMissing('audit_logs', ['id' => $old->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $edge->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => AuditEvent::Pruned->value]);
    }

    // Q12: device cookie of user A does not skip the challenge for user B; expired does not work.
    public function test_q12_device_cookie_is_user_bound_and_expires(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->enableAppMfa($a);
        $this->enableAppMfa($b);
        $plain = str_repeat('q', 64);
        $a->rememberedDevices()->create(['token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDay()]);

        $this->actingAs($b)->withCookie(RememberedDevices::COOKIE, $plain)
            ->get($this->dash())->assertRedirect(MfaChallenge::getUrl());

        $this->flushSession();
        $this->travel(2)->days();
        $this->actingAs($a)->withCookie(RememberedDevices::COOKIE, $plain)
            ->get($this->dash())->assertRedirect(MfaChallenge::getUrl());
    }

    // Q13: concrete impact of Q4 - password + remembered device mints a full-access API token with no code.
    public function test_q13_remembered_device_cannot_mint_a_token_without_a_code(): void
    {
        $user = User::factory()->broker()->create();
        $this->enableAppMfa($user);
        $plain = str_repeat('d', 64);
        $user->rememberedDevices()->create(['token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDays(30)]);

        $this->actingAs($user)->withCookie(RememberedDevices::COOKIE, $plain)->get($this->dash())->assertOk();

        Livewire::actingAs($user)->test(PersonalAccessTokensWidget::class)
            ->callAction(TestAction::make('createToken')->table(), [
                'name' => 'QA stolen laptop', 'full_access' => true,
            ]);

        $this->assertSame(0, PersonalAccessToken::query()->count(),
            'A full-access token was minted with only password + remembered-device cookie');
    }

    // Q14: a TOTP code used at the session gate cannot be replayed for a token step-up.
    public function test_q14_totp_code_cannot_be_replayed_across_gate_and_step_up(): void
    {
        $user = User::factory()->create();
        $secret = $this->enableAppMfa($user);
        $this->actingAs($user);
        $code = AppAuthentication::make()->getCurrentCode($user, $secret);
        $reset = app(MfaReset::class);
        $this->assertTrue($reset->verifyCode($user, $code));
        $this->assertFalse($reset->verifyCode($user, $code), 'TOTP replay accepted');
    }

    // Q15: an email-code user is locked out at the session gate when MFA_EMAIL_CODES is off
    // (hasEnabledMfa() counts email, but verifyCode() refuses email codes and there is no send button).
    public function test_q15_email_only_user_is_not_locked_out_when_email_codes_are_off(): void
    {
        config(['security.mfa_email_codes' => false]);
        $user = User::factory()->create();
        $user->forceFill(['has_email_authentication' => true])->save();

        $this->actingAs($user)->get($this->dash())->assertOk();
    }

    // Q16: office toggle writes an audit row; an office manager cannot flip another office with a forged id.
    public function test_q16_office_mfa_toggle_is_scoped_and_audited(): void
    {
        $a = Location::factory()->create();
        $b = Location::factory()->create();
        $mgr = User::factory()->officeManager()->for($a)->create();

        Livewire::actingAs($mgr)->test(OfficeSettings::class)
            ->set('data.location_id', $b->id)
            ->set('data.require_mfa_for_all', true)
            ->call('save');

        $this->assertFalse((bool) $b->fresh()->require_mfa_for_all, 'manager flipped another office');
        $this->assertTrue((bool) $a->fresh()->require_mfa_for_all);
        $row = AuditLog::query()->where('event', AuditEvent::MfaPolicyChanged->value)->firstOrFail();
        $this->assertSame($a->id, (int) $row->location_id);
        $this->assertSame($mgr->id, (int) $row->actor_user_id);

        $agent = User::factory()->for($a)->create();
        Livewire::actingAs($agent)->test(OfficeSettings::class)->assertForbidden();
    }
}
