<?php

namespace Tests\Feature;

use App\Jobs\ProcessIntakeLead;
use App\Models\IntakeRequest;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProcessIntakeLeadTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_failed_intake_job_is_stored_in_failed_jobs(): void
    {
        config(['queue.default' => 'database']);
        Queue::setDefaultDriver('database');

        $intakeRequest = IntakeRequest::factory()->create([
            'payload' => [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
            ],
        ]);

        $job = new ProcessIntakeLead($intakeRequest);
        $job->tries = 1;
        dispatch($job);

        $this->artisan('queue:work', [
            '--once' => true,
            '--tries' => 1,
        ]);

        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('leads', 0);
        $this->assertNull($intakeRequest->fresh()->processed_at);
    }
}
