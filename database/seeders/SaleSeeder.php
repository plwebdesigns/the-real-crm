<?php

namespace Database\Seeders;

use App\Models\Lead;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SaleSeeder extends Seeder
{
    private const int SALES_PER_AGENT = 12;

    private const int SLIPPED_PIPELINE_COUNT = 2;

    /**
     * Pending deals left without recommended uploads so the checklist callout
     * is visible. Every other pending sale, and every closed sale, is complete.
     */
    private const int PENDING_SALES_WITHOUT_RECOMMENDED_DOCUMENTS = 3;

    private const string PLACEHOLDER_PDF = "%PDF-1.4\n%%EOF\n";

    private int $pendingSaleCount = 0;

    private int $pendingSalesWithoutDocuments = 0;

    /**
     * @var \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, SaleDocumentChecklistItem>>|null
     */
    private ?\Illuminate\Support\Collection $checklistItemsByStatus = null;

    /** @var list<string>|null */
    private ?array $expectedCloseDates = null;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $clock = SeedClock::fromConnection(DB::connection());
        $users = User::query()->whereNotNull('location_id')->get();
        $statuses = SaleStatus::all();
        $quarterCount = now()->quarter;
        $quarters = range(1, $quarterCount);
        $extraQuarters = array_map(
            fn (): int => fake()->randomElement($quarters),
            range(1, self::SALES_PER_AGENT - $quarterCount),
        );

        $users->each(function (User $user) use ($clock, $extraQuarters, $quarters, $statuses): void {
            /** @var Collection<int, Lead> $leads */
            $leads = $user->leads->unique('id')->values();
            $usedLeadIds = [];

            foreach ([...$quarters, ...$extraQuarters] as $quarter) {
                $lead = $this->leadForQuarter($leads, $quarter, $usedLeadIds);
                $usedLeadIds[] = $lead->id;

                $this->createSale($user, $lead, $statuses, $clock, $quarter);
            }
        });

        $this->seedBrokerSale($clock);
    }

    /**
     * One closed Downtown sale on the broker's pipeline, so commission
     * statements and the personal dashboard have a split to show.
     */
    private function seedBrokerSale(SeedClock $clock): void
    {
        $broker = User::query()->where('email', 'broker@example.com')->first();
        $lead = $broker?->leads()->orderBy('leads.id')->first();
        $closed = SaleStatus::query()->where('slug', 'closed')->first();

        if (! $broker instanceof User || ! $lead instanceof Lead || ! $closed instanceof SaleStatus) {
            return;
        }

        $occurredAt = $clock->at(now());

        $sale = Sale::factory()
            ->withoutAgents()
            ->for($lead)
            ->create([
                'sale_status_id' => $closed->id,
                'street_address' => '18 Broker Lane',
                'price' => 425000,
                'commission_percentage' => '3.0',
                'closed_at' => $occurredAt,
                'created_at' => $occurredAt,
                'updated_at' => $occurredAt,
            ]);

        $sale->agents()->attach($broker->id, [
            'commission_percent' => 100,
            'net_commission' => SaleUser::netCommissionFor(
                Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                100,
            ),
        ]);

        $this->seedChecklistDocuments($sale, $broker, $clock);
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @param  list<int>  $usedLeadIds
     */
    private function leadForQuarter(Collection $leads, int $quarter, array $usedLeadIds): Lead
    {
        [$start, $end] = SeedClock::quarterBounds($quarter);

        $leadInQuarter = $leads->first(function (Lead $lead) use ($end, $start, $usedLeadIds): bool {
            if (in_array($lead->id, $usedLeadIds, true) || ! $lead->created_at instanceof CarbonInterface) {
                return false;
            }

            return $lead->created_at->between($start, $end);
        });

        if ($leadInQuarter instanceof Lead) {
            return $leadInQuarter;
        }

        $earlierLead = $leads->first(function (Lead $lead) use ($end, $usedLeadIds): bool {
            if (in_array($lead->id, $usedLeadIds, true) || ! $lead->created_at instanceof CarbonInterface) {
                return false;
            }

            return $lead->created_at->lessThanOrEqualTo($end);
        });

        if ($earlierLead instanceof Lead) {
            return $earlierLead;
        }

        return $leads->firstOrFail();
    }

    /**
     * @param  Collection<int, SaleStatus>  $statuses
     */
    private function createSale(User $user, Lead $lead, Collection $statuses, SeedClock $clock, int $quarter): void
    {
        [$start, $end] = SeedClock::quarterBounds($quarter);
        $windowStart = $lead->created_at instanceof CarbonInterface
            ? $lead->created_at->max($start)
            : $start;
        $occurredAt = $clock->between($windowStart, $end);

        $sale = Sale::factory()
            ->withoutAgents()
            ->for($lead)
            ->recycle([$statuses])
            ->create();

        $attributes = [
            'created_at' => $occurredAt,
            'updated_at' => $occurredAt,
            'expected_close_at' => null,
        ];

        if ($sale->status?->slug === 'closed') {
            $attributes['closed_at'] = $occurredAt;
        }

        if ($sale->status?->slug === 'pending') {
            $attributes['closed_at'] = null;
            $attributes['expected_close_at'] = $this->expectedCloseAt($clock);
        }

        $sale->forceFill($attributes)->save();

        $sale->agents()->attach($user, [
            'commission_percent' => 100,
            'net_commission' => SaleUser::netCommissionFor(
                Sale::remainingCommissionFor($sale->gross_commission, $sale->brokerage_fee),
                100,
            ),
        ]);

        $this->seedChecklistDocuments($sale, $user, $clock);
    }

    private function seedChecklistDocuments(Sale $sale, User $user, SeedClock $clock): void
    {
        $items = $this->checklistItemsFor($sale);

        if ($items->isEmpty()) {
            return;
        }

        if ($sale->status?->slug === 'pending') {
            if ($this->pendingSalesWithoutDocuments < self::PENDING_SALES_WITHOUT_RECOMMENDED_DOCUMENTS) {
                $this->pendingSalesWithoutDocuments++;

                return;
            }
        }

        if (! $sale->created_at instanceof CarbonInterface) {
            return;
        }

        $recordedAt = $clock->at($sale->created_at);

        foreach ($items as $item) {
            $this->seedPlaceholderDocument($sale, $user, $item, $recordedAt);
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, SaleDocumentChecklistItem>
     */
    private function checklistItemsFor(Sale $sale): \Illuminate\Support\Collection
    {
        $this->checklistItemsByStatus ??= SaleDocumentChecklistItem::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->groupBy(fn (SaleDocumentChecklistItem $item): int => (int) $item->sale_status_id);

        /** @var \Illuminate\Support\Collection<int, SaleDocumentChecklistItem> $items */
        $items = $this->checklistItemsByStatus->get((int) $sale->sale_status_id, collect());

        return $items;
    }

    private function seedPlaceholderDocument(Sale $sale, User $user, SaleDocumentChecklistItem $item, CarbonInterface $recordedAt): void
    {
        $disk = $this->saleDocumentDisk();
        $path = 'sale-documents/'.$sale->getKey().'/'.$item->slug.'.pdf';

        if (Storage::disk($disk)->put($path, self::PLACEHOLDER_PDF) !== true) {
            throw new RuntimeException("Unable to seed sale document [{$path}] on the [{$disk}] disk.");
        }

        SaleDocument::factory()->for($sale)->for($user)->create([
            'checklist_item_slug' => $item->slug,
            'disk' => $disk,
            'path' => $path,
            'original_name' => $item->name.'.pdf',
            'mime_type' => 'application/pdf',
            'size' => strlen(self::PLACEHOLDER_PDF),
            'created_at' => $recordedAt,
            'updated_at' => $recordedAt,
        ]);
    }

    /**
     * Same disk the sale document model stores uploads on.
     */
    private function saleDocumentDisk(): string
    {
        $disk = (new SaleDocument)->getAttribute('disk');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    /**
     * Pending closes spread from SeedClock's today: two already past due, then the
     * rest of this year and the first half of next year.
     */
    private function expectedCloseAt(SeedClock $clock): string
    {
        $dates = $this->expectedCloseDates ??= $this->buildExpectedCloseDates($clock);
        $upcoming = array_slice($dates, self::SLIPPED_PIPELINE_COUNT);

        if ($this->pendingSaleCount < self::SLIPPED_PIPELINE_COUNT) {
            $date = $dates[$this->pendingSaleCount];
        } else {
            $date = $upcoming[($this->pendingSaleCount - self::SLIPPED_PIPELINE_COUNT) % count($upcoming)];
        }

        $this->pendingSaleCount++;

        return $date;
    }

    /**
     * Calendar dates, noon in the application timezone, accepted by the seed clock.
     *
     * Index 0 is mid-year last year. Index 1 is a recent slip in the current year
     * when that year already has a past day. The rest start at the end of this
     * month and run through June of next year.
     *
     * @return list<string>
     */
    private function buildExpectedCloseDates(SeedClock $clock): array
    {
        $today = now()->copy()->startOfDay();
        $year = $today->year;
        $recentSlip = $today->copy()->subDays(21)->startOfDay();

        if ($recentSlip->year < $year && $today->day > 1) {
            $recentSlip = $today->copy()->subDay()->startOfDay();
        }

        $dates = [
            $today->copy()->setDate($year - 1, 6, 15)->startOfDay(),
            $recentSlip,
            $today->copy()->endOfMonth()->startOfDay(),
        ];

        for ($month = $today->month + 1; $month <= 12; $month++) {
            $dates[] = $today->copy()->setDate($year, $month, 15)->startOfDay();
        }

        for ($month = 1; $month <= 6; $month++) {
            $dates[] = $today->copy()->setDate($year + 1, $month, 15)->startOfDay();
        }

        $unique = [];

        foreach ($dates as $date) {
            $day = $clock->at($date->copy()->setTime(12, 0))->toDateString();
            $unique[$day] = $day;
        }

        return array_values($unique);
    }
}
