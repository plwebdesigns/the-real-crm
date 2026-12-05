<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\LeadSources\LeadSourceResource;
use App\Filament\Resources\LeadSources\Pages\ManageLeadSources;
use App\Filament\Resources\LeadStatuses\LeadStatusResource;
use App\Filament\Resources\LeadStatuses\Pages\ManageLeadStatuses;
use App\Filament\Resources\SaleStatuses\Pages\ManageSaleStatuses;
use App\Filament\Resources\SaleStatuses\SaleStatusResource;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeadStatusResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function lookupResources(): array
    {
        return [
            'lead statuses' => [LeadStatusResource::class],
            'sale statuses' => [SaleStatusResource::class],
            'lead sources' => [LeadSourceResource::class],
        ];
    }

    #[DataProvider('lookupResources')]
    public function test_guest_is_redirected_from_lookup_resource(string $resource): void
    {
        $this->get($resource::getUrl(isAbsolute: false))->assertRedirect();
    }

    #[DataProvider('lookupResources')]
    public function test_super_admin_can_view_lookup_resource(string $resource): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get($resource::getUrl(isAbsolute: false))
            ->assertOk();
    }

    #[DataProvider('lookupResources')]
    public function test_office_manager_can_view_lookup_resource(string $resource): void
    {
        $admin = User::factory()->officeManager()->create();

        $this->actingAs($admin)
            ->get($resource::getUrl(isAbsolute: false))
            ->assertOk();
    }

    /**
     * @param  class-string  $page
     * @param  class-string<Model>  $model
     */
    #[DataProvider('lookupPages')]
    public function test_office_manager_cannot_create_a_lookup_record(string $page, string $model): void
    {
        $admin = User::factory()->officeManager()->create();

        Livewire::actingAs($admin)
            ->test($page)
            ->assertActionHidden('create');

        $this->assertSame(0, $model::query()->count());
    }

    #[DataProvider('lookupResources')]
    public function test_agent_cannot_view_lookup_resource(string $resource): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get($resource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_super_admin_can_create_a_lead_status(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageLeadStatuses::class)
            ->callAction('create', [
                'name' => 'Warm',
                'slug' => 'warm',
            ]);

        $this->assertDatabaseHas(LeadStatus::class, [
            'name' => 'Warm',
            'slug' => 'warm',
        ]);
    }

    /**
     * @return array<string, array{0: class-string, 1: class-string<Model>}>
     */
    public static function lookupPages(): array
    {
        return [
            'lead statuses' => [ManageLeadStatuses::class, LeadStatus::class],
            'sale statuses' => [ManageSaleStatuses::class, SaleStatus::class],
            'lead sources' => [ManageLeadSources::class, LeadSource::class],
        ];
    }

    #[DataProvider('lookupResources')]
    public function test_office_manager_sees_lookup_resources_in_navigation(string $resource): void
    {
        $admin = User::factory()->officeManager()->create();
        $label = $resource::getNavigationLabel();

        $html = $this->actingAs($admin)
            ->get(LeadResource::getUrl(isAbsolute: false))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/fi-sidebar-item-label\b[^>]*>\s*'.preg_quote($label, '/').'\s*</s',
            (string) $html,
        );
    }

    #[DataProvider('lookupResources')]
    public function test_super_admin_sees_lookup_resources_in_navigation(string $resource): void
    {
        $admin = User::factory()->superAdmin()->create();
        $label = $resource::getNavigationLabel();

        $html = $this->actingAs($admin)
            ->get(LeadResource::getUrl(isAbsolute: false))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/fi-sidebar-item-label\b[^>]*>\s*'.preg_quote($label, '/').'\s*</s',
            (string) $html,
        );
    }

    #[DataProvider('lookupPages')]
    public function test_super_admin_cannot_delete_a_lookup_record_that_is_in_use(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $record = $model::factory()->create();
        $this->attachDependents($record, 2);

        Livewire::actingAs($admin)
            ->test($page)
            ->callTableAction('delete', $record)
            ->assertNotified($this->inUseMessage($record, 2));

        $this->assertModelExists($record);
    }

    #[DataProvider('lookupPages')]
    public function test_super_admin_can_delete_an_unused_lookup_record(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $record = $model::factory()->create();

        Livewire::actingAs($admin)
            ->test($page)
            ->callTableAction('delete', $record);

        $this->assertModelMissing($record);
    }

    #[DataProvider('lookupPages')]
    public function test_bulk_delete_stops_when_any_selected_lookup_record_is_in_use(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $used = $model::factory()->create();
        $unused = $model::factory()->create();
        $this->attachDependents($used, 2);

        Livewire::actingAs($admin)
            ->test($page)
            ->callTableBulkAction('delete', [$used, $unused])
            ->assertNotified($this->inUseMessage($used, 2));

        $this->assertModelExists($used);
        $this->assertModelExists($unused);
    }

    #[DataProvider('lookupPages')]
    public function test_bulk_delete_removes_unused_lookup_records(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $first = $model::factory()->create();
        $second = $model::factory()->create();

        Livewire::actingAs($admin)
            ->test($page)
            ->callTableBulkAction('delete', [$first, $second]);

        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
    }

    public function test_sale_status_with_only_checklist_items_can_be_deleted(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $status = SaleStatus::factory()->create();
        $item = $status->checklistItems()->create([
            'name' => 'Purchase Contract',
            'slug' => 'contract',
            'is_required' => false,
            'sort_order' => 1,
        ]);

        Livewire::actingAs($admin)
            ->test(ManageSaleStatuses::class)
            ->callTableAction('delete', $status);

        $this->assertModelMissing($status);
        $this->assertModelMissing($item);
    }

    #[DataProvider('lookupPages')]
    public function test_renaming_a_lookup_record_keeps_its_slug(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $record = $model::factory()->create([
            'name' => 'QA TEST Status',
            'slug' => 'qa-test-status',
        ]);

        Livewire::actingAs($admin)
            ->test($page)
            ->mountTableAction('edit', $record)
            ->set('mountedActions.0.data.name', 'QA TEST Status Edited')
            ->assertSchemaStateSet([
                'slug' => 'qa-test-status',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $fresh = $model::query()->findOrFail($record->getKey());

        $this->assertSame('QA TEST Status Edited', $fresh->name);
        $this->assertSame('qa-test-status', $fresh->slug);
    }

    public function test_creating_a_lead_status_fills_an_untouched_slug_from_the_name(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageLeadStatuses::class)
            ->mountAction('create')
            ->set('mountedActions.0.data.name', 'QA Test Source')
            ->assertSchemaStateSet([
                'slug' => 'qa-test-source',
            ])
            ->set('mountedActions.0.data.name', 'QA Test Source Three')
            ->assertSchemaStateSet([
                'slug' => 'qa-test-source-three',
            ]);
    }

    public function test_a_manually_edited_slug_is_not_overwritten_by_the_name(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageLeadStatuses::class)
            ->mountAction('create')
            ->assertFormFieldExists('name', function (TextInput $field): bool {
                return array_key_exists('x-on:blur.capture', $field->getExtraInputAttributes());
            })
            ->set('mountedActions.0.data.name', 'QA Test Source')
            ->assertSchemaStateSet([
                'slug' => 'qa-test-source',
            ])
            ->set('mountedActions.0.data.slug_manually_edited', true)
            ->set('mountedActions.0.data.name', 'QA Test Source Three')
            ->assertSchemaStateSet([
                'slug' => 'qa-test-source',
            ]);
    }

    public function test_editing_a_lead_status_does_not_offer_to_rewrite_the_slug(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $status = LeadStatus::factory()->create([
            'name' => 'QA TEST Status',
            'slug' => 'qa-test-status',
        ]);

        Livewire::actingAs($admin)
            ->test(ManageLeadStatuses::class)
            ->mountTableAction('edit', $status)
            ->assertFormFieldExists('name', function (TextInput $field): bool {
                return ! array_key_exists('x-on:blur.capture', $field->getExtraInputAttributes());
            });
    }

    #[DataProvider('lookupPages')]
    public function test_lookup_names_must_be_unique(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $model::factory()->create([
            'name' => 'Warm',
            'slug' => 'warm',
        ]);

        Livewire::actingAs($admin)
            ->test($page)
            ->callAction('create', [
                'name' => 'Warm',
                'slug' => 'warm-two',
            ])
            ->assertHasActionErrors(['name' => 'The name has already been taken.']);

        $this->assertSame(1, $model::query()->where('name', 'Warm')->count());
    }

    #[DataProvider('lookupPages')]
    public function test_editing_a_lookup_record_can_keep_its_name(string $page, string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $record = $model::factory()->create([
            'name' => 'Warm',
            'slug' => 'warm',
        ]);

        Livewire::actingAs($admin)
            ->test($page)
            ->callTableAction('edit', $record, [
                'name' => 'Warm',
                'slug' => 'warm',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('warm', $record->fresh()->slug);
    }

    private function attachDependents(Model $record, int $count): void
    {
        if ($record instanceof LeadStatus) {
            Lead::factory()->count($count)->for($record, 'status')->create();

            return;
        }

        if ($record instanceof LeadSource) {
            Lead::factory()->count($count)->for($record, 'source')->create();

            return;
        }

        if ($record instanceof SaleStatus) {
            Sale::factory()->count($count)->for($record, 'status')->create();
        }
    }

    private function inUseMessage(Model $record, int $count): string
    {
        $noun = $record instanceof SaleStatus ? 'sale' : 'lead';
        $label = $count === 1 ? $noun : $noun.'s';

        return "Can't delete: used by {$count} {$label}";
    }
}
