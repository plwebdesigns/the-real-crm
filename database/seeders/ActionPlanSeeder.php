<?php

namespace Database\Seeders;

use App\Enums\ActionPlanTrigger;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Models\ActionPlan;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use App\Support\ActionPlanEnroller;
use DateTimeInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ActionPlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $downtown = Location::query()->where('name', 'Downtown')->first();
        $demo = User::query()->where('email', 'demo@example.com')->first();
        $contacted = LeadStatus::query()->where('slug', 'contacted')->first();

        if (! $downtown instanceof Location || ! $contacted instanceof LeadStatus) {
            return;
        }

        $buyerPlan = ActionPlan::query()->updateOrCreate(
            [
                'location_id' => $downtown->id,
                'name' => 'New buyer 14-day',
            ],
            [
                'trigger_type' => ActionPlanTrigger::NewLead,
                'trigger_lead_type' => SaleType::Buyer,
                'trigger_lead_status_id' => null,
                'trigger_lead_source_id' => null,
                'is_active' => true,
            ],
        );
        $this->syncSteps($buyerPlan, [
            [
                'position' => 1,
                'task_type' => TaskType::Call,
                'offset_minutes' => 0,
                'note_template' => 'Call {first_name}. They came in from {source}.',
            ],
            [
                'position' => 2,
                'task_type' => TaskType::Email,
                'offset_minutes' => 2 * 24 * 60,
                'note_template' => 'Email {first_name} the listings that match what they asked for.',
            ],
        ]);

        $checkIn = ActionPlan::query()->updateOrCreate(
            [
                'location_id' => $downtown->id,
                'name' => 'Contacted check-in',
            ],
            [
                'trigger_type' => ActionPlanTrigger::StatusChange,
                'trigger_lead_status_id' => $contacted->id,
                'trigger_lead_type' => null,
                'trigger_lead_source_id' => null,
                'is_active' => true,
            ],
        );
        $this->syncSteps($checkIn, [
            [
                'position' => 1,
                'task_type' => TaskType::Text,
                'offset_minutes' => 0,
                'note_template' => 'Text {first_name} to check in after the first conversation.',
            ],
        ]);

        if (! $demo instanceof User) {
            return;
        }

        $lead = $demo->leads()->orderBy('leads.id')->first();

        if (! $lead instanceof Lead) {
            return;
        }

        $clock = SeedClock::fromConnection(DB::connection());
        $adjust = fn (DateTimeInterface $timestamp): DateTimeInterface => $clock->at($timestamp);
        $enroller = app(ActionPlanEnroller::class);

        foreach ([$buyerPlan, $checkIn] as $plan) {
            if ($lead->activeActionPlanEnrollments()->where('action_plan_id', $plan->id)->exists()) {
                continue;
            }

            $enroller->enroll(
                $lead,
                $plan,
                startedAt: now()->setTime(9, 0),
                adjustTimestamp: $adjust,
            );
        }
    }

    /**
     * @param  list<array{position: int, task_type: TaskType, offset_minutes: int, note_template: string}>  $steps
     */
    private function syncSteps(ActionPlan $plan, array $steps): void
    {
        $plan->steps()->delete();

        foreach ($steps as $step) {
            $plan->steps()->create($step);
        }
    }
}
