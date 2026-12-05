<?php

namespace App\Filament\Concerns;

use App\Filament\LookupDeletion;
use App\Models\User;
use App\Support\LookupSlug;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

trait ManagesLookupRecords
{
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canViewFirmLookups();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components(static::lookupNameAndSlugFields());
    }

    /**
     * @return list<Hidden|TextInput>
     */
    protected static function lookupNameAndSlugFields(
        bool $uniqueName = true,
        string $slugRule = 'unique',
        ?string $slugHelperText = null,
    ): array {
        $name = TextInput::make('name')
            ->required()
            ->maxLength(255)
            ->live(onBlur: true)
            ->extraInputAttributes(fn (TextInput $component): array => static::nameSlugAttributes($component))
            ->afterStateUpdated(function (Set $set, Get $get, ?string $state, mixed $old, string $operation): void {
                $slug = LookupSlug::synced(
                    name: $state,
                    slug: self::stringState($get('slug')),
                    previousName: is_string($old) ? $old : null,
                    operation: $operation,
                    manuallyEdited: (bool) $get('slug_manually_edited'),
                );

                if ($slug !== $get('slug')) {
                    $set('slug', $slug);
                }
            });

        if ($uniqueName) {
            $name->unique(ignoreRecord: true);
        }

        $slug = TextInput::make('slug')
            ->required()
            ->maxLength(255)
            ->live(onBlur: true)
            ->extraInputAttributes(fn (TextInput $component): array => static::slugManualAttributes($component))
            ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                $set(
                    'slug_manually_edited',
                    LookupSlug::isManuallyEdited(self::stringState($state), self::stringState($get('name'))),
                );
            });

        if ($slugHelperText !== null) {
            $slug->helperText($slugHelperText);
        }

        if ($slugRule === 'distinct') {
            $slug->distinct();
        } elseif ($slugRule === 'unique') {
            $slug->unique(ignoreRecord: true);
        }

        return [
            $name,
            $slug,
            Hidden::make('slug_manually_edited')
                ->default(false)
                ->dehydrated(false),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->searchable(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                LookupDeletion::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    LookupDeletion::bulkDeleteAction(),
                ]),
            ]);
    }

    /**
     * Fill the slug on the client as the name blurs, before the Livewire
     * request can write a generated slug over characters the user is typing.
     *
     * @return array<string, string>
     */
    private static function nameSlugAttributes(TextInput $component): array
    {
        if ($component->getContainer()->getOperation() !== 'create') {
            return [];
        }

        $generated = "(\$event.target.value || '').toString().toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')";

        return [
            'x-on:blur.capture' => "if (! \$get('slug_manually_edited')) { \$set('slug', {$generated}, false, false) }",
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function slugManualAttributes(TextInput $component): array
    {
        if ($component->getContainer()->getOperation() !== 'create') {
            return [];
        }

        $generated = "((\$get('name') || '').toString().toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, ''))";

        return [
            'x-on:input.capture' => "if (\$event.isTrusted) { \$set('slug_manually_edited', \$event.target.value !== '' && \$event.target.value !== {$generated}, false, false) }",
        ];
    }

    private static function stringState(mixed $state): ?string
    {
        return is_string($state) ? $state : null;
    }
}
