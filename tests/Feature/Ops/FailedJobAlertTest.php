<?php

namespace Tests\Feature\Ops;

use App\Mail\LeadMessage;
use App\Mail\OpsAlertMail;
use App\Models\User;
use App\Notifications\BackgroundJobFailed;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FailedJobAlertTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const Secret = 'lead-secret-body-do-not-leak@example.com';

    public function test_a_failed_job_notifies_each_active_broker_and_super_admin(): void
    {
        $broker = User::factory()->broker()->create();
        $admin = User::factory()->superAdmin()->create();
        $deactivated = User::factory()->broker()->deactivated()->create();
        $manager = User::factory()->officeManager()->create();
        $agent = User::factory()->create();

        $this->failJob();

        $this->assertSame(1, $broker->notifications()->count());
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $deactivated->notifications()->count());
        $this->assertSame(0, $manager->notifications()->count());
        $this->assertSame(0, $agent->notifications()->count());

        $stored = json_encode($broker->notifications()->first()->data);
        $this->assertIsString($stored);
        $this->assertStringContainsString('LeadMessage', $stored);
        $this->assertStringContainsString('System status', $stored);
        $this->assertStringNotContainsString(self::Secret, $stored);
    }

    public function test_a_repeat_inside_thirty_minutes_is_grouped_into_the_next_alert(): void
    {
        Notification::fake();
        Mail::fake();

        $broker = User::factory()->broker()->create();
        config(['ops.alert_email' => 'ops@example.com']);
        $this->freezeTime();

        $this->failJob();
        $this->failJob();

        Notification::assertSentToTimes($broker, BackgroundJobFailed::class, 1);
        Notification::assertSentTo(
            $broker,
            BackgroundJobFailed::class,
            function (BackgroundJobFailed $notification, array $channels): bool {
                return $channels === ['database']
                    && $notification->skipped === 0
                    && str_contains($notification->summary(), 'LeadMessage')
                    && ! str_contains($notification->summary(), self::Secret)
                    && ! str_contains((string) json_encode($notification->toDatabase(new User)), self::Secret);
            },
        );
        Mail::assertSent(OpsAlertMail::class, function (OpsAlertMail $mail): bool {
            return $mail->hasTo('ops@example.com')
                && $mail->skipped === 0
                && ! str_contains($mail->render(), self::Secret);
        });
        Mail::assertNotQueued(OpsAlertMail::class);

        $this->travel(31)->minutes();
        $this->failJob();

        Notification::assertSentToTimes($broker, BackgroundJobFailed::class, 2);
        $sent = Notification::sent($broker, BackgroundJobFailed::class);
        $this->assertSame(1, $sent->last()->skipped);
        $this->assertStringContainsString('and 1 more', $sent->last()->summary());

        $mails = Mail::sent(OpsAlertMail::class);
        $this->assertCount(2, $mails);
        $this->assertSame(1, $mails->last()->skipped);
        $this->assertStringContainsString('and 1 more', $mails->last()->render());
    }

    public function test_an_empty_ops_alert_email_does_not_send_mail(): void
    {
        Mail::fake();
        Notification::fake();

        User::factory()->broker()->create();
        config(['ops.alert_email' => '']);

        $this->failJob();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_broken_mailer_still_stores_the_in_app_notification(): void
    {
        $broker = User::factory()->broker()->create();
        config(['ops.alert_email' => 'ops@example.com']);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp down'));

        $this->failJob();

        $this->assertSame(1, $broker->notifications()->count());
        $stored = json_encode($broker->notifications()->first()->data);
        $this->assertIsString($stored);
        $this->assertStringNotContainsString(self::Secret, $stored);
    }

    private function failJob(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn(LeadMessage::class);
        $job->shouldReceive('getQueue')->andReturn('default');
        $job->shouldReceive('payload')->andReturn([
            'displayName' => LeadMessage::class,
            'data' => ['command' => self::Secret],
        ]);
        $job->shouldReceive('getRawBody')->andReturn(self::Secret);

        event(new JobFailed('database', $job, new RuntimeException(self::Secret)));
    }
}
