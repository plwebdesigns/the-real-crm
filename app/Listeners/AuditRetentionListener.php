<?php

namespace App\Listeners;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Events\ModelsPruned;

class AuditRetentionListener
{
    public function handle(ModelsPruned $event): void
    {
        if ($event->model !== AuditLog::class || $event->count < 1) {
            return;
        }

        app(AuditLogger::class)->record(
            AuditEvent::Pruned,
            null,
            metadata: [
                'count' => $event->count,
                'retention_months' => (int) config('audit.retention_months'),
            ],
            actorLabel: 'Retention prune',
            channel: AuditChannel::System,
        );
    }
}
