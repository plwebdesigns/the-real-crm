<?php

namespace App\Support;

use App\Enums\AnalyticsPeriod;
use App\Models\Sale;
use App\Models\SaleUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommissionStatementBuilder
{
    /**
     * Whether the viewer may generate a statement for the subject agent.
     */
    public function viewerCanAccessAgent(User $viewer, User $agent): bool
    {
        if ($viewer->is($agent)) {
            return true;
        }

        if (! $viewer->canAdminister() && ! $viewer->isBroker()) {
            return false;
        }

        return User::query()
            ->visibleTo($viewer)
            ->whereKey($agent->id)
            ->exists();
    }

    /**
     * Agent whose statement this viewer may see for the given filter value.
     *
     * Agents stay locked to themselves. An office manager with no selection
     * falls back to themselves. A broker or super admin with no selection
     * returns null so the page can show an empty state.
     */
    public function agentForStatement(User $viewer, mixed $agentId): ?User
    {
        if ($viewer->isAgent()) {
            return $viewer;
        }

        if (! is_numeric($agentId)) {
            if ($viewer->seesAllOffices()) {
                return null;
            }

            return $viewer;
        }

        $agent = User::query()->find((int) $agentId);

        if (! $agent instanceof User) {
            return null;
        }

        if (! $this->viewerCanAccessAgent($viewer, $agent)) {
            return null;
        }

        return $agent;
    }

    /**
     * Closed-sale commission lines for one agent in a period.
     *
     * @return Builder<SaleUser>
     */
    public function query(
        User $viewer,
        User $agent,
        AnalyticsPeriod $period,
        ?int $locationId = null,
    ): Builder {
        if (! $this->viewerCanAccessAgent($viewer, $agent)) {
            return SaleUser::query()->whereRaw('0 = 1');
        }

        [$start, $end] = $period->range();

        return SaleUser::query()
            ->where('sale_user.user_id', $agent->id)
            ->whereIn(
                'sale_user.sale_id',
                Sale::query()
                    ->closedBetween($start, $end)
                    ->visibleTo($viewer)
                    ->inLocation($locationId)
                    ->select('sales.id'),
            )
            ->join('sales', 'sales.id', '=', 'sale_user.sale_id')
            ->with(['sale.lead', 'sale.location', 'sale.status', 'user'])
            ->orderBy('sales.closed_at')
            ->orderBy('sales.id')
            ->select('sale_user.*');
    }

    /**
     * @return Collection<int, SaleUser>
     */
    public function lines(
        User $viewer,
        User $agent,
        AnalyticsPeriod $period,
        ?int $locationId = null,
    ): Collection {
        return $this->query($viewer, $agent, $period, $locationId)->get();
    }

    /**
     * @param  Collection<int, SaleUser>  $lines
     * @return array{gross: string, fee: string, net: string}
     */
    public function totals(Collection $lines): array
    {
        $gross = 0.0;
        $fee = 0.0;
        $net = 0.0;

        foreach ($lines as $line) {
            $gross += (float) $line->grossCommissionShare();
            $fee += (float) $line->brokerageFeeShare();
            $net += (float) $line->net_commission;
        }

        return [
            'gross' => number_format(round($gross, 2), 2, '.', ''),
            'fee' => number_format(round($fee, 2), 2, '.', ''),
            'net' => number_format(round($net, 2), 2, '.', ''),
        ];
    }

    /**
     * @return list<string>
     */
    public function csvHeadings(): array
    {
        return [
            'Closed at',
            'Address',
            'City',
            'State',
            'Type',
            'Price',
            'Split %',
            'Gross commission',
            'Brokerage fee',
            'Net commission',
        ];
    }

    /**
     * @param  Collection<int, SaleUser>  $lines
     * @return Collection<int, list<string|int|float|null>>
     */
    public function csvRows(Collection $lines): Collection
    {
        return $lines->map(function (SaleUser $line): array {
            $sale = $line->sale;

            return [
                $sale?->closed_at?->toDateString(),
                $sale?->street_address,
                $sale?->city,
                $sale?->state,
                $sale?->sale_type?->getLabel() ?? $sale?->sale_type?->value,
                $sale?->price,
                $line->commission_percent,
                $line->grossCommissionShare(),
                $line->brokerageFeeShare(),
                $line->net_commission,
            ];
        });
    }

    public function csvFilename(User $agent, AnalyticsPeriod $period): string
    {
        $slug = Str::slug($agent->name) ?: 'agent';

        return "commission-statement-{$slug}-{$period->value}.csv";
    }

    /**
     * @param  Collection<int, SaleUser>  $lines
     */
    public function downloadCsv(User $agent, AnalyticsPeriod $period, Collection $lines): StreamedResponse
    {
        $headings = $this->csvHeadings();
        $rows = $this->csvRows($lines);
        $totals = $this->totals($lines);

        return response()->streamDownload(function () use ($headings, $rows, $totals): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, CsvFormula::row($headings));

            foreach ($rows as $row) {
                fputcsv($handle, CsvFormula::row($row));
            }

            fputcsv($handle, CsvFormula::row([
                'Totals',
                '',
                '',
                '',
                '',
                '',
                '',
                $totals['gross'],
                $totals['fee'],
                $totals['net'],
            ]));

            fclose($handle);
        }, $this->csvFilename($agent, $period), [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * @param  Collection<int, SaleUser>  $lines
     */
    public function csvContents(Collection $lines): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        fputcsv($handle, CsvFormula::row($this->csvHeadings()));

        foreach ($this->csvRows($lines) as $row) {
            fputcsv($handle, CsvFormula::row($row));
        }

        $totals = $this->totals($lines);

        fputcsv($handle, CsvFormula::row([
            'Totals',
            '',
            '',
            '',
            '',
            '',
            '',
            $totals['gross'],
            $totals['fee'],
            $totals['net'],
        ]));

        rewind($handle);
        $contents = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $contents;
    }
}
