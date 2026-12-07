<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Location;
use App\Models\SavedList;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SavedListPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_personal_lists_are_visible_only_to_the_owner(): void
    {
        $location = Location::factory()->create();
        $owner = User::factory()->for($location)->create();
        $colleague = User::factory()->for($location)->create();
        $list = SavedList::factory()->for($owner)->create();

        $this->assertTrue($owner->can('view', $list));
        $this->assertTrue($owner->can('update', $list));
        $this->assertTrue($owner->can('delete', $list));
        $this->assertFalse($colleague->can('view', $list));
        $this->assertFalse($colleague->can('delete', $list));
        $this->assertTrue($owner->can('create', SavedList::class));
        $this->assertFalse($owner->can('share', SavedList::class));
    }

    public function test_office_managers_share_with_their_office_only(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $sameOfficeManager = User::factory()->officeManager()->for($downtown)->create();
        $colleague = User::factory()->for($downtown)->create();
        $otherManager = User::factory()->officeManager()->for($westside)->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $list = SavedList::factory()->for($manager)->shared()->create([
            'location_id' => $downtown->id,
        ]);

        $this->assertTrue($manager->can('share', SavedList::class));
        $this->assertTrue($manager->can('share', [SavedList::class, $downtown]));
        $this->assertFalse($manager->can('share', [SavedList::class, $westside]));
        $this->assertTrue($colleague->can('view', $list));
        $this->assertFalse($colleague->can('delete', $list));
        $this->assertTrue($sameOfficeManager->can('delete', $list));
        $this->assertFalse($otherManager->can('view', $list));
        $this->assertFalse($otherManager->can('delete', $list));
        $this->assertTrue($broker->can('view', $list));
        $this->assertTrue($broker->can('delete', $list));
        $this->assertTrue($superAdmin->can('view', $list));
        $this->assertTrue($superAdmin->can('delete', $list));
        $this->assertTrue($broker->can('share', [SavedList::class, $westside]));
        $this->assertTrue($superAdmin->can('share', [SavedList::class, $downtown]));
        $this->assertFalse($colleague->can('share', SavedList::class));
    }

    public function test_a_shared_list_is_hidden_when_the_owner_can_no_longer_share_it(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $agent = User::factory()->for($downtown)->create();
        $moved = SavedList::factory()->for($manager)->shared()->create([
            'location_id' => $downtown->id,
            'name' => 'Moved',
        ]);
        $deactivatedOwner = User::factory()->officeManager()->for($downtown)->create();
        $deactivated = SavedList::factory()->for($deactivatedOwner)->shared()->create([
            'location_id' => $downtown->id,
            'name' => 'Deactivated',
        ]);

        $manager->forceFill(['role' => UserRole::Agent])->save();
        $deactivatedOwner->deactivate();

        $this->assertFalse($agent->can('view', $moved->fresh()));
        $this->assertFalse(SavedList::query()->visibleTo($agent)->whereKey($moved->id)->exists());
        $this->assertFalse($agent->can('view', $deactivated->fresh()));
        $this->assertFalse(SavedList::query()->visibleTo($agent)->whereKey($deactivated->id)->exists());
        $this->assertTrue($manager->can('view', $moved->fresh()));
    }
}
