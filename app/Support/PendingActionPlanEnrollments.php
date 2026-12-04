<?php

namespace App\Support;

/**
 * Lead ids whose new-lead plans have not been started yet.
 *
 * The id is recorded when the lead is created and removed once the plans
 * run. Scoped to the container so a queue worker does not keep ids from an
 * earlier job.
 */
class PendingActionPlanEnrollments
{
    /**
     * @var array<int, true>
     */
    private array $leadIds = [];

    public function add(int $leadId): void
    {
        $this->leadIds[$leadId] = true;
    }

    public function has(int $leadId): bool
    {
        return isset($this->leadIds[$leadId]);
    }

    public function pull(int $leadId): bool
    {
        if (! isset($this->leadIds[$leadId])) {
            return false;
        }

        unset($this->leadIds[$leadId]);

        return true;
    }
}
