<?php

namespace Tests\Feature;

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
        $this->assertFalse($otherManager->can('view', $list));
        $this->assertTrue($broker->can('view', $list));
        $this->assertTrue($superAdmin->can('view', $list));
        $this->assertFalse($broker->can('delete', $list));
        $this->assertTrue($broker->can('share', [SavedList::class, $westside]));
        $this->assertTrue($superAdmin->can('share', [SavedList::class, $downtown]));
        $this->assertFalse($colleague->can('share', SavedList::class));
    }
}
