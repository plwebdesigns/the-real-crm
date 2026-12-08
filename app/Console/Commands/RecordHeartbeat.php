<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:heartbeat')]
#[Description('Let the scheduler record that it ran')]
class RecordHeartbeat extends Command
{
    /**
     * The scheduler records the row from ScheduledTaskFinished. Running this
     * command by hand does not, because that event only fires from schedule:run.
     */
    public function handle(): int
    {
        $this->components->info('Scheduler heartbeat.');

        return self::SUCCESS;
    }
}
