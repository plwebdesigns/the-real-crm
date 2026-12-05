<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Location;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadDuplicateTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_email_matches_before_phone_and_only_inside_the_office_including_trash(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $older = Lead::factory()->recycle($downtown)->create([
            'email' => 'Ada@Example.com',
            'phone' => '305-555-0100',
        ]);
        $newer = Lead::factory()->recycle($downtown)->create([
            'email' => 'ada@example.com',
            'phone' => '305-555-0199',
        ]);
        $trashed = Lead::factory()->recycle($downtown)->create([
            'email' => 'gone@example.com',
            'phone' => '305-555-0177',
        ]);
        $trashed->delete();
        Lead::factory()->recycle($westside)->create([
            'email' => 'ada@example.com',
            'phone' => '305-555-0100',
        ]);

        $byEmail = Lead::findDuplicateInOffice($downtown->id, ' ada@example.com ', '305-555-0177');
        $byPhone = Lead::findDuplicateInOffice($downtown->id, null, '(305) 555-0199');
        $trashedMatch = Lead::findDuplicateInOffice($downtown->id, 'gone@example.com', null);
        $otherOffice = Lead::findDuplicateInOffice($westside->id, 'gone@example.com', null);

        $this->assertTrue($byEmail?->is($older));
        $this->assertTrue($byPhone?->is($newer));
        $this->assertTrue($trashedMatch?->is($trashed));
        $this->assertNotNull($trashedMatch?->deleted_at);
        $this->assertNull($otherOffice);
        $this->assertSame(0, Lead::query()->whereKey($trashed->id)->count());
    }
}
