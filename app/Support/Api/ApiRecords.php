<?php

namespace App\Support\Api;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Sale;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;

/**
 * Visibility for one API record: the same scope the panel uses, then the token pin.
 * A miss is a 404 so another office cannot tell the record exists.
 */
final class ApiRecords
{
    public function lead(ApiContext $context, int $id): Lead
    {
        $lead = Lead::query()->withTrashed()->find($id);

        if (! $lead instanceof Lead || ! $this->leadIsVisible($context, $lead)) {
            abort(404);
        }

        return $lead;
    }

    public function leadIsVisible(ApiContext $context, Lead $lead): bool
    {
        if (! $this->pinAllows($context, $lead->location_id)) {
            return false;
        }

        return Lead::query()
            ->withTrashed()
            ->visibleTo($context->user)
            ->whereKey($lead->id)
            ->exists();
    }

    public function task(ApiContext $context, int $id): Task
    {
        $task = Task::query()->find($id);

        if (! $task instanceof Task || ! $this->taskIsVisible($context, $task)) {
            abort(404);
        }

        return $task;
    }

    public function taskIsVisible(ApiContext $context, Task $task): bool
    {
        $lead = $task->lead()->withTrashed()->first();

        return $lead instanceof Lead && $this->leadIsVisible($context, $lead);
    }

    public function activity(ApiContext $context, int $id): LeadActivity
    {
        $activity = LeadActivity::query()->find($id);

        if (! $activity instanceof LeadActivity || ! $this->activityIsVisible($context, $activity)) {
            abort(404);
        }

        return $activity;
    }

    public function activityIsVisible(ApiContext $context, LeadActivity $activity): bool
    {
        $lead = $activity->lead()->withTrashed()->first();

        return $lead instanceof Lead && $this->leadIsVisible($context, $lead);
    }

    public function sale(ApiContext $context, int $id): Sale
    {
        $sale = Sale::query()->find($id);

        if (! $sale instanceof Sale || ! $this->saleIsVisible($context, $sale)) {
            abort(404);
        }

        return $sale;
    }

    public function saleIsVisible(ApiContext $context, Sale $sale): bool
    {
        if (! $this->pinAllows($context, $sale->location_id)) {
            return false;
        }

        return Sale::query()
            ->visibleTo($context->user)
            ->whereKey($sale->id)
            ->exists();
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    public function constrainLeads(Builder $query, ApiContext $context): Builder
    {
        $query->visibleTo($context->user);

        if ($context->pinnedLocationId !== null) {
            $query->where($query->qualifyColumn('location_id'), $context->pinnedLocationId);
        }

        return $query;
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    public function constrainSales(Builder $query, ApiContext $context): Builder
    {
        $query->visibleTo($context->user);

        if ($context->pinnedLocationId !== null) {
            $query->where($query->qualifyColumn('location_id'), $context->pinnedLocationId);
        }

        return $query;
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function constrainTasks(Builder $query, ApiContext $context): Builder
    {
        $query->visibleTo($context->user);

        if ($context->pinnedLocationId !== null) {
            $pin = $context->pinnedLocationId;
            $query->whereHas(
                'lead',
                fn (Builder $lead): Builder => $lead->where('location_id', $pin),
            );
        }

        return $query;
    }

    private function pinAllows(ApiContext $context, mixed $locationId): bool
    {
        if ($context->pinnedLocationId === null) {
            return true;
        }

        return $locationId !== null && (int) $locationId === $context->pinnedLocationId;
    }
}
