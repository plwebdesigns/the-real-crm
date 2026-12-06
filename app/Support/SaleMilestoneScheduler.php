<?php

namespace App\Support;

use App\Enums\MilestoneAnchor;
use App\Enums\MilestoneStatus;
use App\Models\MilestoneTemplate;
use App\Models\MilestoneTemplateStep;
use App\Models\Sale;
use App\Models\SaleMilestone;
use App\Models\User;

/**
 * Applies an office template and keeps open milestone dates on the sale's anchors.
 *
 * Called from Sale::saved so a date change outside the edit form still recalculates.
 */
class SaleMilestoneScheduler
{
    public const string Missing = 'missing';

    public const string Replace = 'replace';

    public function sync(Sale $sale): void
    {
        if ($this->shouldAutoApply($sale)) {
            $template = MilestoneTemplate::query()->defaultForSale($sale)->first();

            if ($template instanceof MilestoneTemplate) {
                $this->apply($sale, $template, self::Missing);
            }
        }

        if ($sale->wasRecentlyCreated || $sale->wasChanged(['contracted_at', 'expected_close_at'])) {
            $this->recalculate($sale);
        }

        $status = $sale->isPending() ? 'pending' : $sale->statusSlug();

        if ($status === 'closed' && ($sale->wasRecentlyCreated || $sale->wasChanged('sale_status_id'))) {
            $this->completeClosing($sale);
        }

        if ($status === 'cancelled' && ($sale->wasRecentlyCreated || $sale->wasChanged('sale_status_id'))) {
            $this->skipOpen($sale);
        }
    }

    /**
     * Stamp a completed checklist onto a sale that is already closed.
     *
     * Close-anchored steps use the actual close date without writing
     * expected_close_at, which stays empty on closed sales.
     */
    public function stampCompleted(Sale $sale, MilestoneTemplate $template): void
    {
        $originalClose = $sale->expected_close_at;

        if ($sale->expected_close_at === null && $sale->closed_at !== null) {
            $sale->expected_close_at = $sale->closed_at;
        }

        $this->apply($sale, $template, self::Missing);

        $sale->expected_close_at = $originalClose;
        $sale->syncOriginalAttribute('expected_close_at');

        $actor = $this->actor($sale);

        if (! $actor instanceof User) {
            return;
        }

        $sale->milestones()->get()->each(function (SaleMilestone $milestone) use ($actor): void {
            $milestone->markCompleted($actor);
        });
    }

    public function apply(Sale $sale, MilestoneTemplate $template, string $mode): void
    {
        if ($mode === self::Replace) {
            $sale->milestones()->get()->each(function (SaleMilestone $milestone): void {
                $milestone->delete();
            });
            $sale->unsetRelation('milestones');
        }

        $existing = $sale->milestones()->pluck('slug')->all();
        $cap = $this->checklistCap($sale, $template);

        foreach ($template->steps()->get() as $step) {
            if (in_array($step->slug, $existing, true)) {
                continue;
            }

            $anchorDate = $step->anchor === MilestoneAnchor::Contract
                ? $sale->contracted_at
                : $sale->expected_close_at;
            $dueOn = $step->anchor->dueOn($anchorDate, $step->offset_days);

            if ($step->anchor === MilestoneAnchor::Contract) {
                $dueOn = $this->capDueOn($dueOn, $cap);
            }

            $milestone = $sale->milestones()->create([
                'name' => $step->name,
                'slug' => $step->slug,
                'sort_order' => $step->sort_order,
                'anchor' => $step->anchor,
                'offset_days' => $step->offset_days,
                'is_required' => $step->is_required,
                'due_on' => $dueOn,
                'due_date_overridden' => false,
                'status' => MilestoneStatus::Open,
            ]);

            $milestone->syncReminderTask();
        }
    }

    public function recalculate(Sale $sale): void
    {
        $cap = $this->checklistCap($sale);
        $sale->milestones()
            ->where('status', MilestoneStatus::Open->value)
            ->where('due_date_overridden', false)
            ->get()
            ->each(function (SaleMilestone $milestone) use ($sale, $cap): void {
                $dueOn = $milestone->calculatedDueOn($sale);

                if ($milestone->anchor === MilestoneAnchor::Contract) {
                    $dueOn = $this->capDueOn($dueOn, $cap);
                }

                $current = $milestone->due_on?->toDateString();

                if ($current === $dueOn) {
                    return;
                }

                $milestone->due_on = $dueOn;
                $milestone->save();
                $milestone->syncReminderTask();
            });
    }

    public function syncTasks(Sale $sale): void
    {
        $sale->milestones()->get()->each(function (SaleMilestone $milestone): void {
            $milestone->syncReminderTask();
        });
    }

    private function shouldAutoApply(Sale $sale): bool
    {
        if (! $sale->isPending() || $sale->contracted_at === null) {
            return false;
        }

        if ($sale->milestones()->exists()) {
            return false;
        }

        return $sale->wasRecentlyCreated
            || $sale->wasChanged('contracted_at')
            || $sale->wasChanged('sale_status_id');
    }

    private function completeClosing(Sale $sale): void
    {
        $actor = $this->actor($sale);

        $sale->milestones()
            ->where('status', MilestoneStatus::Open->value)
            ->where(function ($query): void {
                $query->where('slug', 'closing')
                    ->orWhere('name', 'Closing');
            })
            ->get()
            ->each(function (SaleMilestone $milestone) use ($actor): void {
                $milestone->markCompleted($actor);
            });
    }

    /**
     * Latest date a contract-anchored step may use so it does not land after clear to close.
     *
     * A clear-to-close step supplies the cap. Without one, the expected close does.
     * A missing date means there is nothing to cap against.
     */
    private function checklistCap(Sale $sale, ?MilestoneTemplate $template = null): ?string
    {
        $clear = $sale->milestones()->where('slug', 'clear_to_close')->first();

        if ($clear instanceof SaleMilestone) {
            if ($clear->due_date_overridden || ! $clear->isOpen()) {
                return $clear->due_on?->toDateString();
            }

            return $clear->calculatedDueOn($sale);
        }

        if ($template instanceof MilestoneTemplate) {
            $step = $template->steps()->where('slug', 'clear_to_close')->first();

            if ($step instanceof MilestoneTemplateStep) {
                $anchorDate = $step->anchor === MilestoneAnchor::Close
                    ? $sale->expected_close_at
                    : $sale->contracted_at;

                return $step->anchor->dueOn($anchorDate, $step->offset_days);
            }
        }

        return $sale->expected_close_at?->toDateString();
    }

    private function capDueOn(?string $dueOn, ?string $cap): ?string
    {
        if ($dueOn === null || $cap === null || $dueOn <= $cap) {
            return $dueOn;
        }

        return $cap;
    }

    private function skipOpen(Sale $sale): void
    {
        $actor = $this->actor($sale);

        if (! $actor instanceof User) {
            return;
        }

        $sale->milestones()
            ->where('status', MilestoneStatus::Open->value)
            ->get()
            ->each(function (SaleMilestone $milestone) use ($actor): void {
                $milestone->markSkipped($actor);
            });
    }

    private function actor(Sale $sale): ?User
    {
        $user = auth()->user();

        if ($user instanceof User) {
            return $user;
        }

        return $sale->primaryAgent();
    }
}
