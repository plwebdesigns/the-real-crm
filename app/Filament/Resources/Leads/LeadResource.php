<?php

namespace App\Filament\Resources\Leads;

use App\Filament\Concerns\ScopesRecordsToLocation;
use App\Filament\Resources\Leads\Pages\CreateLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\LeadBoard;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\ShowingsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Leads\Schemas\LeadForm;
use App\Filament\Resources\Leads\Tables\LeadsTable;
use App\Models\Lead;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LeadResource extends Resource
{
    use ScopesRecordsToLocation;

    protected static ?string $model = Lead::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'last_name';

    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof Lead ? $record->getFullNameAttribute() : null;
    }

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return [
            'first_name',
            'last_name',
            'email',
            'phone',
            'phone_digits',
            'location',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        return $record instanceof Lead ? $record->getFullNameAttribute() : parent::getGlobalSearchResultTitle($record);
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Lead) {
            return [];
        }

        $details = [];
        $status = $record->status?->name;

        if (is_string($status) && $status !== '') {
            $details['Status'] = $status;
        }

        if (filled($record->email)) {
            $details['Email'] = (string) $record->email;
        } elseif (filled($record->phone)) {
            $details['Phone'] = (string) $record->phone;
        }

        $user = auth()->user();

        if ($user instanceof User && $user->seesAllOffices()) {
            $office = $record->office?->name;

            if (is_string($office) && $office !== '') {
                $details['Office'] = $office;
            }
        }

        return $details;
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['status', 'office']);
    }

    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        $digits = Lead::normalizePhone($search);
        $formattedPhone = is_string($digits)
            && $digits !== $search
            && preg_match('/\p{L}/u', $search) !== 1;

        if (! $formattedPhone) {
            parent::applyGlobalSearchAttributeConstraints($query, $search);

            return;
        }

        $query->where(function (Builder $query) use ($search, $digits): void {
            parent::applyGlobalSearchAttributeConstraints($query, $search);
            $query->orWhere($query->qualifyColumn('phone_digits'), 'like', '%'.$digits.'%');
        });
    }

    /**
     * Office managers, brokers, and super admins can open a trashed lead.
     * Agents stay on the default scope, which hides trashed rows.
     *
     * @return Builder<Lead>
     */
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        $query = parent::getRecordRouteBindingEloquentQuery();
        $user = auth()->user();

        if ($user instanceof User && $user->canAdminister()) {
            return $query->withTrashed();
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return LeadForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LeadsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            TasksRelationManager::class,
            ShowingsRelationManager::class,
            ActivitiesRelationManager::class,
            DocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'board' => LeadBoard::route('/board'),
            'create' => CreateLead::route('/create'),
            'edit' => EditLead::route('/{record}/edit'),
        ];
    }
}
