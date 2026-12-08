<?php

namespace Tests\Feature\Ops;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\SystemStatus;
use App\Mail\OpsTestMail;
use App\Models\FailedJob;
use App\Models\SystemHeartbeat;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SystemStatusPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['demo.nightly_reset' => false]);
    }

    public function test_a_guest_is_redirected_from_system_status(): void
    {
        $this->get(SystemStatus::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_an_agent_cannot_open_system_status_or_see_it_in_navigation(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(SystemStatus::getUrl(isAbsolute: false))
            ->assertForbidden();

        $this->actingAs($agent)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertDontSee('System status');
    }

    public function test_an_office_manager_cannot_open_system_status_or_see_it_in_navigation(): void
    {
        $manager = User::factory()->officeManager()->create();

        $this->actingAs($manager)
            ->get(SystemStatus::getUrl(isAbsolute: false))
            ->assertForbidden();

        $this->actingAs($manager)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertDontSee('System status');
    }

    public function test_a_broker_can_open_system_status(): void
    {
        $broker = User::factory()->broker()->create();
        $this->rememberScheduler();

        $this->actingAs($broker)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee('System status');

        Livewire::actingAs($broker)
            ->test(SystemStatus::class)
            ->assertSee('System status')
            ->assertSee('Checks')
            ->assertSee('Jan 15, 2026 3:04 PM EST')
            ->assertSee('Reminders')
            ->assertSee('Mail')
            ->assertSee('No failed jobs');
    }

    public function test_a_super_admin_can_open_system_status(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(Analytics::getUrl())
            ->assertOk()
            ->assertSee('System status');

        Livewire::actingAs($admin)
            ->test(SystemStatus::class)
            ->assertSee('Nightly demo reset: off');
    }

    public function test_the_failed_job_list_shows_the_class_and_the_first_exception_line(): void
    {
        $broker = User::factory()->broker()->create();
        $this->rememberScheduler();
        $this->failedJob();

        Livewire::actingAs($broker)
            ->test(SystemStatus::class)
            ->assertSee('LeadMessage')
            ->assertSee('RuntimeException: <script>alert(1)</script> broke the send')
            ->assertDontSee('#0 /vendor/framework/stack.php', false)
            ->assertDontSee('payload-secret-marker', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $component = Livewire::actingAs($broker)->test(SystemStatus::class);
        $names = array_keys($component->instance()->getTable()->getFlatActions());

        $this->assertContains('retry', $names);
        $this->assertNotContains('delete', $names);
    }

    public function test_retry_failed_job_puts_that_job_back_on_the_queue(): void
    {
        $broker = User::factory()->broker()->create();
        $failed = $this->failedJob();

        Livewire::actingAs($broker)
            ->test(SystemStatus::class)
            ->callAction(TestAction::make('retry')->table($failed))
            ->assertNotified('Failed job queued for retry');

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $failed->uuid]);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'default']);
    }

    public function test_retry_all_requeues_every_failed_job(): void
    {
        $broker = User::factory()->broker()->create();
        $this->failedJob();
        $this->failedJob();

        Livewire::actingAs($broker)
            ->test(SystemStatus::class)
            ->callAction('retryAll')
            ->assertNotified('Failed jobs queued for retry');

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_send_test_email_queues_a_message_for_the_current_user_only(): void
    {
        Mail::fake();

        $broker = User::factory()->broker()->create(['email' => 'broker@example.com']);
        $other = User::factory()->superAdmin()->create(['email' => 'other@example.com']);

        Livewire::actingAs($broker)
            ->test(SystemStatus::class)
            ->callAction('sendTestEmail')
            ->assertNotified('Test email queued');

        Mail::assertQueued(OpsTestMail::class, function (OpsTestMail $mail) use ($broker, $other): bool {
            return $mail->hasTo($broker->email) && ! $mail->hasTo($other->email);
        });
        Mail::assertNothingSent();
    }

    private function rememberScheduler(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 20:04:00', 'UTC'));

        SystemHeartbeat::factory()->scheduler()->create([
            'recorded_at' => now(),
        ]);
    }

    private function failedJob(): FailedJob
    {
        return FailedJob::query()->create([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => [
                'displayName' => 'App\\Mail\\LeadMessage',
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['marker' => 'payload-secret-marker'],
                'attempts' => 1,
            ],
            'exception' => "RuntimeException: <script>alert(1)</script> broke the send\n#0 /vendor/framework/stack.php",
            'failed_at' => now(),
        ]);
    }
}
