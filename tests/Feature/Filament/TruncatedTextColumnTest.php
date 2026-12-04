<?php

namespace Tests\Feature\Filament;

use App\Enums\LeadActivityType;
use App\Enums\TaskType;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\TruncatedTextColumn;
use App\Filament\Widgets\MyTasksTable;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TruncatedTextColumnTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_task_notes_stay_on_one_line_and_open_the_full_text(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
        $notes = "Call about the revised offer before inspection tomorrow morning please.\nBring <script>alert(1)</script>.";
        $task = Task::factory()->for($lead)->for($agent)->create([
            'type' => TaskType::Call,
            'notes' => $notes,
        ]);

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->assertSee('Call about the revised offer before inspection tomorrow morn...')
            ->assertDontSee('Bring <script>alert(1)</script>')
            ->assertSeeHtml("mountTableAction(&#039;viewNotes&#039;, &#039;{$task->getKey()}&#039;)")
            ->assertSeeHtml(TaskResource::getUrl('edit', ['record' => $task], isAbsolute: false))
            ->assertTableColumnExists('notes', function (TextColumn $column): bool {
                return $column->getCharacterLimit() === 60
                    && $column->canWrap() === false
                    && $column->getPlaceholder() === '—';
            })
            ->assertActionExists(TestAction::make('viewNotes')->table($task), function (Action $action): bool {
                return $action->getModalCancelActionLabel() === 'Close'
                    && $action->getModalSubmitAction() === null;
            })
            ->mountAction(TestAction::make('viewNotes')->table($task))
            ->assertMountedActionModalSee('Call for Ada Lovelace')
            ->assertMountedActionModalSee('Call about the revised offer before inspection tomorrow morning please.')
            ->assertMountedActionModalSee('Bring <script>alert(1)</script>.')
            ->assertMountedActionModalSeeHtml('whitespace-pre-line')
            ->assertMountedActionModalDontSeeHtml('<script>alert(1)</script>')
            ->assertMountedActionModalSee('Close');

        $this->assertSame($notes, $task->fresh()->notes);
    }

    #[DataProvider('emptyNotes')]
    public function test_empty_task_notes_show_a_dash_and_are_not_clickable(?string $notes): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $task = Task::factory()->for($lead)->for($agent)->create([
            'notes' => $notes,
        ]);

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->assertSee('—')
            ->assertDontSeeHtml("mountTableAction(&#039;viewNotes&#039;, &#039;{$task->getKey()}&#039;)")
            ->assertSeeHtml(TaskResource::getUrl('edit', ['record' => $task], isAbsolute: false))
            ->assertActionHidden(TestAction::make('viewNotes')->table($task))
            ->assertTableColumnExists('notes', function (TextColumn $column): bool {
                return $column->isClickDisabled();
            }, $task);
    }

    public function test_lead_tasks_dashboard_today_and_activities_use_the_truncated_column(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
        $task = Task::factory()->for($lead)->for($agent)->create([
            'type' => TaskType::Call,
            'notes' => 'Confirm the walkthrough before the inspection tomorrow morning, then send the summary.',
            'due_at' => '2026-09-14 09:00:00',
        ]);
        $activity = LeadActivity::factory()->for($lead)->for($agent)->create([
            'type' => LeadActivityType::Email,
            'body' => "Left a voicemail about the listing and the inspection date.\nAsked them to call back tomorrow.",
        ]);

        $relationManager = Livewire::actingAs($agent)
            ->test(TasksRelationManager::class, [
                'ownerRecord' => $lead,
                'pageClass' => EditLead::class,
            ]);
        $this->assertTruncatedTextColumn($relationManager, 'notes', $task);
        $relationManager
            ->mountAction(TestAction::make(TruncatedTextColumn::actionName('notes'))->table($task))
            ->assertMountedActionModalSee('Call for Ada Lovelace')
            ->assertMountedActionModalSee('Confirm the walkthrough before the inspection tomorrow morning, then send the summary.');

        $myTasks = Livewire::actingAs($agent)->test(MyTasksTable::class);
        $this->assertTruncatedTextColumn($myTasks, 'notes', $task);

        $dueToday = Livewire::actingAs($agent)->test(MyTasksTable::class, [
            'dueThroughToday' => true,
        ]);
        $this->assertTruncatedTextColumn($dueToday, 'notes', $task);
        $dueToday->assertSee('Due today');

        $activities = Livewire::actingAs($agent)
            ->test(ActivitiesRelationManager::class, [
                'ownerRecord' => $lead,
                'pageClass' => EditLead::class,
            ]);
        $this->assertTruncatedTextColumn($activities, 'body', $activity);
        $activities
            ->mountAction(TestAction::make(TruncatedTextColumn::actionName('body'))->table($activity))
            ->assertMountedActionModalSee('Email')
            ->assertMountedActionModalSee('Left a voicemail about the listing and the inspection date.')
            ->assertMountedActionModalSee('Asked them to call back tomorrow.')
            ->assertMountedActionModalSeeHtml('whitespace-pre-line');
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function emptyNotes(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'whitespace' => ['   '],
        ];
    }

    private function assertTruncatedTextColumn(Testable $component, string $name, Model $record): void
    {
        $component
            ->assertCanSeeTableRecords([$record])
            ->assertTableColumnExists($name, function (TextColumn $column): bool {
                return $column->getCharacterLimit() === 60
                    && $column->canWrap() === false
                    && $column->getPlaceholder() === '—'
                    && $column->isClickDisabled() === false;
            }, $record)
            ->assertActionVisible(TestAction::make(TruncatedTextColumn::actionName($name))->table($record));
    }
}
