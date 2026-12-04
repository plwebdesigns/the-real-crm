<?php

namespace App\Filament;

use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\SaleStatus;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Enumerable;

final class LookupDeletion
{
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->before(function (DeleteAction $action, Model $record): void {
                self::haltIfInUse($action, $record);
            })
            ->using(function (Model $record, DeleteAction $action): bool {
                try {
                    return (bool) $record->delete();
                } catch (QueryException) {
                    Notification::make()
                        ->title("Can't delete: this record is still in use.")
                        ->danger()
                        ->send();

                    $action->halt(true);

                    return false;
                }
            });
    }

    public static function bulkDeleteAction(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->before(function (DeleteBulkAction $action, Enumerable $records): void {
                self::haltIfInUse($action, $records);
            });
    }

    public static function haltIfInUse(DeleteAction|DeleteBulkAction $action, Model|Enumerable $targets): void
    {
        $message = self::message($targets);

        if ($message === null) {
            return;
        }

        Notification::make()
            ->title($message)
            ->danger()
            ->send();

        $action->halt();
    }

    public static function message(Model|Enumerable $targets): ?string
    {
        $records = $targets instanceof Model ? [$targets] : $targets;
        $totals = [];

        foreach ($records as $record) {
            if (! $record instanceof Model) {
                continue;
            }

            foreach (self::usage($record) as $noun => $count) {
                $totals[$noun] = ($totals[$noun] ?? 0) + $count;
            }
        }

        $parts = [];

        foreach ($totals as $noun => $count) {
            if ($count < 1) {
                continue;
            }

            $parts[] = $count.' '.str($noun)->plural($count);
        }

        if ($parts === []) {
            return null;
        }

        return "Can't delete: used by ".self::join($parts);
    }

    /**
     * @return array<string, int>
     */
    private static function usage(Model $record): array
    {
        $counts = [];

        foreach (self::relationships($record) as $relationship => $noun) {
            $counts[$noun] = $record->{$relationship}()->count();
        }

        return $counts;
    }

    /**
     * @return array<string, string>
     */
    private static function relationships(Model $record): array
    {
        return match ($record::class) {
            LeadStatus::class, LeadSource::class => ['leads' => 'lead'],
            SaleStatus::class => ['sales' => 'sale'],
            Location::class => [
                'users' => 'user',
                'leads' => 'lead',
                'sales' => 'sale',
            ],
            default => [],
        };
    }

    /**
     * @param  list<string>  $parts
     */
    private static function join(array $parts): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        if (count($parts) === 1) {
            return $parts[0].' and '.$last;
        }

        return implode(', ', $parts).', and '.$last;
    }
}
