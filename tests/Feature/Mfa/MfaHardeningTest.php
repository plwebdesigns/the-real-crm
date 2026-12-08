<?php

namespace Tests\Feature\Mfa;

use App\Enums\AuditEvent;
use App\Filament\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EditProfile;
use App\Filament\Widgets\RememberedDevicesWidget;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\MfaRememberedDevice;
use App\Models\User;
use App\Support\Mfa\MfaReset;
use App\Support\Mfa\RememberedDevices;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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
            ->assertDontSee('Mozilla/5.0');
    }
}
