<?php

namespace App\Filament\Pages;

use App\Enums\LeadImportAssignmentMode;
use App\Enums\LeadImportDuplicateMode;
use App\Enums\LeadImportStatus;
use App\Enums\UserRole;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Jobs\ProcessLeadImport;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadImportPreset;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use App\Support\CsvImportException;
use App\Support\LeadImportFields;
use App\Support\LeadImportPreview;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

/**
 * @property-read Schema $form
 */
class ImportLeads extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'import-leads';

    protected static ?string $title = 'Import leads';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected string $view = 'filament.pages.import-leads';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public ?int $importId = null;

    public string $step = 'upload';

    /**
     * @var list<string>
     */
    public array $headers = [];

    /**
     * @var array<int, string>
     */
    public array $offices = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $preview = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('import', Lead::class);
    }

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        if ($user->seesAllOffices()) {
            $this->offices = Location::query()->orderBy('name')->pluck('name', 'id')->all();
        }

        $importId = request()->integer('import');

        if ($importId === 0) {
            return;
        }

        $import = LeadImport::query()->visibleTo($user)->find($importId);
        abort_unless($import instanceof LeadImport, 404);

        if ($import->status !== LeadImportStatus::Draft) {
            $this->redirect(LeadImportResource::getUrl('view', ['record' => $import], isAbsolute: false));

            return;
        }

        $this->importId = $import->id;
        $this->headers = array_values($import->options['headers'] ?? []);
        $this->step = 'map';
        $this->form->fill($this->initialState());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components($this->headers === [] ? [] : $this->fields());
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        if ($this->importId === null || $this->step === 'done') {
            return $schema->components([]);
        }

        return $schema->components([
            $this->getFormContentComponent(),
        ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('showPreview')
            ->footer([
                Actions::make([
                    Action::make('showPreview')
                        ->label('Preview')
                        ->submit('showPreview')
                        ->visible(fn (): bool => $this->step === 'map'),
                    Action::make('backToMapping')
                        ->label('Back to mapping')
                        ->color('gray')
                        ->visible(fn (): bool => $this->step === 'preview')
                        ->action(function (): void {
                            $this->step = 'map';
                        }),
                    Action::make('confirmImport')
                        ->label('Start import')
                        ->visible(fn (): bool => $this->step === 'preview')
                        ->action(fn () => $this->confirmImport()),
                ]),
            ]);
    }

    public function applyBuiltin(string $key): void
    {
        $this->fillColumns(LeadImportFields::applyBuiltin($key, $this->headers));
    }

    public function savePreset(): void
    {
        $import = $this->draft();
        $name = trim((string) ($this->data['preset_name'] ?? ''));

        if ($name === '') {
            Notification::make()->title('Name the preset before saving it.')->danger()->send();

            return;
        }

        LeadImportPreset::query()->updateOrCreate(
            ['location_id' => $import->location_id, 'name' => $name],
            [
                'user_id' => auth()->id(),
                'mapping' => $this->mappingFrom($this->data['columns'] ?? []),
            ],
        );

        Notification::make()->title('Preset saved.')->success()->send();
    }

    public function applySavedPreset(): void
    {
        $import = $this->draft();
        $presetId = $this->data['saved_preset_id'] ?? null;
        $preset = LeadImportPreset::query()
            ->where('location_id', $import->location_id)
            ->find($presetId);
        abort_unless($preset instanceof LeadImportPreset, 404);

        $this->fillColumns($preset->mapping ?? []);
    }

    public function deletePreset(): void
    {
        $import = $this->draft();
        $presetId = $this->data['saved_preset_id'] ?? null;
        $preset = LeadImportPreset::query()
            ->where('location_id', $import->location_id)
            ->find($presetId);
        abort_unless($preset instanceof LeadImportPreset, 404);
        $preset->delete();
        $this->data['saved_preset_id'] = null;

        Notification::make()->title('Preset deleted.')->success()->send();
    }

    public function showPreview(): void
    {
        $state = $this->form->getState();
        $import = $this->draft();
        $mapping = $this->mappingFrom($state['columns'] ?? []);
        $import->forceFill([
            'mapping' => $mapping,
            'default_lead_status_id' => $state['default_lead_status_id'] ?? null,
            'default_lead_source_id' => $state['default_lead_source_id'] ?? null,
            'duplicate_mode' => $state['duplicate_mode'] ?? LeadImportDuplicateMode::Skip->value,
            'assignment_mode' => $state['assignment_mode'] ?? LeadImportAssignmentMode::Column->value,
        ])->save();

        try {
            $this->preview = app(LeadImportPreview::class)->summarize(
                $import,
                $mapping,
            );
        } catch (CsvImportException $exception) {
            throw ValidationException::withMessages([
                'data.default_lead_status_id' => $exception->getMessage(),
            ]);
        }

        $this->step = 'preview';
    }

    public function confirmImport(): void
    {
        $state = $this->form->getState();
        $import = $this->draft();
        $options = $import->options ?? [];
        $options['headers'] = $this->headers;
        $options['round_robin_agent_ids'] = array_values(array_map(
            'intval',
            is_array($state['round_robin_agent_ids'] ?? null) ? $state['round_robin_agent_ids'] : [],
        ));
        $mapping = $this->mappingFrom($state['columns'] ?? []);

        if ($mapping === []) {
            $mapping = $import->mapping ?? [];
        }

        $import->forceFill([
            'mapping' => $mapping,
            'duplicate_mode' => $state['duplicate_mode'] ?? LeadImportDuplicateMode::Skip->value,
            'assignment_mode' => $state['assignment_mode'] ?? LeadImportAssignmentMode::Column->value,
            'notify_agents' => (bool) ($state['notify_agents'] ?? false),
            'enroll_action_plans' => (bool) ($state['enroll_action_plans'] ?? false),
            'default_lead_status_id' => $state['default_lead_status_id'] ?? null,
            'default_lead_source_id' => $state['default_lead_source_id'] ?? null,
            'options' => $options,
            'status' => LeadImportStatus::Pending,
        ])->save();

        ProcessLeadImport::dispatch($import->id);
        $this->step = 'done';

        Notification::make()
            ->title('Import started')
            ->success()
            ->send();
    }

    public function currentImport(): ?LeadImport
    {
        if ($this->importId === null) {
            return null;
        }

        return LeadImport::query()->find($this->importId);
    }

    /**
     * @return list<Component>
     */
    private function fields(): array
    {
        $columns = [];

        foreach ($this->headers as $index => $header) {
            $columns[] = Select::make('columns.'.$index)
                ->label($header)
                ->options(LeadImportFields::TARGETS)
                ->placeholder('Ignore this column')
                ->native(false)
                ->visible(fn (): bool => $this->step === 'map')
                ->dehydratedWhenHidden();
        }

        return [
            Text::make('Pick a template or map each column. Follow Up Boss exports Notes, Calls, and Texts, and numbered columns such as Notes 1 are each their own activity. A cell with a blank line between blocks becomes several activities. The help articles do not publish one official layout, and a real file may use a slightly different header. Map those by hand and save a preset. BoldTrail statuses such as New Lead do not match ours unless the names are the same. An unknown status or source fails that row. Blank cells use the defaults below.')
                ->visible(fn (): bool => $this->step === 'map'),
            Section::make('Template')
                ->visible(fn (): bool => $this->step === 'map')
                ->schema([
                    Actions::make([
                        Action::make('applyRealCrm')
                            ->label('The Real CRM')
                            ->action(fn () => $this->applyBuiltin('the_real_crm')),
                        Action::make('applyFollowUpBoss')
                            ->label('Follow Up Boss')
                            ->action(fn () => $this->applyBuiltin('follow_up_boss')),
                        Action::make('applyBoldtrail')
                            ->label('BoldTrail / kvCORE')
                            ->action(fn () => $this->applyBuiltin('boldtrail')),
                    ]),
                    Select::make('saved_preset_id')
                        ->label('Saved preset')
                        ->options(fn (): array => $this->presetOptions())
                        ->placeholder('Choose a saved preset')
                        ->native(false),
                    Actions::make([
                        Action::make('applySavedPreset')
                            ->label('Apply saved preset')
                            ->action(fn () => $this->applySavedPreset()),
                        Action::make('deletePreset')
                            ->label('Delete saved preset')
                            ->color('danger')
                            ->requiresConfirmation()
                            ->action(fn () => $this->deletePreset()),
                    ]),
                    TextInput::make('preset_name')
                        ->label('Save this mapping as')
                        ->maxLength(255),
                    Actions::make([
                        Action::make('savePreset')
                            ->label('Save preset')
                            ->action(fn () => $this->savePreset()),
                    ]),
                ]),
            Section::make('Columns')
                ->visible(fn (): bool => $this->step === 'map')
                ->schema($columns),
            Section::make('Options')
                ->schema([
                    Select::make('duplicate_mode')
                        ->label('Duplicates')
                        ->options(LeadImportDuplicateMode::class)
                        ->required()
                        ->default(LeadImportDuplicateMode::Skip->value)
                        ->dehydratedWhenHidden(),
                    Select::make('default_lead_status_id')
                        ->label('Default status')
                        ->options(fn (): array => LeadStatus::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->required()
                        ->dehydratedWhenHidden()
                        ->helperText('Used when the status cell is blank. An unknown status fails that row.'),
                    Select::make('default_lead_source_id')
                        ->label('Default source')
                        ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->required()
                        ->dehydratedWhenHidden()
                        ->helperText('Used when the source cell is blank. CSV Import is the usual default.'),
                    Select::make('assignment_mode')
                        ->label('Assignment')
                        ->options(LeadImportAssignmentMode::class)
                        ->required()
                        ->default(LeadImportAssignmentMode::Column->value)
                        ->live()
                        ->dehydratedWhenHidden(),
                    Select::make('round_robin_agent_ids')
                        ->label('Round-robin agents')
                        ->multiple()
                        ->options(fn (): array => $this->agentOptions())
                        ->helperText('Paused and deactivated agents are left out. An empty list leaves new leads unassigned.')
                        ->visible(fn (Get $get): bool => $get('assignment_mode') === LeadImportAssignmentMode::RoundRobin->value)
                        ->dehydratedWhenHidden(),
                    Toggle::make('notify_agents')
                        ->label('Notify assigned agents')
                        ->helperText('Off by default. This does not create the intake call task.')
                        ->dehydratedWhenHidden(),
                    Toggle::make('enroll_action_plans')
                        ->label('Enroll new leads in matching action plans')
                        ->helperText('Off by default. Updated duplicates are not enrolled.')
                        ->dehydratedWhenHidden(),
                ]),
            View::make('filament.lead-import.preview')
                ->viewData(fn (): array => ['preview' => $this->preview])
                ->visible(fn (): bool => $this->step === 'preview'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function initialState(): array
    {
        $source = LeadSource::query()->firstOrCreate(
            ['slug' => 'csv-import'],
            ['name' => 'CSV Import'],
        );
        $statusId = LeadStatus::query()->where('slug', 'new')->value('id')
            ?? LeadStatus::query()->orderBy('id')->value('id');

        return [
            'columns' => array_fill(0, count($this->headers), null),
            'duplicate_mode' => LeadImportDuplicateMode::Skip->value,
            'assignment_mode' => LeadImportAssignmentMode::Column->value,
            'default_lead_status_id' => $statusId,
            'default_lead_source_id' => $source->id,
            'notify_agents' => false,
            'enroll_action_plans' => false,
            'round_robin_agent_ids' => [],
            'preset_name' => null,
            'saved_preset_id' => null,
        ];
    }

    /**
     * @param  array<string, string>  $mapping
     */
    private function fillColumns(array $mapping): void
    {
        $columns = [];

        foreach ($this->headers as $index => $header) {
            $target = $mapping[$header] ?? null;
            $columns[$index] = is_string($target) && LeadImportFields::isTarget($target) ? $target : null;
        }

        $state = $this->form->getRawState();

        if ($state === []) {
            $state = $this->data ?? [];
        }

        $state['columns'] = $columns;
        $this->data = $state;
        $this->form->fill($state);
    }

    /**
     * @param  array<int|string, mixed>  $columns
     * @return array<string, string>
     */
    private function mappingFrom(array $columns): array
    {
        $mapping = [];

        foreach ($this->headers as $index => $header) {
            $target = $columns[$index] ?? null;

            if (is_string($target) && LeadImportFields::isTarget($target)) {
                $mapping[$header] = $target;
            }
        }

        return $mapping;
    }

    /**
     * @return array<int, string>
     */
    private function presetOptions(): array
    {
        $import = $this->currentImport();

        if (! $import instanceof LeadImport) {
            return [];
        }

        return LeadImportPreset::query()
            ->where('location_id', $import->location_id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function agentOptions(): array
    {
        $import = $this->currentImport();

        if (! $import instanceof LeadImport) {
            return [];
        }

        return User::query()
            ->where('location_id', $import->location_id)
            ->where('role', UserRole::Agent)
            ->where('routing_paused', false)
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private function draft(): LeadImport
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $import = LeadImport::query()
            ->visibleTo($user)
            ->find($this->importId);
        abort_unless($import instanceof LeadImport && $import->status === LeadImportStatus::Draft, 404);

        return $import;
    }
}
