<?php

namespace App\Console\Commands;

use App\Enums\AuditChannel;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Mfa\MfaReset;
use Illuminate\Console\Command;

class ResetMfaCommand extends Command
{
    protected $signature = 'mfa:reset {email : The account that is locked out} {--force : Skip the confirmation prompt}';

    protected $description = 'Clear MFA, remembered devices, and sessions for a locked-out user';

    public function handle(MfaReset $reset, AuditContext $context): int
    {
        $email = (string) $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User) {
            $this->components->error("No user found for {$email}.");

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Reset MFA for {$user->email}? They will sign in with a password and set MFA up again.")) {
            $this->components->info('Nothing was changed.');

            return self::SUCCESS;
        }

        $actor = User::query()->where('role', 'super_admin')->whereNull('deactivated_at')->orderBy('id')->first();

        if (! $actor instanceof User) {
            $actor = $user;
        }

        $context->channel = AuditChannel::System;
        $context->actorLabel = 'Break-glass mfa:reset';
        $context->actorLocked = true;
        $context->actor = null;

        $reset->reset($actor, $user, 'break_glass');

        $this->components->info("MFA was reset for {$user->email}. Remembered devices and browser sessions were cleared.");

        return self::SUCCESS;
    }
}
