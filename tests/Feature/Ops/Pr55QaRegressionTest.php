<?php

namespace Tests\Feature\Ops;

use App\Mail\OpsTestMail;
use App\Models\User;
use App\Notifications\BackgroundJobFailed;
use App\Support\Ops\DestructiveCommandGuard;
use App\Support\Ops\HealthReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * CRM QA regression tests for PR #55 (production readiness).
 */
class Pr55QaRegressionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        config(['app.env' => 'testing', 'demo.nightly_reset' => true]);
        DestructiveCommandGuard::apply();

        parent::tearDown();
    }

    /**
     * QA-1: OpsTestMail points a markdown view (<x-mail::message>) at Content(html:),
     * so it throws "No hint path defined for [mail]" whenever a real mailer renders it.
     */
    public function test_qa1_the_ops_test_mail_renders(): void
    {
        $html = (new OpsTestMail)->render();

        $this->assertStringContainsString('test email from The Real CRM', $html);
    }

    /**
     * QA-1: end to end through the database queue with a non-fake mailer.
     */
    public function test_qa1_send_test_email_is_delivered_by_a_worker_without_failing(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'array']);
        $broker = User::factory()->broker()->create();

        Mail::to($broker->email)->queue(new OpsTestMail);
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * QA-2: the JobFailed alert listener runs before queue:work's own listener that
     * writes failed_jobs. If the alert throws, the failed job is deleted from jobs
     * and never logged, so it vanishes.
     */
    public function test_qa2_an_alert_error_does_not_lose_the_failed_job(): void
    {
        config(['queue.default' => 'database']);
        User::factory()->broker()->create();

        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            if ($event->notification instanceof BackgroundJobFailed) {
                throw new RuntimeException('notifications insert failed');
            }
        });

        Pr55QaAlwaysFailingJob::dispatch();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    /**
     * QA-3: `php artisan migrate:fresh --env=staging` on a production server swaps
     * app()->environment() to staging while config('app.env') stays production.
     * With the flag on, the production backstop is skipped.
     */
    public function test_qa3_the_env_option_does_not_lift_the_production_backstop(): void
    {
        $this->app['env'] = 'staging';
        config(['app.env' => 'production', 'demo.nightly_reset' => true]);

        $this->assertTrue(DestructiveCommandGuard::prohibited());
    }

    /**
     * QA-6: the grouped alert reads "... EST. and 3 more".
     */
    public function test_qa6_the_grouped_alert_reads_as_one_sentence(): void
    {
        $summary = (new BackgroundJobFailed('App\\Mail\\LeadMessage', 'default', 3, Carbon::parse('2026-12-08 15:00:00', 'UTC')))->summary();

        $this->assertStringNotContainsString('. and', $summary);
        $this->assertStringContainsString('3 more', $summary);
    }

    /**
     * QA-7: a job delayed into the future (available_at later) is not stuck,
     * even when it was created more than 10 minutes ago.
     */
    public function test_qa7_a_delayed_job_does_not_fail_the_worker_check(): void
    {
        $this->travelTo(now());
        DB::table('system_heartbeats')->insert(['key' => 'queue_worker', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->addHour()->getTimestamp(),
            'created_at' => now()->subMinutes(20)->getTimestamp(),
        ]);

        $worker = collect(app(HealthReport::class)->checks())->firstWhere('key', 'queue_worker');

        $this->assertNotSame('fail', $worker->status);
    }
}

class Pr55QaAlwaysFailingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        throw new RuntimeException('QA forced failure');
    }
}
