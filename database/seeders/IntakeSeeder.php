<?php

namespace Database\Seeders;

use App\Enums\LeadActivityType;
use App\Enums\SaleType;
use App\Enums\UserRole;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\RoutingPool;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class IntakeSeeder extends Seeder
{
    public const string DOWNTOWN_PUBLIC_ID = '11111111-1111-4111-8111-111111111111';

    public const string WESTSIDE_PUBLIC_ID = '22222222-2222-4222-8222-222222222222';

    public const string DOWNTOWN_SECRET = 'demo-downtown-intake-secret';

    public const string WESTSIDE_SECRET = 'demo-westside-intake-secret';

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $website = LeadSource::query()->where('slug', 'website')->firstOrFail();
        $newStatus = LeadStatus::query()->where('slug', 'new')->firstOrFail();
        $downtown = Location::query()->where('name', 'Downtown')->firstOrFail();
        $westside = Location::query()->where('name', 'Westside')->firstOrFail();

        $downtownEndpoint = $this->endpoint(
            $downtown,
            $website,
            self::DOWNTOWN_PUBLIC_ID,
            self::DOWNTOWN_SECRET,
        );
        $westsideEndpoint = $this->endpoint(
            $westside,
            $website,
            self::WESTSIDE_PUBLIC_ID,
            self::WESTSIDE_SECRET,
        );

        $downtownAgent = User::query()->where('email', 'demo@example.com')->firstOrFail();
        $westsideAgent = $this->activeAgents($westside)->firstOrFail();

        $this->receivedLead($downtownEndpoint, $newStatus, $downtownAgent, [
            'first_name' => 'Maya',
            'last_name' => 'Chen',
            'email' => 'maya.chen@example.com',
            'phone' => '305-555-0148',
            'external_id' => 'demo-downtown-1',
            'message' => 'Looking for a 3 bedroom near the office.',
        ]);
        $this->receivedLead($downtownEndpoint, $newStatus, $downtownAgent, [
            'first_name' => 'Luis',
            'last_name' => 'Ortega',
            'email' => 'luis.ortega@example.com',
            'phone' => '305-555-0192',
            'external_id' => 'demo-downtown-2',
            'message' => 'We want to sell before summer.',
        ]);
        $this->receivedLead($westsideEndpoint, $newStatus, $westsideAgent, [
            'first_name' => 'Priya',
            'last_name' => 'Shah',
            'email' => 'priya.shah@example.com',
            'phone' => '786-555-0164',
            'external_id' => 'demo-westside-1',
            'message' => 'Is the corner unit still available?',
        ]);

        $this->normalizeLeadKeys();
    }

    private function endpoint(Location $location, LeadSource $source, string $publicId, string $secret): IntakeEndpoint
    {
        $endpoint = IntakeEndpoint::factory()->withSecret($secret)->create([
            'location_id' => $location->id,
            'lead_source_id' => $source->id,
            'name' => 'Website form',
            'public_id' => $publicId,
        ]);

        $pool = RoutingPool::factory()->create([
            'intake_endpoint_id' => $endpoint->id,
            'assignment_cursor' => 1,
        ]);

        $agents = $this->activeAgents($location);
        $paused = $agents->last();

        if ($paused instanceof User) {
            $paused->forceFill(['routing_paused' => true])->save();
        }

        $pool->agents()->sync($agents->modelKeys());

        return $endpoint;
    }

    /**
     * @return Collection<int, User>
     */
    private function activeAgents(Location $location): Collection
    {
        return User::query()
            ->where('location_id', $location->id)
            ->where('role', UserRole::Agent)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array{first_name: string, last_name: string, email: string, phone: string, external_id: string, message: string}  $inquiry
     */
    private function receivedLead(IntakeEndpoint $endpoint, LeadStatus $status, User $agent, array $inquiry): void
    {
        $receivedAt = now();

        $lead = Lead::factory()->create([
            'first_name' => $inquiry['first_name'],
            'last_name' => $inquiry['last_name'],
            'email' => $inquiry['email'],
            'phone' => $inquiry['phone'],
            'type' => SaleType::Buyer,
            'lead_status_id' => $status->id,
            'lead_source_id' => $endpoint->lead_source_id,
            'location_id' => $endpoint->location_id,
            'external_id' => $inquiry['external_id'],
            'intake_endpoint_id' => $endpoint->id,
            'assigned_at' => $receivedAt,
            'notes' => null,
        ]);

        $lead->agents()->attach($agent->id);
        $agent->forceFill(['last_assigned_at' => $receivedAt])->save();

        LeadActivity::factory()->for($lead)->create([
            'user_id' => null,
            'type' => LeadActivityType::Note,
            'body' => "Inquiry received via Website\n\n{$inquiry['message']}",
            'happened_at' => $receivedAt,
        ]);
    }

    /**
     * Database seeding turns model events off, so the lead hook does not
     * fill the dedupe columns. Write them for every lead, including the
     * ones created before this seeder.
     */
    private function normalizeLeadKeys(): void
    {
        Lead::query()
            ->select(['id', 'email', 'phone'])
            ->orderBy('id')
            ->each(function (Lead $lead): void {
                DB::table('leads')->where('id', $lead->id)->update([
                    'email_normalized' => Lead::normalizeEmail($lead->email),
                    'phone_digits' => Lead::normalizePhone($lead->phone),
                ]);
            });
    }
}
