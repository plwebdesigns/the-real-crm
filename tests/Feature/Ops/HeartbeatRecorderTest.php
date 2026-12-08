<?php

namespace Tests\Feature\Ops;

use App\Mail\LeadMessage;
use App\Models\SystemHeartbeat;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Mockery;
use ReflectionFunction;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class HeartbeatRecorderTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_finished_heartbeat_task_records_the_scheduler_row(): void
    {
        event(new ScheduledTaskFinished($this->scheduledTask('app:heartbeat'), 0.2));

        $row = SystemHeartbeat::query()->where('key', SystemHeartbeat::Scheduler)->first();

        $this->assertNotNull($row);
        $this->assertNull($row->status);
    }

    public function test_reminder_runs_record_ok_and_then_failed(): void
    {
        $task = $this->scheduledTask('tasks:send-due-reminders');

        event(new ScheduledTaskFinished($task, 0.2));

        $this->assertSame(
            SystemHeartbeat::StatusOk,
            SystemHeartbeat::query()->where('key', SystemHeartbeat::Reminders)->value('status'),
        );

        $this->travel(31)->seconds();

        event(new ScheduledTaskFailed($task, new RuntimeException('reminder failed')));

        $this->assertSame(
            SystemHeartbeat::StatusFailed,
            SystemHeartbeat::query()->where('key', SystemHeartbeat::Reminders)->value('status'),
        );
    }

    public function test_worker_loop_heartbeats_are_written_at_most_every_thirty_seconds(): void
    {
        $this->freezeTime();

        event(new Looping('database', 'default'));
        event(new ScheduledTaskFinished($this->scheduledTask('app:heartbeat'), 0.1));

        $this->assertNotNull(SystemHeartbeat::query()->where('key', SystemHeartbeat::QueueWorker)->first());
        $this->assertNotNull(SystemHeartbeat::query()->where('key', SystemHeartbeat::Scheduler)->first());

        $recordedAt = SystemHeartbeat::query()->where('key', SystemHeartbeat::QueueWorker)->value('recorded_at');

        $this->travel(1)->seconds();
        event(new Looping('database', 'default'));

        $this->assertSame(
            $recordedAt->getTimestamp(),
            SystemHeartbeat::query()->where('key', SystemHeartbeat::QueueWorker)->first()->recorded_at->getTimestamp(),
        );

        $this->travel(31)->seconds();
        event(new Looping('database', 'default'));

        $this->assertSame(
            now()->getTimestamp(),
            SystemHeartbeat::query()->where('key', SystemHeartbeat::QueueWorker)->first()->recorded_at->getTimestamp(),
        );
    }

    public function test_schedule_run_records_the_scheduler_heartbeat(): void
    {
        $this->travelTo('2026-06-15 14:07:00');

        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertNotNull(SystemHeartbeat::query()->where('key', SystemHeartbeat::Scheduler)->first());
        $this->assertNull(SystemHeartbeat::query()->where('key', SystemHeartbeat::Reminders)->first());
    }

    public function test_a_processed_job_records_the_class_name_only(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn(LeadMessage::class);

        event(new JobProcessed('database', $job));

        $row = SystemHeartbeat::query()->where('key', SystemHeartbeat::QueueJob)->first();

        $this->assertNotNull($row);
        $this->assertSame(['job' => 'LeadMessage'], $row->meta);
    }

    public function test_a_sent_message_records_the_mailer_name(): void
    {
        Mail::raw('Hello', function (Message $message): void {
            $message->to('person@example.com')->subject('Hi');
        });

        $row = SystemHeartbeat::query()->where('key', SystemHeartbeat::MailSent)->first();

        $this->assertNotNull($row);
        $this->assertSame(['mailer' => 'array'], $row->meta);
    }

    public function test_the_heartbeat_schedule_pings_forge_only_when_the_url_is_set(): void
    {
        $this->assertSame([], $this->afterCallbacks($this->scheduledTask('app:heartbeat')));

        config(['ops.forge_heartbeat_url' => 'https://forge.example.test/heartbeat/abc']);
        ScheduleFacade::clearResolvedInstances();
        $this->app->forgetInstance(Schedule::class);

        require base_path('routes/console.php');

        $callbacks = $this->afterCallbacks($this->scheduledTask('app:heartbeat'));

        $this->assertCount(1, $callbacks);
        $variables = (new ReflectionFunction($callbacks[0]))->getStaticVariables();
        $this->assertSame('https://forge.example.test/heartbeat/abc', $variables['url'] ?? null);
    }

    private function scheduledTask(string $needle): Event
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, $needle));

        $this->assertInstanceOf(Event::class, $event);

        return $event;
    }

    /**
     * @return list<object>
     */
    private function afterCallbacks(Event $event): array
    {
        $callbacks = (new ReflectionProperty($event, 'afterCallbacks'))->getValue($event);

        return is_array($callbacks) ? array_values($callbacks) : [];
    }
}
