<?php

namespace Tests\Feature;

use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeadStatusPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function lookupModels(): array
    {
        return [
            'lead status' => [LeadStatus::class],
            'sale status' => [SaleStatus::class],
            'lead source' => [LeadSource::class],
            'sale checklist item' => [SaleDocumentChecklistItem::class],
        ];
    }

    #[DataProvider('lookupModels')]
    public function test_super_admin_can_manage_lookup_records(string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $record = $model::factory()->create();

        $this->assertTrue($admin->can('viewAny', $model));
        $this->assertTrue($admin->can('create', $model));
        $this->assertTrue($admin->can('update', $record));
        $this->assertTrue($admin->can('delete', $record));
        $this->assertTrue($admin->can('deleteAny', $model));
    }

    #[DataProvider('lookupModels')]
    public function test_office_manager_can_view_lookup_records_and_cannot_change_them(string $model): void
    {
        $admin = User::factory()->officeManager()->create();
        $record = $model::factory()->create();

        $this->assertTrue($admin->can('viewAny', $model));
        $this->assertTrue($admin->can('view', $record));
        $this->assertFalse($admin->can('create', $model));
        $this->assertFalse($admin->can('update', $record));
        $this->assertFalse($admin->can('delete', $record));
        $this->assertFalse($admin->can('deleteAny', $model));
    }

    #[DataProvider('lookupModels')]
    public function test_broker_can_view_lookup_records_and_cannot_change_them(string $model): void
    {
        $broker = User::factory()->broker()->create();
        $record = $model::factory()->create();

        $this->assertTrue($broker->can('viewAny', $model));
        $this->assertTrue($broker->can('view', $record));
        $this->assertFalse($broker->can('create', $model));
        $this->assertFalse($broker->can('update', $record));
        $this->assertFalse($broker->can('delete', $record));
        $this->assertFalse($broker->can('deleteAny', $model));
    }

    #[DataProvider('lookupModels')]
    public function test_agent_cannot_manage_lookup_records(string $model): void
    {
        $agent = User::factory()->create();
        $record = $model::factory()->create();

        $this->assertFalse($agent->can('viewAny', $model));
        $this->assertFalse($agent->can('create', $model));
        $this->assertFalse($agent->can('update', $record));
        $this->assertFalse($agent->can('delete', $record));
        $this->assertFalse($agent->can('deleteAny', $model));
    }
}
