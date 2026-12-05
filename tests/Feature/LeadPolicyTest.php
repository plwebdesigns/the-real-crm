<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeadPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function locationOwnedModels(): array
    {
        return [
            'lead' => [Lead::class],
        ];
    }

    #[DataProvider('locationOwnedModels')]
    public function test_agents_can_view_and_update_records_at_their_location_but_cannot_delete_them(string $model): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->for($location)->create();
        $record = $model::factory()->recycle($location)->create();

        $this->assertTrue($user->can('viewAny', $model));
        $this->assertTrue($user->can('create', $model));
        $this->assertTrue($user->can('view', $record));
        $this->assertTrue($user->can('update', $record));
        $this->assertFalse($user->can('delete', $record));
        $this->assertFalse($user->can('deleteAny', $model));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_office_admin_can_delete_records_at_their_location(string $model): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $record = $model::factory()->recycle($location)->create();

        $this->assertTrue($admin->can('delete', $record));
        $this->assertTrue($admin->can('deleteAny', $model));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_office_admin_cannot_delete_records_at_another_location(string $model): void
    {
        $admin = User::factory()->admin()->create();
        $record = $model::factory()->create();

        $this->assertFalse($admin->can('delete', $record));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_members_cannot_manage_records_at_another_location(string $model): void
    {
        $user = User::factory()->create();
        $record = $model::factory()->create();

        $this->assertFalse($user->can('view', $record));
        $this->assertFalse($user->can('update', $record));
        $this->assertFalse($user->can('delete', $record));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_super_admin_can_manage_records_at_any_location(string $model): void
    {
        $admin = User::factory()->superAdmin()->create();
        $record = $model::factory()->create();

        $this->assertTrue($admin->can('viewAny', $model));
        $this->assertTrue($admin->can('create', $model));
        $this->assertTrue($admin->can('view', $record));
        $this->assertTrue($admin->can('update', $record));
        $this->assertTrue($admin->can('delete', $record));
        $this->assertTrue($admin->can('deleteAny', $model));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_broker_can_manage_a_lead_in_any_office(string $model): void
    {
        $broker = User::factory()->broker()->create();
        $record = $model::factory()->create();

        $this->assertTrue($broker->can('viewAny', $model));
        $this->assertTrue($broker->can('create', $model));
        $this->assertTrue($broker->can('view', $record));
        $this->assertTrue($broker->can('update', $record));
        $this->assertTrue($broker->can('delete', $record));
        $this->assertTrue($broker->can('deleteAny', $model));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_agent_sees_only_assigned_leads_when_the_office_requires_it(string $model): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $mine = $model::factory()->recycle($location)->create();
        $mine->agents()->attach($agent);
        $theirs = $model::factory()->recycle($location)->create();
        $theirs->agents()->attach($teammate);
        $unassigned = $model::factory()->recycle($location)->create();

        $this->assertTrue($agent->can('create', $model));
        $this->assertTrue($agent->can('view', $mine));
        $this->assertTrue($agent->can('update', $mine));
        $this->assertFalse($agent->can('delete', $mine));
        $this->assertFalse($agent->can('view', $theirs));
        $this->assertFalse($agent->can('update', $theirs));
        $this->assertFalse($agent->can('view', $unassigned));
        $this->assertFalse($agent->can('update', $unassigned));
    }

    #[DataProvider('locationOwnedModels')]
    public function test_managers_still_see_unassigned_leads_when_agents_are_limited(string $model): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $unassigned = $model::factory()->recycle($location)->create();

        $this->assertTrue($manager->can('view', $unassigned));
        $this->assertTrue($manager->can('update', $unassigned));
        $this->assertTrue($manager->can('delete', $unassigned));
        $this->assertTrue($broker->can('view', $unassigned));
        $this->assertTrue($broker->can('update', $unassigned));
        $this->assertTrue($superAdmin->can('view', $unassigned));
        $this->assertTrue($superAdmin->can('update', $unassigned));
    }

    public function test_office_managers_import_only_their_office_and_agents_cannot_import(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $agent = User::factory()->for($downtown)->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertTrue($manager->can('import', Lead::class));
        $this->assertTrue($manager->can('import', [Lead::class, $downtown]));
        $this->assertFalse($manager->can('import', [Lead::class, $westside]));
        $this->assertFalse($agent->can('import', Lead::class));
        $this->assertFalse($agent->can('import', [Lead::class, $downtown]));
        $this->assertTrue($broker->can('import', [Lead::class, $westside]));
        $this->assertTrue($superAdmin->can('import', [Lead::class, $downtown]));
        $this->assertTrue($manager->canAdminister());
        $this->assertFalse($manager->can('import', [Lead::class, $westside]));
    }

    public function test_send_email_follows_who_can_see_the_lead(): void
    {
        $shared = Location::factory()->create();
        $limited = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($shared)->create();
        $limitedAgent = User::factory()->for($limited)->create();
        $teammate = User::factory()->for($limited)->create();
        $manager = User::factory()->officeManager()->for($shared)->create();
        $otherManager = User::factory()->officeManager()->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $sharedLead = Lead::factory()->recycle($shared)->create();
        $mine = Lead::factory()->recycle($limited)->create();
        $mine->agents()->attach($limitedAgent);
        $theirs = Lead::factory()->recycle($limited)->create();
        $theirs->agents()->attach($teammate);
        $trashed = Lead::factory()->recycle($shared)->create();
        $trashed->delete();

        $this->assertTrue($agent->can('sendEmail', $sharedLead));
        $this->assertTrue($manager->can('sendEmail', $sharedLead));
        $this->assertTrue($broker->can('sendEmail', $sharedLead));
        $this->assertTrue($superAdmin->can('sendEmail', $sharedLead));
        $this->assertTrue($limitedAgent->can('sendEmail', $mine));

        $this->assertFalse($agent->can('sendEmail', $mine));
        $this->assertFalse($otherManager->can('sendEmail', $sharedLead));
        $this->assertFalse($limitedAgent->can('sendEmail', $theirs));
        $this->assertFalse($manager->can('sendEmail', $trashed));
        $this->assertFalse($broker->can('sendEmail', $trashed));
        $this->assertFalse($superAdmin->can('sendEmail', $trashed));
    }
}
