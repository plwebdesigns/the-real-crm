<?php

namespace Tests\Feature\Audit;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Enums\UserRole;
use App\Filament\Auth\Login;
use App\Models\ActionPlan;
use App\Models\AuditLog;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\PersonalAccessToken;
use App\Models\Sale;
use App\Models\SavedList;
use App\Models\User;
use App\Support\LeadBulkChange;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Feature\Api\V1\InteractsWithApiV1;
use Tests\TestCase;

class AuditLogWriterTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_lead_lifecycle_writes_one_row_per_change_and_skips_no_op_updates(): void
    {
        $manager = User::factory()->officeManager()->create();
        $this->actingAs($manager);

        $lead = Lead::factory()->recycle($manager->location)->create(['first_name' => 'Ada']);

        $created = $this->latest(AuditEvent::Created, 'lead', $lead->id);
        $this->assertSame($manager->id, $created->actor_user_id);
        $this->assertSame($manager->location_id, $created->location_id);
        $this->assertSame(AuditChannel::Web, $created->channel);
        $this->assertSame('Ada', $created->changes['first_name']['new'] ?? null);

        $lead->update(['first_name' => 'Grace']);

        $updated = $this->latest(AuditEvent::Updated, 'lead', $lead->id);
        $this->assertSame('Ada', $updated->changes['first_name']['old'] ?? null);
        $this->assertSame('Grace', $updated->changes['first_name']['new'] ?? null);

        $before = AuditLog::query()->count();
        $lead->update(['first_name' => 'Grace']);
        $this->assertSame($before, AuditLog::query()->count());

        $lead->delete();
        $this->assertNotNull($this->latest(AuditEvent::Deleted, 'lead', $lead->id));

        $lead->restore();
        $this->assertNotNull($this->latest(AuditEvent::Restored, 'lead', $lead->id));

        $lead->forceDelete();
        $this->assertNotNull($this->latest(AuditEvent::ForceDeleted, 'lead', $lead->id));
    }

    public function test_sale_splits_users_and_other_audited_models_write_rows(): void
    {
        $manager = User::factory()->officeManager()->create();
        $this->actingAs($manager);
        $agent = User::factory()->for($manager->location)->create();

        $sale = Sale::factory()->withoutAgents()->recycle($manager->location)->create([
            'price' => '100000.00',
            'commission_percentage' => '3.0',
        ]);

        $this->assertNotNull($this->latest(AuditEvent::Created, 'sale', $sale->id));

        $sale->agents()->attach($agent->id, ['commission_percent' => 100]);
        $split = $this->latest(AuditEvent::Assigned, 'sale_user');
        $this->assertSame(100, (int) ($split->changes['commission_percent']['new'] ?? 0));

        $assignment = $sale->agents()->first()?->pivot;
        $assignment?->update(['commission_percent' => 80]);

        $splitUpdate = AuditLog::query()
            ->where('event', AuditEvent::Updated)
            ->where('subject_type', 'sale_user')
            ->latest('id')
            ->first();
        $this->assertNotNull($splitUpdate);
        $this->assertArrayHasKey('commission_percent', $splitUpdate->changes ?? []);

        $agent->update(['role' => UserRole::OfficeManager]);
        $this->assertNotNull($this->latest(AuditEvent::RoleChanged, 'user', $agent->id));

        $agent->update(['location_id' => Location::factory()->create()->id]);
        $this->assertNotNull($this->latest(AuditEvent::Updated, 'user', $agent->id));

        $agent->deactivate();
        $this->assertNotNull($this->latest(AuditEvent::Deactivated, 'user', $agent->id));

        $agent->reactivate();
        $this->assertNotNull($this->latest(AuditEvent::Reactivated, 'user', $agent->id));

        $office = $manager->location;
        $office?->update(['address' => '1 Main St']);
        $this->assertNotNull($this->latest(AuditEvent::Updated, 'location', $office?->id));

        $plan = ActionPlan::factory()->create(['location_id' => $manager->location_id, 'name' => 'New buyer']);
        $this->assertNotNull($this->latest(AuditEvent::Created, 'action_plan', $plan->id));

        $template = MilestoneTemplate::factory()->create(['location_id' => $manager->location_id]);
        $this->assertNotNull($this->latest(AuditEvent::Created, 'milestone_template', $template->id));

        $list = SavedList::factory()->create([
            'user_id' => $manager->id,
            'location_id' => $manager->location_id,
            'is_shared' => true,
            'name' => 'Shared buyers',
        ]);
        $list->update(['name' => 'Shared buyers updated']);
        $shared = $this->latest(AuditEvent::Updated, 'saved_list', $list->id);
        $this->assertArrayHasKey('name', $shared->changes ?? []);

        $endpoint = IntakeEndpoint::factory()->create(['location_id' => $manager->location_id]);
        $this->assertNotNull($this->latest(AuditEvent::Created, 'intake_endpoint', $endpoint->id));
    }

    public function test_secrets_are_redacted(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $user->update(['password' => 'replacement-password']);

        $row = $this->latest(AuditEvent::PasswordChanged, 'user', $user->id);
        $encoded = json_encode($row->changes);

        $this->assertSame('[redacted]', $row->changes['password']['old'] ?? null);
        $this->assertSame('[changed]', $row->changes['password']['new'] ?? null);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('replacement-password', $encoded);
        $this->assertStringNotContainsString($user->password, $encoded);

        $secret = 'JBSWY3DPEHPK3PXP';
        $user->saveAppAuthenticationSecret($secret);
        $enabled = $this->latest(AuditEvent::MfaEnabled, 'user', $user->id);
        $this->assertSame('app', $enabled->metadata['method'] ?? null);
        $this->assertStringNotContainsString($secret, $enabled->toJson());

        $user->saveAppAuthenticationRecoveryCodes([Hash::make('code-one'), Hash::make('code-two')]);
        $user->saveAppAuthenticationRecoveryCodes([Hash::make('code-three')]);
        $regenerated = $this->latest(AuditEvent::MfaRecoveryCodesRegenerated, 'user', $user->id);
        $this->assertStringNotContainsString('code-one', $regenerated->toJson());
        $this->assertStringNotContainsString('code-three', $regenerated->toJson());

        $token = $user->createToken('Zapier');
        $created = $this->latest(AuditEvent::Created, 'api_token', $token->accessToken->id);
        $this->assertStringNotContainsString($token->plainTextToken, $created->toJson());
        $this->assertStringNotContainsString((string) $token->accessToken->token, $created->toJson());

        $lead = Lead::factory()->recycle($user->location)->create(['notes' => 'short']);
        $lead->update(['notes' => str_repeat('a secret note ', 80)]);
        $note = $this->latest(AuditEvent::Updated, 'lead', $lead->id);
        $this->assertSame('[changed]', $note->changes['notes']['old'] ?? null);
        $this->assertSame('[changed]', $note->changes['notes']['new'] ?? null);
        $this->assertStringNotContainsString('a secret note', $note->toJson());
    }

    public function test_auth_events_write_rows_without_passwords(): void
    {
        $user = User::factory()->create();

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'wrong-password',
            ])
            ->call('authenticate');

        $failed = AuditLog::query()->where('event', AuditEvent::LoginFailed)->latest('id')->first();
        $this->assertNotNull($failed);
        $this->assertSame($user->email, $failed->metadata['email'] ?? null);
        $this->assertStringNotContainsString('wrong-password', $failed->toJson());

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect();

        $this->assertNotNull(AuditLog::query()->where('event', AuditEvent::Login)->where('subject_id', $user->id)->first());

        auth()->logout();

        $this->assertNotNull(AuditLog::query()->where('event', AuditEvent::Logout)->where('subject_id', $user->id)->first());

        Event::dispatch(new Lockout(Request::create('/login', 'POST', ['email' => 'locked@example.com'])));

        $lockout = AuditLog::query()->where('event', AuditEvent::Lockout)->latest('id')->first();
        $this->assertNotNull($lockout);
        $this->assertSame('locked@example.com', $lockout->metadata['email'] ?? null);
    }

    public function test_pivot_assignment_changes_are_logged(): void
    {
        $manager = User::factory()->officeManager()->create();
        $this->actingAs($manager);
        $agent = User::factory()->for($manager->location)->create();
        $lead = Lead::factory()->recycle($manager->location)->create();

        $lead->agents()->attach($agent->id);
        $assigned = $this->latest(AuditEvent::Assigned, 'lead_user');
        $this->assertSame($agent->id, (int) ($assigned->changes['user_id']['new'] ?? 0));

        $lead->agents()->detach($agent->id);
        $this->assertNotNull($this->latest(AuditEvent::Unassigned, 'lead_user'));
    }

    public function test_a_bulk_change_shares_one_batch_id_and_keeps_the_timeline_note(): void
    {
        $manager = User::factory()->officeManager()->create();
        $status = LeadStatus::factory()->create();
        $other = LeadStatus::factory()->create();
        $leads = Lead::factory()->count(3)->recycle($manager->location)->create([
            'lead_status_id' => $other->id,
        ]);

        $result = app(LeadBulkChange::class)->changeStatus($leads, $manager, $status->id, 3);

        $this->assertSame(3, $result['updated']);

        $rows = AuditLog::query()->where('event', AuditEvent::BulkUpdated)->get();
        $this->assertCount(3, $rows);
        $this->assertCount(1, $rows->pluck('batch_id')->unique());

        foreach ($leads as $lead) {
            $this->assertSame(1, $lead->activities()->count());
        }
    }

    public function test_an_api_write_stores_the_channel_and_token(): void
    {
        $manager = User::factory()->officeManager()->create();
        $lead = Lead::factory()->recycle($manager->location)->create(['first_name' => 'Ada']);

        $this->api($manager)->patchJson('/api/v1/leads/'.$lead->id, [
            'first_name' => 'Grace',
        ])->assertOk();

        $row = $this->latest(AuditEvent::Updated, 'lead', $lead->id);
        $token = PersonalAccessToken::query()->where('tokenable_id', $manager->id)->first();

        $this->assertSame(AuditChannel::Api, $row->channel);
        $this->assertSame($token?->id, $row->token_id);
        $this->assertSame('test', $row->token_name);
    }

    public function test_direct_update_and_delete_throw(): void
    {
        $log = AuditLog::factory()->create();

        try {
            $log->update(['actor_name' => 'Changed']);
            $this->fail('An audit row was updated.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot be updated', $exception->getMessage());
        }

        try {
            $log->delete();
            $this->fail('An audit row was deleted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot be deleted', $exception->getMessage());
        }

        $this->assertNotNull($log->fresh());
    }

    private function latest(AuditEvent $event, ?string $type = null, ?int $id = null): AuditLog
    {
        $query = AuditLog::query()->where('event', $event);

        if ($type !== null) {
            $query->where('subject_type', $type);
        }

        if ($id !== null) {
            $query->where('subject_id', $id);
        }

        $row = $query->latest('id')->first();
        $this->assertInstanceOf(AuditLog::class, $row);

        return $row;
    }
}
