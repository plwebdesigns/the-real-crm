<?php

namespace Database\Seeders;

use App\Enums\TaskType;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TaskSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $clock = SeedClock::fromConnection(DB::connection());

        User::query()
            ->whereNotNull('location_id')
            ->orderBy('id')
            ->each(function (User $user) use ($clock): void {
                $this->seedTasksFor($user, $clock);
            });
    }

    private function seedTasksFor(User $user, SeedClock $clock): void
    {
        /** @var Collection<int, Lead> $leads */
        $leads = $user->leads()->with('sale')->orderBy('id')->get();

        if ($leads->isEmpty()) {
            return;
        }

        $withSale = $leads->first(fn (Lead $lead): bool => $lead->sale !== null) ?? $leads->firstOrFail();
        $others = $leads->reject(fn (Lead $lead): bool => $lead->is($withSale))->values();

        $this->createTask(
            $user,
            $withSale,
            TaskType::Call,
            $clock->at(now()->subDays(3)->setTime(10, 0)),
            'Call '.$withSale->first_name.' about the weekend showing and confirm they still want to see the house.',
            attachSale: true,
        );
        $todayLead = $others->get(0) ?? $withSale;
        $this->createTask(
            $user,
            $todayLead,
            TaskType::Email,
            $clock->at(now()->setTime(17, 0)),
            'Send '.$todayLead->first_name.' the updated disclosure packet before the end of the day.',
        );
        $upcomingLead = $others->get(1) ?? $withSale;
        $this->createTask(
            $user,
            $upcomingLead,
            TaskType::Text,
            $clock->at(now()->addDays(2)->setTime(11, 0)),
            'Text '.$upcomingLead->first_name.' a reminder about the inspection and ask if they have questions.',
        );
        $this->createTask(
            $user,
            $withSale,
            TaskType::Call,
            $clock->at(now()->addDays(7)->setTime(14, 0)),
            'Follow up with '.$withSale->first_name.' on the offer and ask which lender they are using.',
            attachSale: true,
        );
        $completedEmailLead = $others->get(2) ?? $withSale;
        $this->createTask(
            $user,
            $completedEmailLead,
            TaskType::Email,
            $clock->at(now()->subDays(6)->setTime(9, 0)),
            'Sent '.$completedEmailLead->first_name.' the listing photos and the floor plan.',
            $clock->at(now()->subDays(6)->setTime(15, 0)),
        );
        $completedCallLead = $others->get(3) ?? $withSale;
        $this->createTask(
            $user,
            $completedCallLead,
            TaskType::Call,
            $clock->at(now()->subDays(8)->setTime(10, 0)),
            'Confirmed the closing date with '.$completedCallLead->first_name.' and who will bring the keys.',
            $clock->at(now()->subDays(8)->setTime(16, 0)),
        );
    }

    private function createTask(
        User $user,
        Lead $lead,
        TaskType $type,
        CarbonInterface $dueAt,
        string $notes,
        ?CarbonInterface $completedAt = null,
        bool $attachSale = false,
    ): void {
        Task::factory()->for($lead)->for($user)->create([
            'sale_id' => $attachSale ? $lead->sale?->id : null,
            'type' => $type,
            'due_at' => $dueAt,
            'notes' => $notes,
            'completed_at' => $completedAt,
        ]);
    }
}
