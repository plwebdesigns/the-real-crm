<?php

namespace App\Support\Audit;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Models\User;

/**
 * Request-scoped overrides for the audit writer.
 */
final class AuditContext
{
    public bool $suspended = false;

    public ?string $batchId = null;

    public ?AuditEvent $leadEvent = null;

    public ?AuditChannel $channel = null;

    public ?string $actorLabel = null;

    public bool $actorLocked = false;

    public ?User $actor = null;

    public bool $suppressMfaEvents = false;

    public function suspend(): void
    {
        $this->suspended = true;
    }

    public function resume(): void
    {
        $this->suspended = false;
    }

    public function clearBatch(): void
    {
        $this->batchId = null;
        $this->leadEvent = null;
    }
}
