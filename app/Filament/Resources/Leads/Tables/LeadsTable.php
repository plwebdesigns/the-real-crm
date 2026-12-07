<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Enums\ActionPlanEndReason;
use App\Filament\Resources\Leads\LeadEmailAction;
use App\Filament\Resources\Leads\LeadFilters;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Schemas\LeadActivityForm;
use App\Models\ActionPlan;
use App\Models\ActionPlanEnrollment;
use App\Models\Lead;
use App\Models\User;
use App\Support\ActionPlanEnroller;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class LeadsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('latestActivity')
                ->withExists('activeActionPlanEnrollments'))
            ->columns([
                TextColumn::make('first_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('last_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('phone')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('type')
                    ->badge()
                    ->sortable(),
                TextColumn::make('status.name')
                    ->label('Status')
                    ->sortable(),
                TextColumn::make('latestActivity.happened_at')
                    ->label('Last touched')
                    ->getStateUsing(fn (Lead $record): mixed => $record->lastTouchedAt())
                    ->dateTime()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderByLastTouched($direction);
                    }),
                TextColumn::make('source.name')
                    ->label('Source')
                    ->sortable(),
                TextColumn::make('office.name')
                    ->label('Location')
                    ->sortable()
                    ->toggleable()
                    ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
                TextColumn::make('agents.name')
                    ->label('Agents')
                    ->badge()
                    ->separator(','),
                TextColumn::make('location')
                    ->label('Property location')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('property_type')
                    ->toggleable(),
                TextColumn::make('price_range')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                ...LeadFilters::tableFilters(),
                TrashedFilter::make()
                    ->visible(fn (): bool => auth()->user()?->canAdminister() ?? false),
            ])
            ->recordActions([
                EditAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
                DeleteAction::make(),
                self::logActivityAction(),
                LeadEmailAction::make(),
                self::enrollInPlanAction(),
                self::removeFromPlanAction(),
                Action::make('createRelatedLead')
                    ->label('Create related lead')
                    ->url(fn (Lead $record): string => LeadResource::getUrl('create', [
                        'related' => $record->id,
                    ], isAbsolute: false)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    LeadBulkActions::changeStatus(),
                    LeadBulkActions::changeSource(),
                    LeadBulkActions::assignAgents(),
                    self::enrollInPlanBulkAction(),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function enrollInPlanAction(): Action
    {
        return Action::make('enrollInPlan')
            ->label('Enroll in plan')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->modalHeading('Enroll in plan')
            ->successNotificationTitle('Lead enrolled in the plan.')
            ->authorize(fn (Lead $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->schema([
                Select::make('action_plan_id')
                    ->label('Plan')
                    ->options(fn (): array => self::enrollablePlans())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (Lead $record, array $data, Action $action, Schema $schema): void {
                $plan = ActionPlan::query()->find($data['action_plan_id'] ?? null);

                if (! $plan instanceof ActionPlan) {
                    throw self::actionValidation($schema, 'action_plan_id', 'Choose a plan.');
                }

                try {
                    app(ActionPlanEnroller::class)->enroll($record, $plan, self::actor());
                } catch (ValidationException $exception) {
                    $message = $exception->errors()['action_plan_id'][0] ?? 'Choose an active plan for this lead\'s office.';

                    throw self::actionValidation($schema, 'action_plan_id', $message);
                }

                $action->success();
            });
    }

    public static function removeFromPlanAction(): Action
    {
        return Action::make('removeFromPlan')
            ->label('Remove from plan')
            ->icon(Heroicon::OutlinedXCircle)
            ->modalHeading('Remove from plan')
            ->successNotificationTitle('Lead removed from the plan.')
            ->authorize(fn (Lead $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->visible(fn (Lead $record): bool => (bool) $record->active_action_plan_enrollments_exists)
            ->schema([
                Select::make('action_plan_enrollment_id')
                    ->label('Plan')
                    ->options(function (Lead $record): array {
                        return $record->activeActionPlanEnrollments()
                            ->with('plan')
                            ->orderBy('id')
                            ->get()
                            ->mapWithKeys(fn (ActionPlanEnrollment $enrollment): array => [
                                $enrollment->id => $enrollment->plan?->name ?? 'Plan',
                            ])
                            ->all();
                    })
                    ->required(),
            ])
            ->action(function (Lead $record, array $data, Action $action, Schema $schema): void {
                $enrollment = $record->activeActionPlanEnrollments()
                    ->whereKey($data['action_plan_enrollment_id'] ?? null)
                    ->first();

                if (! $enrollment instanceof ActionPlanEnrollment) {
                    throw self::actionValidation($schema, 'action_plan_enrollment_id', 'Choose a plan this lead is on.');
                }

                app(ActionPlanEnroller::class)->end($enrollment, ActionPlanEndReason::Manual);
                $action->success();
            });
    }

    public static function enrollInPlanBulkAction(): BulkAction
    {
        return BulkAction::make('bulkEnrollInPlan')
            ->label('Enroll in plan')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->deselectRecordsAfterCompletion()
            ->schema([
                Select::make('action_plan_id')
                    ->label('Plan')
                    ->options(fn (): array => self::enrollablePlans())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (Collection $records, array $data): void {
                $plan = ActionPlan::query()->find($data['action_plan_id'] ?? null);

                if (! $plan instanceof ActionPlan) {
                    return;
                }

                $enroller = app(ActionPlanEnroller::class);
                $actor = self::actor();
                $enrolled = 0;
                $skipped = 0;

                foreach ($records as $lead) {
                    if (! $lead instanceof Lead || ($actor instanceof User && ! $actor->can('update', $lead))) {
                        $skipped++;

                        continue;
                    }

                    $enrollment = $enroller->enroll($lead, $plan, $actor, rejectDuplicate: false);

                    if ($enrollment instanceof ActionPlanEnrollment) {
                        $enrolled++;
                    } else {
                        $skipped++;
                    }
                }

                $notification = Notification::make()
                    ->title($enrolled === 1 ? 'Enrolled 1 lead.' : "Enrolled {$enrolled} leads.")
                    ->success();

                if ($skipped > 0) {
                    $notification->body($skipped === 1 ? '1 lead was skipped.' : "{$skipped} leads were skipped.");
                }

                $notification->send();
            });
    }

    /**
     * @return array<int|string, string>
     */
    private static function enrollablePlans(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $query = ActionPlan::query()->where('is_active', true)->orderBy('name');

        if (! $user->seesAllOffices()) {
            $query->forOffice($user->location_id);
        }

        return $query->pluck('name', 'id')->all();
    }

    private static function actor(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    private static function actionValidation(Schema $schema, string $field, string $message): ValidationException
    {
        $path = $schema->getStatePath();
        $key = filled($path) ? $path.'.'.$field : $field;

        return ValidationException::withMessages([
            $key => $message,
        ]);
    }

    public static function logActivityAction(): Action
    {
        return Action::make('logActivity')
            ->label('Log activity')
            ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
            ->modalHeading('Log activity')
            ->successNotificationTitle('Activity logged.')
            ->authorize(fn (Lead $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->schema(LeadActivityForm::components())
            ->action(function (Lead $record, array $data, Action $action): void {
                $record->activities()->create([
                    ...$data,
                    'user_id' => auth()->id(),
                ]);

                $action->success();
            });
    }
}
