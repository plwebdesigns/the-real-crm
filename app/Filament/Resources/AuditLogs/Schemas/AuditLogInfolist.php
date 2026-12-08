<?php

namespace App\Filament\Resources\AuditLogs\Schemas;

use App\Models\AuditLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class AuditLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('occurred_at')
                    ->label('Time')
                    ->dateTime('M j, Y g:i:s a')
                    ->timezone(config('app.timezone')),
                TextEntry::make('actor_name')
                    ->label('Actor')
                    ->state(fn (AuditLog $record): string => $record->actorDisplay()),
                TextEntry::make('event')
                    ->badge(),
                TextEntry::make('subject_label')
                    ->label('Record')
                    ->formatStateUsing(fn (AuditLog $record): string => trim(($record->subject_type ?? '').' '.($record->subject_label ?? ''))),
                TextEntry::make('location.name')
                    ->label('Office')
                    ->placeholder('Firm'),
                TextEntry::make('channel')
                    ->badge(),
                TextEntry::make('token_name')
                    ->label('API token')
                    ->placeholder('—'),
                TextEntry::make('ip_address')
                    ->label('IP address')
                    ->placeholder('—'),
                TextEntry::make('user_agent')
                    ->label('Browser')
                    ->placeholder('—')
                    ->columnSpanFull(),
                TextEntry::make('changes')
                    ->label('Changes')
                    ->columnSpanFull()
                    ->state(fn (AuditLog $record): string => self::diff($record)),
                TextEntry::make('metadata')
                    ->label('Details')
                    ->columnSpanFull()
                    ->formatStateUsing(fn (AuditLog $record): string => $record->metadata === null ? '—' : (string) json_encode($record->metadata, JSON_PRETTY_PRINT)),
            ]);
    }

    private static function diff(AuditLog $record): string
    {
        $changes = $record->changes;

        if (! is_array($changes) || $changes === []) {
            return '—';
        }

        $lines = [];

        foreach ($changes as $field => $pair) {
            if (! is_array($pair)) {
                continue;
            }

            $old = self::display($pair['old'] ?? null);
            $new = self::display($pair['new'] ?? null);
            $lines[] = $field.': '.$old.' → '.$new;
        }

        return $lines === [] ? '—' : implode("\n", $lines);
    }

    private static function display(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (is_array($value)) {
            return (string) json_encode($value);
        }

        return (string) $value;
    }
}
