<?php

namespace App\Filament;

use Closure;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class TruncatedTextColumn
{
    /**
     * A single-line column that opens the full text in a read-only modal.
     *
     * @param  Closure(Model): string  $heading
     */
    public static function make(string $name, Closure $heading): TextColumn
    {
        return TextColumn::make($name)
            ->limit(30)
            ->wrap(false)
            ->placeholder('—')
            ->disabledClick(fn (mixed $state): bool => blank($state))
            ->action(self::viewAction($name, $heading));
    }

    public static function actionName(string $name): string
    {
        return 'view'.Str::studly($name);
    }

    /**
     * @param  Closure(Model): string  $heading
     */
    private static function viewAction(string $name, Closure $heading): Action
    {
        return Action::make(self::actionName($name))
            ->modalHeading(function (?Model $record) use ($heading): string {
                if (! $record instanceof Model) {
                    return '';
                }

                return $heading($record);
            })
            ->modalContent(function (?Model $record) use ($name): View {
                return view('filament.tables.full-text', [
                    'text' => self::text($record, $name),
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->visible(fn (?Model $record): bool => filled(self::text($record, $name)))
            ->authorize(fn (?Model $record): bool => $record instanceof Model && (auth()->user()?->can('view', $record) ?? false));
    }

    private static function text(?Model $record, string $name): string
    {
        if (! $record instanceof Model) {
            return '';
        }

        $text = $record->getAttribute($name);

        return is_string($text) ? $text : '';
    }
}
