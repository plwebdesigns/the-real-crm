<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Location;
use App\Models\User;
use App\Support\UserRoleBackfill;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserRoleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_users_table_stores_a_role_and_drops_the_admin_flags(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertTrue(Schema::hasColumn('users', 'deactivated_at'));
        $this->assertFalse(Schema::hasColumn('users', 'is_admin'));
        $this->assertFalse(Schema::hasColumn('users', 'is_super_admin'));
    }

    public function test_backfill_maps_the_retired_admin_flags_onto_roles(): void
    {
        Schema::create('user_role_backfill_samples', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_super_admin')->default(false);
            $table->string('role')->default(UserRole::Agent->value);
        });

        try {
            DB::table('user_role_backfill_samples')->insert([
                ['is_admin' => true, 'is_super_admin' => true],
                ['is_admin' => false, 'is_super_admin' => true],
                ['is_admin' => true, 'is_super_admin' => false],
                ['is_admin' => false, 'is_super_admin' => false],
            ]);

            UserRoleBackfill::apply('user_role_backfill_samples');

            $this->assertSame([
                UserRole::SuperAdmin->value,
                UserRole::SuperAdmin->value,
                UserRole::OfficeManager->value,
                UserRole::Agent->value,
            ], DB::table('user_role_backfill_samples')->orderBy('id')->pluck('role')->all());
        } finally {
            Schema::drop('user_role_backfill_samples');
        }
    }

    /**
     * @param  array{agent: bool, office_manager: bool, broker: bool, super_admin: bool, administer: bool, all_offices: bool, read_only: bool, requires_location: bool}  $expected
     */
    #[DataProvider('roleHelpers')]
    public function test_role_helpers(string $state, array $expected): void
    {
        $user = User::factory()->{$state}()->create();
        $ownOffice = Location::factory()->create();
        $user->forceFill([
            'location_id' => $expected['requires_location'] ? $ownOffice->id : null,
        ])->save();
        $user->refresh();

        $this->assertSame($expected['agent'], $user->isAgent());
        $this->assertSame($expected['office_manager'], $user->isOfficeManager());
        $this->assertSame($expected['broker'], $user->isBroker());
        $this->assertSame($expected['super_admin'], $user->isSuperAdmin());
        $this->assertSame($expected['administer'], $user->canAdminister());
        $this->assertSame($expected['all_offices'], $user->seesAllOffices());
        $this->assertSame($expected['read_only'], $user->isReadOnly());
        $this->assertSame($expected['requires_location'], $user->requiresLocation());

        if ($expected['requires_location']) {
            $this->assertTrue($user->canAccessLocation($ownOffice->id));
            $this->assertFalse($user->canAccessLocation(Location::factory()->create()->id));
        } else {
            $this->assertTrue($user->canAccessLocation($ownOffice->id));
            $this->assertTrue($user->canAccessLocation(null));
        }
    }

    /**
     * @return array<string, array{0: string, 1: array{agent: bool, office_manager: bool, broker: bool, super_admin: bool, administer: bool, all_offices: bool, read_only: bool, requires_location: bool}}>
     */
    public static function roleHelpers(): array
    {
        return [
            'agent' => ['agent', self::helperRow(agent: true, requiresLocation: true)],
            'office manager' => ['officeManager', self::helperRow(officeManager: true, administer: true, requiresLocation: true)],
            'broker' => ['broker', self::helperRow(broker: true, administer: true, allOffices: true)],
            'super admin' => ['superAdmin', self::helperRow(superAdmin: true, administer: true, allOffices: true)],
        ];
    }

    public function test_a_deactivated_user_cannot_open_the_panel_or_sign_in(): void
    {
        $agent = User::factory()->deactivated()->create();
        $panel = Filament::getPanel('app');

        $this->assertFalse($agent->canAccessPanel($panel));
        $this->assertTrue(User::factory()->create()->canAccessPanel($panel));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $agent->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->actingAs($agent)
            ->get(Dashboard::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    /**
     * @return array{agent: bool, office_manager: bool, broker: bool, super_admin: bool, administer: bool, all_offices: bool, read_only: bool, requires_location: bool}
     */
    private static function helperRow(
        bool $agent = false,
        bool $officeManager = false,
        bool $broker = false,
        bool $superAdmin = false,
        bool $administer = false,
        bool $allOffices = false,
        bool $readOnly = false,
        bool $requiresLocation = false,
    ): array {
        return [
            'agent' => $agent,
            'office_manager' => $officeManager,
            'broker' => $broker,
            'super_admin' => $superAdmin,
            'administer' => $administer,
            'all_offices' => $allOffices,
            'read_only' => $readOnly,
            'requires_location' => $requiresLocation,
        ];
    }
}
