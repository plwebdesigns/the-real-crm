<?php

namespace Database\Seeders;

use App\Models\Lead;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\Showing;
use App\Models\User;
use App\Support\DefaultMilestoneSteps;
use App\Support\SaleMilestoneScheduler;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MilestoneSeeder extends Seeder
{
    /**
     * DatabaseSeeder turns model events off, so this calls the scheduler itself.
     */
    public function run(): void
    {
        $clock = SeedClock::fromConnection(DB::connection());

        Location::query()->orderBy('id')->each(function (Location $location): void {
            $this->seedTemplate($location);
        });

        $this->seedDemoMilestones();
        $this->seedBrokerClosedMilestones();
        $this->seedShowings($clock);
    }

    private function seedTemplate(Location $location): void
    {
        $template = MilestoneTemplate::query()->create([
            'location_id' => $location->id,
            'name' => 'Contract to close',
            'is_default' => true,
            'sale_type' => null,
        ]);

        foreach (DefaultMilestoneSteps::definitions() as $step) {
            $template->steps()->create($step);
        }
    }

    private function seedDemoMilestones(): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->first();
        $pending = SaleStatus::query()->where('slug', 'pending')->first();

        if (! $demo instanceof User || ! $pending instanceof SaleStatus || $demo->location_id === null) {
            return;
        }

        $today = now()->copy()->startOfDay();
        $sales = $demo->sales()->with('status')->orderBy('id')->get();
        $future = $sales->filter(function (Sale $sale) use ($today): bool {
            return $sale->status?->slug === 'pending'
                && $sale->expected_close_at instanceof CarbonInterface
                && $sale->expected_close_at->toDateString() >= $today->toDateString();
        })->values();
        $convertible = $sales->filter(fn (Sale $sale): bool => $sale->status?->slug !== 'pending')->values();

        while ($future->count() < 2 && $convertible->isNotEmpty()) {
            /** @var Sale $sale */
            $sale = $convertible->shift();
            $sale->sale_status_id = $pending->id;
            $sale->closed_at = null;
            $sale->expected_close_at = $today->copy()->addMonths(4)->toDateString();
            $sale->save();
            $future->push($sale);
        }

        $thisWeek = $today->copy()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
        $nextWeek = $today->copy()->startOfWeek(CarbonInterface::MONDAY)->addWeek()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();

        $this->schedulePendingSale($future->get(0), $today->copy()->subDays(20), $thisWeek);
        $this->schedulePendingSale($future->get(1), $today->copy()->addDay(), $nextWeek);
    }

    private function schedulePendingSale(mixed $sale, CarbonInterface $contractDate, CarbonInterface $expectedClose): void
    {
        if (! $sale instanceof Sale) {
            return;
        }

        $sale->unsetRelation('status');
        $sale->contracted_at = $contractDate->toDateString();
        $sale->expected_close_at = $expectedClose->toDateString();
        $sale->save();

        app(SaleMilestoneScheduler::class)->sync($sale);
    }

    private function seedBrokerClosedMilestones(): void
    {
        $broker = User::query()->where('email', 'broker@example.com')->first();
        $sale = $broker?->sales()->with('status')->first();
        $template = $sale instanceof Sale
            ? MilestoneTemplate::query()->where('location_id', $sale->location_id)->where('is_default', true)->first()
            : null;

        if (! $broker instanceof User || ! $sale instanceof Sale || ! $template instanceof MilestoneTemplate) {
            return;
        }

        if ($sale->status?->slug !== 'closed') {
            return;
        }

        $closedAt = $sale->closed_at instanceof CarbonInterface ? $sale->closed_at : now();
        $sale->contracted_at = $closedAt->copy()->subDays(30)->toDateString();
        $sale->save();

        app(SaleMilestoneScheduler::class)->stampCompleted($sale, $template);
    }

    private function seedShowings(SeedClock $clock): void
    {
        $demo = User::query()->where('email', 'demo@example.com')->first();
        $demoLead = $demo?->leads()->orderBy('leads.id')->first();

        if ($demo instanceof User && $demoLead instanceof Lead) {
            $this->createShowing($demo, $demoLead, $clock, now()->copy()->addDay()->setTime(10, 0), 'Morning showing for the demo agent.');
            $this->createShowing($demo, $demoLead, $clock, now()->copy()->addDays(2)->setTime(15, 0), 'Afternoon showing for the demo agent.');
        }

        $broker = User::query()->where('email', 'broker@example.com')->first();
        $brokerLead = $broker?->leads()->orderBy('leads.id')->first();

        if ($broker instanceof User && $brokerLead instanceof Lead) {
            $this->createShowing($broker, $brokerLead, $clock, now()->copy()->addDay()->setTime(11, 0), 'Showing for the broker.');
        }
    }

    private function showingAddress(Lead $lead, mixed $saleId): string
    {
        if (is_numeric($saleId)) {
            $sale = Sale::query()->find($saleId);

            if ($sale instanceof Sale) {
                $address = $sale->formattedAddress();

                if ($address !== '') {
                    return $address;
                }
            }
        }

        $property = $lead->getAttribute('location');

        if (is_string($property) && $property !== '') {
            return $property;
        }

        return 'Showing address';
    }

    private function createShowing(User $user, Lead $lead, SeedClock $clock, CarbonInterface $startsAt, string $notes): void
    {
        $saleId = $lead->sale()->value('id');

        Showing::query()->create([
            'lead_id' => $lead->id,
            'sale_id' => $saleId,
            'user_id' => $user->id,
            'starts_at' => $clock->at($startsAt),
            'address' => $this->showingAddress($lead, $saleId),
            'notes' => $notes,
        ]);
    }
}
