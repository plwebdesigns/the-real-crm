<?php

namespace Database\Seeders;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Seeder;

class AuditLogSeeder extends Seeder
{
    /**
     * A short sample so the audit log is not empty after the nightly demo reset.
     * Seeding itself does not record every inserted lead.
     */
    public function run(): void
    {
        $downtown = Location::query()->where('name', 'Downtown')->first();
        $westside = Location::query()->where('name', 'Westside')->first();
        $broker = User::query()->where('email', 'broker@example.com')->first();
        $manager = User::query()->where('email', 'downtownadmin@example.com')->first();
        $agent = User::query()->where('email', 'demo@example.com')->first();
        $lead = $downtown instanceof Location
            ? Lead::query()->where('location_id', $downtown->id)->first()
            : null;

        if ($broker instanceof User) {
            $this->row(AuditEvent::Login, AuditChannel::Web, $broker, $broker->location_id, 'user', $broker->id, $broker->name, now()->subHours(2));
        }

        if ($manager instanceof User) {
            $this->row(AuditEvent::Login, AuditChannel::Web, $manager, $manager->location_id, 'user', $manager->id, $manager->name, now()->subHour());
        }

        if ($agent instanceof User && $lead instanceof Lead) {
            AuditLog::query()->create([
                'occurred_at' => now()->subMinutes(40),
                'event' => AuditEvent::Updated,
                'channel' => AuditChannel::Web,
                'actor_user_id' => $agent->id,
                'actor_name' => $agent->name,
                'actor_role' => $agent->role?->value,
                'location_id' => $lead->location_id,
                'subject_type' => 'lead',
                'subject_id' => $lead->id,
                'subject_label' => trim($lead->first_name.' '.$lead->last_name),
                'changes' => [
                    'phone' => ['old' => '305-555-0100', 'new' => '305-555-0199'],
                ],
                'ip_address' => '203.0.113.10',
                'user_agent' => 'Demo browser',
            ]);
        }

        if ($manager instanceof User && $downtown instanceof Location) {
            AuditLog::query()->create([
                'occurred_at' => now()->subMinutes(20),
                'event' => AuditEvent::Exported,
                'channel' => AuditChannel::Web,
                'actor_user_id' => $manager->id,
                'actor_name' => $manager->name,
                'actor_role' => $manager->role?->value,
                'location_id' => $downtown->id,
                'subject_label' => 'Commission statement',
                'metadata' => [
                    'export_type' => 'commission_statement',
                    'row_count' => 12,
                    'filters' => ['period' => 'year_to_date'],
                ],
                'ip_address' => '203.0.113.20',
                'user_agent' => 'Demo browser',
            ]);
        }

        if ($westside instanceof Location) {
            AuditLog::query()->create([
                'occurred_at' => now()->subMinutes(10),
                'event' => AuditEvent::LoginFailed,
                'channel' => AuditChannel::Web,
                'actor_label' => null,
                'location_id' => $westside->id,
                'metadata' => [
                    'email' => 'westsideadmin@example.com',
                ],
                'ip_address' => '198.51.100.8',
                'user_agent' => 'Demo browser',
            ]);
        }
    }

    private function row(
        AuditEvent $event,
        AuditChannel $channel,
        User $actor,
        ?int $locationId,
        string $subjectType,
        int $subjectId,
        string $subjectLabel,
        mixed $when,
    ): void {
        AuditLog::query()->create([
            'occurred_at' => $when,
            'event' => $event,
            'channel' => $channel,
            'actor_user_id' => $actor->id,
            'actor_name' => $actor->name,
            'actor_role' => $actor->role?->value,
            'location_id' => $locationId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_label' => $subjectLabel,
            'ip_address' => '203.0.113.4',
            'user_agent' => 'Demo browser',
        ]);
    }
}
