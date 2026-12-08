<?php

namespace Tests\Feature\Ops;

use App\Models\SystemHeartbeat;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthCheckCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @var list<string>
     */
    private const CheckKeys = [
        'environment',
        'config_cached',
        'mailer',
        'from_address',
        'inbound',
        'scheduler',
        'queue_worker',
        'queue_backlog',
        'failed_jobs',
        'nightly_reset',
        'database',
    ];

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';

        parent::tearDown();
    }

    public function test_warnings_do_not_fail_the_command(): void
    {
        $this->freezeTime();
        config(['demo.nightly_reset' => false]);
        SystemHeartbeat::factory()->scheduler()->create([
            'recorded_at' => now()->subSeconds(600),
        ]);
        SystemHeartbeat::factory()->queueWorker()->create();

        $this->assertSame(0, Artisan::call('app:health', ['--json' => true]));

        $report = $this->healthJson();
        $this->assertTrue($report['ok']);
        $this->assertSame('warn', $this->check($report, 'scheduler')['status']);
        $this->assertSame('warn', $this->check($report, 'config_cached')['status']);
    }

    public function test_staging_with_debug_on_stays_ok(): void
    {
        $this->freezeTime();
        $this->app['env'] = 'staging';
        config([
            'app.debug' => true,
            'demo.nightly_reset' => false,
        ]);
        SystemHeartbeat::factory()->scheduler()->create();
        SystemHeartbeat::factory()->queueWorker()->create();

        $this->assertSame(0, Artisan::call('app:health', ['--json' => true]));
        $this->assertSame('ok', $this->check($this->healthJson(), 'environment')['status']);
    }

    public function test_log_mailer_in_production_fails_the_health_check(): void
    {
        $this->prepareProduction();
        config(['mail.default' => 'log']);

        $this->assertSame(1, Artisan::call('app:health', ['--json' => true]));

        $check = $this->check($this->healthJson(), 'mailer');
        $this->assertSame('fail', $check['status']);
        $this->assertSame('log mailer in production', $check['summary']);
    }

    public function test_a_stale_scheduler_fails_the_health_check(): void
    {
        $this->freezeTime();
        config(['demo.nightly_reset' => false]);
        SystemHeartbeat::factory()->scheduler()->create([
            'recorded_at' => now()->subSeconds(601),
        ]);
        SystemHeartbeat::factory()->queueWorker()->create();

        $this->assertSame(1, Artisan::call('app:health', ['--json' => true]));

        $this->assertSame('fail', $this->check($this->healthJson(), 'scheduler')['status']);
    }

    public function test_a_stale_worker_fails_the_health_check(): void
    {
        $this->freezeTime();
        config(['demo.nightly_reset' => false]);
        SystemHeartbeat::factory()->scheduler()->create();
        SystemHeartbeat::factory()->queueWorker()->create([
            'recorded_at' => now()->subMinutes(11),
        ]);

        $this->assertSame(1, Artisan::call('app:health', ['--json' => true]));

        $this->assertSame('fail', $this->check($this->healthJson(), 'queue_worker')['status']);
    }

    public function test_a_pending_job_older_than_ten_minutes_fails_the_worker_check(): void
    {
        $this->freezeTime();
        config(['demo.nightly_reset' => false]);
        SystemHeartbeat::factory()->scheduler()->create();
        SystemHeartbeat::factory()->queueWorker()->create();
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subMinutes(11)->getTimestamp(),
            'created_at' => now()->subMinutes(11)->getTimestamp(),
        ]);

        $this->assertSame(1, Artisan::call('app:health', ['--json' => true]));

        $check = $this->check($this->healthJson(), 'queue_worker');
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('Oldest pending job is over 10 minutes old', $check['summary']);
    }

    public function test_an_armed_reset_in_production_fails_the_health_check(): void
    {
        $this->prepareProduction();
        config(['demo.nightly_reset' => true]);

        $this->assertSame(1, Artisan::call('app:health', ['--json' => true]));

        $check = $this->check($this->healthJson(), 'nightly_reset');
        $this->assertSame('fail', $check['status']);
        $this->assertSame('Nightly demo reset: ARMED', $check['summary']);
    }

    public function test_json_output_lists_every_check_and_hides_secret_values(): void
    {
        $this->prepareProduction();
        config([
            'mail.default' => 'mailgun',
            'mail.from.address' => 'noreply@mg.example.com',
            'services.mailgun.domain' => 'secret-domain.example',
            'services.mailgun.secret' => 'super-secret-mailgun-key',
            'services.mailgun.webhook_signing_key' => 'signing-key-do-not-print',
            'services.mailgun.inbound_domain' => 'reply.example.com',
            'ops.alert_email' => 'ops-secret@example.com',
            'ops.forge_heartbeat_url' => 'https://forge.example.test/heartbeat/secret-token',
        ]);

        $this->assertSame(0, Artisan::call('app:health', ['--json' => true]));

        $output = Artisan::output();
        $report = json_decode($output, true);

        $this->assertIsArray($report);
        $this->assertTrue($report['ok']);
        $this->assertSame(self::CheckKeys, array_column($report['checks'], 'key'));

        foreach ($report['checks'] as $check) {
            $this->assertSame(['key', 'label', 'status', 'summary'], array_keys($check));
            $this->assertContains($check['status'], ['ok', 'warn', 'fail']);
        }

        $this->assertSame('ok', $this->check($report, 'mailer')['status']);
        $this->assertSame('set', $this->check($report, 'from_address')['summary']);
        $this->assertStringNotContainsString('super-secret-mailgun-key', $output);
        $this->assertStringNotContainsString('signing-key-do-not-print', $output);
        $this->assertStringNotContainsString('secret-domain.example', $output);
        $this->assertStringNotContainsString('noreply@mg.example.com', $output);
        $this->assertStringNotContainsString('ops-secret@example.com', $output);
        $this->assertStringNotContainsString('secret-token', $output);
    }

    private function prepareProduction(): void
    {
        $this->freezeTime();
        $this->app['env'] = 'production';
        config([
            'app.debug' => false,
            'demo.nightly_reset' => false,
            'mail.default' => 'mailgun',
            'mail.from.address' => 'noreply@mg.example.com',
            'services.mailgun.domain' => 'mg.example.com',
            'services.mailgun.secret' => 'secret',
            'services.mailgun.webhook_signing_key' => 'signing',
            'services.mailgun.inbound_domain' => 'reply.example.com',
        ]);
        SystemHeartbeat::factory()->scheduler()->create();
        SystemHeartbeat::factory()->queueWorker()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function healthJson(): array
    {
        $decoded = json_decode(Artisan::output(), true);

        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{key: string, label: string, status: string, summary: string}
     */
    private function check(array $report, string $key): array
    {
        $checks = $report['checks'] ?? null;
        $this->assertIsArray($checks);

        $match = collect($checks)->firstWhere('key', $key);
        $this->assertIsArray($match);

        return $match;
    }
}
