<?php

namespace Tests\Feature;

use App\Enums\AnalyticsPeriod;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Filament\Widgets\MyTasksTable;
use App\Filament\Widgets\PendingPipelineForecastChart;
use App\Models\ActionPlan;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleMilestone;
use App\Models\SaleStatus;
use App\Models\Showing;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\IntakeSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sample_leads_and_sales_reuse_lookup_statuses_and_sources(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->seed();

        $this->assertSame([
            'contacted',
            'converted',
            'lost',
            'new',
            'qualified',
        ], LeadStatus::query()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame([
            'car-ads',
            'csv-import',
            'facebook',
            'instagram',
            'linkedin',
            'open-house',
            'referral',
            'twitter',
            'website',
            'youtube',
            'zillow',
        ], LeadSource::query()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame([
            'cancelled',
            'closed',
            'pending',
        ], SaleStatus::query()->orderBy('slug')->pluck('slug')->all());
        $this->assertDatabaseCount(Lead::class, 556);
        $this->assertDatabaseCount(Sale::class, 133);
    }

    public function test_each_office_has_an_intake_endpoint_and_routed_leads(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->seed();

        $downtown = IntakeEndpoint::query()->where('public_id', IntakeSeeder::DOWNTOWN_PUBLIC_ID)->firstOrFail();
        $westside = IntakeEndpoint::query()->where('public_id', IntakeSeeder::WESTSIDE_PUBLIC_ID)->firstOrFail();

        $this->assertTrue($downtown->matchesBearer(IntakeSeeder::DOWNTOWN_SECRET));
        $this->assertTrue($westside->matchesBearer(IntakeSeeder::WESTSIDE_SECRET));
        $this->assertSame('website', $downtown->source->slug);
        $this->assertSame('website', $westside->source->slug);
        $this->assertTrue($downtown->routingPool->agents()->where('routing_paused', true)->exists());
        $this->assertTrue($westside->routingPool->agents()->where('routing_paused', true)->exists());

        $routed = Lead::query()->whereIn('intake_endpoint_id', [$downtown->id, $westside->id])->get();

        $this->assertCount(3, $routed);
        $this->assertTrue($routed->every(fn (Lead $lead): bool => $lead->assigned_at !== null));
        $this->assertSame(3, $routed->sum(fn (Lead $lead): int => $lead->activities()->count()));
        $this->assertSame(
            'maya.chen@example.com',
            $routed->firstWhere('email', 'maya.chen@example.com')?->email_normalized,
        );
    }

    public function test_each_agent_has_leads_in_every_quarter_through_the_current_quarter(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->travelTo('2026-10-11 15:00:00');

        $this->seed();

        $quarters = [
            1 => ['2026-01-01 00:00:00', '2026-03-31 23:59:59'],
            2 => ['2026-04-01 00:00:00', '2026-06-30 23:59:59'],
            3 => ['2026-07-01 00:00:00', '2026-09-30 23:59:59'],
            4 => ['2026-10-01 00:00:00', '2026-10-11 15:00:00'],
        ];

        $agents = User::query()->whereNotNull('location_id')->get();

        $this->assertCount(11, $agents);
        $this->assertSame(0, Lead::query()->where('created_at', '<', '2026-01-01 00:00:00')->count());
        $this->assertSame(0, Lead::query()->where('created_at', '>', '2026-10-11 15:00:00')->count());

        foreach ($agents as $agent) {
            foreach ($quarters as $quarter => [$start, $end]) {
                $this->assertGreaterThan(
                    0,
                    $agent->leads()->whereBetween('leads.created_at', [$start, $end])->count(),
                    "{$agent->email} has no lead in Q{$quarter} 2026.",
                );
            }
        }
    }

    public function test_each_agent_has_a_sale_in_every_quarter_of_the_current_year(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->travelTo('2026-10-11 15:00:00');

        $this->seed();

        $quarters = [
            1 => ['2026-01-01 00:00:00', '2026-03-31 23:59:59'],
            2 => ['2026-04-01 00:00:00', '2026-06-30 23:59:59'],
            3 => ['2026-07-01 00:00:00', '2026-09-30 23:59:59'],
            4 => ['2026-10-01 00:00:00', '2026-10-11 15:00:00'],
        ];

        $agents = User::query()->whereNotNull('location_id')->get();

        $this->assertSame(0, Sale::query()->where('created_at', '<', '2026-01-01 00:00:00')->count());
        $this->assertSame(0, Sale::query()->where('created_at', '>', '2026-10-11 15:00:00')->count());

        foreach ($agents as $agent) {
            $this->assertSame(12, $agent->sales()->count());

            foreach ($quarters as $quarter => [$start, $end]) {
                $this->assertGreaterThan(
                    0,
                    $agent->sales()->whereBetween('sales.created_at', [$start, $end])->count(),
                    "{$agent->email} has no sale in Q{$quarter} 2026.",
                );
            }
        }
    }

    public function test_each_office_user_has_overdue_today_upcoming_and_completed_tasks(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->travelTo('2026-10-11 15:00:00');

        $this->seed();

        $agents = User::query()->whereNotNull('location_id')->orderBy('id')->get();
        $today = now()->toDateString();

        $this->assertCount(11, $agents);
        $this->assertSame(66, Task::query()->whereNull('action_plan_enrollment_id')->where('type', '!=', TaskType::Milestone)->count());

        foreach ($agents as $agent) {
            $regular = $agent->tasks()->whereNull('action_plan_enrollment_id')->where('type', '!=', TaskType::Milestone);

            $this->assertSame(6, (clone $regular)->count(), $agent->email);
            $this->assertSame(
                1,
                (clone $regular)->open()->where('due_at', '<', now()->startOfDay())->count(),
                "{$agent->email} has no overdue task.",
            );
            $this->assertSame(
                1,
                (clone $regular)->open()->whereDate('due_at', $today)->count(),
                "{$agent->email} has no task due today.",
            );
            $this->assertSame(
                2,
                (clone $regular)->open()->where('due_at', '>', now()->endOfDay())->count(),
                "{$agent->email} has no upcoming task.",
            );
            $this->assertSame(2, (clone $regular)->completed()->count(), $agent->email);
            $this->assertSame(2, (clone $regular)->whereNotNull('sale_id')->count(), $agent->email);
        }

        $brokenSaleLinks = Task::query()
            ->whereNotNull('sale_id')
            ->with('sale')
            ->get()
            ->filter(fn (Task $task): bool => $task->sale?->lead_id !== $task->lead_id)
            ->count();

        $this->assertSame(0, $brokenSaleLinks);

        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $downtownAdmin = User::query()->where('email', 'downtownadmin@example.com')->firstOrFail();
        $westsideAdmin = User::query()->where('email', 'westsideadmin@example.com')->firstOrFail();
        $superAdmin = User::query()->where('email', 'superadmin@example.com')->firstOrFail();
        $broker = User::query()->where('email', 'broker@example.com')->firstOrFail();

        $this->assertSame(UserRole::Agent, $demo->role);
        $this->assertSame(UserRole::OfficeManager, $downtownAdmin->role);
        $this->assertSame(UserRole::OfficeManager, $westsideAdmin->role);
        $this->assertSame(UserRole::SuperAdmin, $superAdmin->role);
        $this->assertNull($superAdmin->location_id);
        $this->assertSame(UserRole::Broker, $broker->role);
        $this->assertNull($broker->location_id);
        $this->assertTrue(password_verify('Password123', $broker->password));
        $this->assertSame(3, $broker->leads()->count());
        $this->assertSame(1, $broker->sales()->count());
        $this->assertTrue($broker->sales()->whereHas(
            'status',
            fn (Builder $status): Builder => $status->where('slug', 'closed'),
        )->exists());
        $this->assertSame('Downtown', $broker->leads()->first()?->office?->name);

        $downtown = Location::query()->where('name', 'Downtown')->firstOrFail();
        $westside = Location::query()->where('name', 'Westside')->firstOrFail();

        $this->assertTrue($downtown->agents_see_own_leads_only);
        $this->assertFalse($westside->agents_see_own_leads_only);
        $this->assertSame(
            $demo->leads()->count(),
            Lead::query()->visibleTo($demo)->count(),
        );

        $westsideAgent = User::query()
            ->where('location_id', $westside->id)
            ->where('role', UserRole::Agent)
            ->where('email', '!=', 'westsideadmin@example.com')
            ->firstOrFail();

        $this->assertGreaterThan(
            $westsideAgent->leads()->count(),
            Lead::query()->visibleTo($westsideAgent)->count(),
        );

        $this->assertSame(6, Task::query()->visibleTo($demo)->whereNull('action_plan_enrollment_id')->where('type', '!=', TaskType::Milestone)->count());
        $this->assertSame(36, Task::query()->visibleTo($downtownAdmin)->whereNull('action_plan_enrollment_id')->where('type', '!=', TaskType::Milestone)->count());
        $this->assertSame(30, Task::query()->visibleTo($westsideAdmin)->where('type', '!=', TaskType::Milestone)->count());
        $this->assertSame(66, Task::query()->visibleTo($superAdmin)->whereNull('action_plan_enrollment_id')->where('type', '!=', TaskType::Milestone)->count());
        $this->assertSame(66, Task::query()->visibleTo($broker)->whereNull('action_plan_enrollment_id')->where('type', '!=', TaskType::Milestone)->count());
        $this->assertSame(0, $superAdmin->tasks()->count());

        $planTasks = $demo->tasks()->whereNotNull('action_plan_enrollment_id');

        $this->assertSame(3, (clone $planTasks)->count());
        $this->assertSame(2, (clone $planTasks)->open()->whereDate('due_at', $today)->count());
        $this->assertSame(
            ['Contacted check-in', 'New buyer 14-day'],
            ActionPlan::query()->orderBy('name')->pluck('name')->all(),
        );

        Livewire::actingAs($demo)
            ->test(MyTasksTable::class, ['dueThroughToday' => true])
            ->assertSee('Due today')
            ->assertSee('Plan: New buyer 14-day')
            ->assertSee('Plan: Contacted check-in');
    }

    public function test_seeded_offices_have_milestone_templates_demo_milestones_and_a_showing(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->travelTo('2026-10-11 15:00:00');

        $this->seed();

        $downtown = Location::query()->where('name', 'Downtown')->firstOrFail();
        $westside = Location::query()->where('name', 'Westside')->firstOrFail();

        foreach ([$downtown, $westside] as $office) {
            $template = MilestoneTemplate::query()
                ->where('location_id', $office->id)
                ->where('is_default', true)
                ->first();

            $this->assertNotNull($template, $office->name);
            $this->assertSame(
                [
                    'under_contract' => 0,
                    'inspection' => 10,
                    'appraisal' => 14,
                    'financing' => 21,
                    'clear_to_close' => -3,
                    'closing' => 0,
                ],
                $template->steps()->orderBy('sort_order')->pluck('offset_days', 'slug')->all(),
            );
        }

        $demo = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $today = now()->toDateString();
        $thisWeekEnd = now()->copy()->endOfWeek()->toDateString();
        $nextWeekStart = now()->copy()->startOfWeek()->addWeek()->toDateString();
        $nextWeekEnd = now()->copy()->startOfWeek()->addWeek()->endOfWeek()->toDateString();

        $demoPending = Sale::query()->pending()->assignedTo($demo)->get();

        $this->assertTrue($demoPending->contains(fn (Sale $sale): bool => $sale->milestones()->exists()));
        $this->assertTrue($demoPending->contains(
            fn (Sale $sale): bool => $sale->expected_close_at?->toDateString() >= $today
                && $sale->expected_close_at?->toDateString() <= $thisWeekEnd,
        ));
        $this->assertTrue($demoPending->contains(
            fn (Sale $sale): bool => $sale->expected_close_at?->toDateString() >= $nextWeekStart
                && $sale->expected_close_at?->toDateString() <= $nextWeekEnd,
        ));
        $this->assertTrue(
            SaleMilestone::query()
                ->whereIn('sale_id', $demoPending->modelKeys())
                ->whereIn('slug', ['inspection', 'financing'])
                ->where('status', 'open')
                ->whereDate('due_on', '<', $today)
                ->exists(),
        );
        $this->assertTrue(
            Showing::query()->where('user_id', $demo->id)->where('starts_at', '>', now())->exists(),
        );
        $this->assertSame(
            0,
            Showing::query()->where('user_id', $demo->id)->where(function ($query): void {
                $query->whereNull('address')->orWhere('address', '');
            })->count(),
        );

        $broker = User::query()->where('email', 'broker@example.com')->firstOrFail();
        $closedSale = $broker->sales()->firstOrFail();

        $this->assertSame(6, $closedSale->milestones()->count());
        $this->assertSame(0, $closedSale->milestones()->where('status', '!=', 'completed')->count());
        $this->assertNull($closedSale->expected_close_at);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function staleWorkingSeedDates(): array
    {
        return [
            'nightly staging reset' => ['2026-12-04 03:00:00'],
            'early January' => ['2026-01-01 03:00:00'],
        ];
    }

    #[DataProvider('staleWorkingSeedDates')]
    public function test_each_office_user_has_at_least_two_stale_assigned_working_leads(string $now): void
    {
        $this->travelTo($now);

        $this->seed();

        $officeUsers = User::query()->whereNotNull('location_id')->orderBy('id')->get();
        $emails = $officeUsers->pluck('email')->all();

        $this->assertCount(11, $officeUsers);
        $this->assertContains('demo@example.com', $emails);
        $this->assertContains('downtownadmin@example.com', $emails);
        $this->assertContains('westsideadmin@example.com', $emails);
        $this->assertNotContains('superadmin@example.com', $emails);
        $this->assertNotContains('broker@example.com', $emails);

        foreach ($officeUsers as $officeUser) {
            $this->assertGreaterThanOrEqual(
                2,
                Lead::query()->assignedTo($officeUser)->staleWorking()->count(),
                "{$officeUser->email} has fewer than 2 stale assigned working leads.",
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function forecastSeedDates(): array
    {
        return [
            'New Year' => ['2026-01-01 03:00:00', 'Jan', ['Jan', 'Feb', 'Mar']],
            'early January' => ['2026-01-05 03:00:00', 'Jan', ['Jan', 'Feb', 'Mar']],
            'October' => ['2026-10-11 15:00:00', 'Oct', ['Oct', 'Nov', 'Dec']],
            'December' => ['2026-12-03 03:00:00', 'Dec', ['Oct', 'Nov', 'Dec']],
        ];
    }

    #[DataProvider('forecastSeedDates')]
    public function test_pending_seeded_sales_get_expected_close_dates_that_fill_forecast_periods(
        string $now,
        string $monthLabel,
        array $quarterLabels,
    ): void {
        $this->fakeSaleDocumentDisk();

        $this->travelTo($now);

        $this->seed();

        $today = now()->toDateString();
        $year = now()->year;

        $this->assertGreaterThan(0, Sale::query()->pending()->count());
        $this->assertSame(0, Sale::query()->pending()->whereNull('expected_close_at')->count());
        $this->assertSame(
            0,
            Sale::query()
                ->whereHas(
                    'status',
                    fn (Builder $status): Builder => $status->whereIn('slug', ['closed', 'cancelled']),
                )
                ->whereNotNull('expected_close_at')
                ->count(),
        );
        $this->assertSame(
            2,
            Sale::query()->pending()->whereDate('expected_close_at', '<', $today)->count(),
        );
        $this->assertGreaterThan(
            0,
            Sale::query()->pending()->whereYear('expected_close_at', $year - 1)->count(),
        );
        $this->assertGreaterThan(
            0,
            Sale::query()->pending()
                ->whereDate('expected_close_at', '>=', $today)
                ->whereDate('expected_close_at', '<=', now()->copy()->endOfYear()->toDateString())
                ->count(),
        );
        $this->assertGreaterThan(
            0,
            Sale::query()->pending()->whereYear('expected_close_at', $year + 1)->count(),
        );

        $admin = User::query()->where('email', 'superadmin@example.com')->firstOrFail();
        $yearLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        $default = $this->pendingPipelineForecastData($admin, []);
        $this->assertSame($yearLabels, $default['labels']);
        $this->assertGreaterThan(0, max($default['datasets'][0]['data']));

        $month = $this->pendingPipelineForecastData($admin, [
            'period' => AnalyticsPeriod::Month->value,
        ]);
        $this->assertSame([$monthLabel], $month['labels']);
        $this->assertGreaterThan(0, $month['datasets'][0]['data'][0]);

        $quarter = $this->pendingPipelineForecastData($admin, [
            'period' => AnalyticsPeriod::Quarter->value,
        ]);
        $this->assertSame($quarterLabels, $quarter['labels']);
        $this->assertGreaterThan(0, max($quarter['datasets'][0]['data']));

        $lastYear = $this->pendingPipelineForecastData($admin, [
            'period' => AnalyticsPeriod::LastYear->value,
        ]);
        $this->assertSame($yearLabels, $lastYear['labels']);
        $this->assertGreaterThan(0, max($lastYear['datasets'][0]['data']));
    }

    public function test_seeded_leads_spread_speed_to_lead_across_agents_and_sources(): void
    {
        $this->fakeSaleDocumentDisk();

        $this->travelTo('2026-12-04 03:00:00');

        $this->seed();

        $agents = User::query()->whereNotNull('location_id')->orderBy('id')->get();

        $this->assertCount(11, $agents);

        foreach ($agents as $agent) {
            $gaps = $this->seededSpeedGaps($agent);

            $this->assertGreaterThanOrEqual(40, count($gaps), $agent->email);
            $this->assertTrue(
                collect($gaps)->contains(fn (int $minutes): bool => $minutes > 0 && $minutes <= 15),
                "{$agent->email} has no speed-to-lead under 15 minutes.",
            );
            $this->assertTrue(
                collect($gaps)->contains(fn (int $minutes): bool => $minutes >= 60),
                "{$agent->email} has no speed-to-lead of an hour or more.",
            );
        }

        $this->assertGreaterThanOrEqual(
            6,
            Lead::query()->whereNotNull('assigned_at')->distinct()->pluck('lead_source_id')->filter()->count(),
        );

        foreach (['Downtown', 'Westside'] as $name) {
            $locationId = Location::query()->where('name', $name)->value('id');

            $this->assertGreaterThanOrEqual(
                150,
                Lead::query()
                    ->where('location_id', $locationId)
                    ->whereNotNull('assigned_at')
                    ->whereHas('activities', fn (Builder $query): Builder => $query->whereNotNull('user_id'))
                    ->count(),
                "{$name} does not have enough assigned leads with a first touch.",
            );
            $this->assertGreaterThanOrEqual(
                1,
                Lead::query()
                    ->where('location_id', $locationId)
                    ->whereNotNull('assigned_at')
                    ->whereDoesntHave('activities', fn (Builder $query): Builder => $query->whereNotNull('user_id'))
                    ->count(),
                "{$name} has no lead still waiting on a first touch.",
            );
        }
    }

    /**
     * @return list<int>
     */
    private function seededSpeedGaps(User $agent): array
    {
        $gaps = [];
        $leads = $agent->leads()
            ->whereNotNull('leads.assigned_at')
            ->with([
                'activities' => function (HasMany $query) use ($agent): void {
                    $query->where('user_id', $agent->id)
                        ->orderBy('happened_at')
                        ->orderBy('id');
                },
            ])
            ->get();

        foreach ($leads as $lead) {
            $activity = $lead->activities->first();
            $assignedAt = $lead->assigned_at;
            $happenedAt = $activity?->happened_at;

            if (! $activity instanceof LeadActivity || ! $assignedAt instanceof CarbonInterface || ! $happenedAt instanceof CarbonInterface) {
                continue;
            }

            if ($happenedAt->lessThanOrEqualTo($assignedAt)) {
                continue;
            }

            $gaps[] = intdiv($happenedAt->getTimestamp() - $assignedAt->getTimestamp(), 60);
        }

        return $gaps;
    }

    public function test_seeded_closed_sales_include_required_checklist_documents(): void
    {
        $disk = $this->fakeSaleDocumentDisk();

        $this->travelTo('2026-10-11 15:00:00');

        $this->seed();

        $closedSales = Sale::query()->closed()->with('documents')->get();
        $pendingSales = Sale::query()->pending()->with('documents')->get();

        $this->assertGreaterThan(0, $closedSales->count());
        $this->assertGreaterThan(3, $pendingSales->count());

        foreach ($closedSales as $sale) {
            $this->assertSame(
                ['contract', 'disclosures'],
                $sale->documents->pluck('checklist_item_slug')->sort()->values()->all(),
            );

            foreach ($sale->documents as $document) {
                $this->assertSame($disk, $document->disk);
                $this->assertSame('application/pdf', $document->mime_type);
                $this->assertSame(
                    $sale->created_at?->toDateTimeString(),
                    $document->created_at?->toDateTimeString(),
                );
                Storage::disk($document->disk)->assertExists($document->path);

                $response = $document->fileResponse();

                $this->assertSame('application/pdf', $response->headers->get('content-type'));
            }
        }

        $pendingWithoutDocuments = $pendingSales->filter(
            fn (Sale $sale): bool => $sale->documents->isEmpty(),
        );
        $pendingWithDocuments = $pendingSales->reject(
            fn (Sale $sale): bool => $sale->documents->isEmpty(),
        );

        $this->assertCount(3, $pendingWithoutDocuments);
        $this->assertGreaterThan(0, $pendingWithDocuments->count());

        foreach ($pendingWithDocuments as $sale) {
            $this->assertSame(
                ['contract', 'disclosures'],
                $sale->documents->pluck('checklist_item_slug')->sort()->values()->all(),
            );

            foreach ($sale->documents as $document) {
                $this->assertSame($disk, $document->disk);
                Storage::disk($document->disk)->assertExists($document->path);
            }
        }
    }

    private function fakeSaleDocumentDisk(): string
    {
        $disk = (new SaleDocument)->getAttribute('disk');
        $disk = is_string($disk) && $disk !== '' ? $disk : 'local';

        Storage::fake($disk);

        return $disk;
    }

    /**
     * @param  array<string, mixed>  $pageFilters
     * @return array<string, mixed>
     */
    private function pendingPipelineForecastData(User $user, array $pageFilters): array
    {
        $component = Livewire::actingAs($user)
            ->test(PendingPipelineForecastChart::class, [
                'pageFilters' => $pageFilters,
            ]);

        $data = invade($component->instance())->getData();

        $this->assertIsArray($data);

        return $data;
    }
}
