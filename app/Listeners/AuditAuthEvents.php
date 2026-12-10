<?php

namespace App\Listeners;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Audit\DemoPrivacy;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;

class AuditAuthEvents
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, [self::class, 'login']);
        $events->listen(Failed::class, [self::class, 'failed']);
        $events->listen(Logout::class, [self::class, 'logout']);
        $events->listen(Lockout::class, [self::class, 'lockout']);
        $events->listen(PasswordReset::class, [self::class, 'passwordReset']);
    }

    public function login(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        app(AuditLogger::class)->record(AuditEvent::Login, $event->user);
    }

    public function failed(Failed $event): void
    {
        $email = $event->credentials['email'] ?? null;

        app(AuditLogger::class)->record(
            AuditEvent::LoginFailed,
            $event->user instanceof User ? $event->user : null,
            metadata: [
                'email' => DemoPrivacy::email(is_string($email) ? $email : null),
            ],
        );
    }

    public function logout(Logout $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        app(AuditLogger::class)->record(AuditEvent::Logout, $event->user);
    }

    public function lockout(Lockout $event): void
    {
        $email = $event->request->input('email');

        app(AuditLogger::class)->record(AuditEvent::Lockout, null, [], [
            'email' => DemoPrivacy::email(is_string($email) ? $email : null),
        ]);
    }

    public function passwordReset(PasswordReset $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        app(AuditLogger::class)->record(
            AuditEvent::PasswordReset,
            $event->user,
            channel: AuditChannel::Web,
        );
    }
}
