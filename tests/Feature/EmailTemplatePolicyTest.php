<?php

namespace Tests\Feature;

use App\Models\EmailTemplate;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class EmailTemplatePolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_managers_brokers_and_super_admins_manage_templates_in_scope(): void
    {
        $office = Location::factory()->create();
        $template = EmailTemplate::factory()->recycle($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $otherManager = User::factory()->officeManager()->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $agent = User::factory()->for($office)->create();

        $this->assertTrue($manager->can('viewAny', EmailTemplate::class));
        $this->assertTrue($manager->can('view', $template));
        $this->assertTrue($manager->can('create', EmailTemplate::class));
        $this->assertTrue($manager->can('update', $template));
        $this->assertTrue($manager->can('delete', $template));

        $this->assertTrue($broker->can('view', $template));
        $this->assertTrue($broker->can('update', $template));
        $this->assertTrue($broker->can('delete', $template));
        $this->assertTrue($superAdmin->can('update', $template));

        $this->assertFalse($otherManager->can('view', $template));
        $this->assertFalse($otherManager->can('update', $template));
        $this->assertFalse($otherManager->can('delete', $template));
        $this->assertFalse($agent->can('viewAny', EmailTemplate::class));
        $this->assertFalse($agent->can('view', $template));
        $this->assertFalse($agent->can('create', EmailTemplate::class));
        $this->assertFalse($agent->can('update', $template));
        $this->assertFalse($agent->can('delete', $template));
    }
}
