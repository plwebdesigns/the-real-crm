<?php

namespace Tests\Feature;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Enums\TaskType;
use App\Filament\Resources\Leads\LeadEmailAction;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\RelationManagers\ActivitiesRelationManager;
use App\Mail\LeadMessage;
use App\Models\ActionPlan;
use App\Models\ActionPlanEnrollment;
use App\Models\ActionPlanStep;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use App\Support\EmailTaskCompletion;
use App\Support\LeadEmailMerge;
use App\Support\SendLeadEmail;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class SendLeadEmailTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_send_dialog_shows_a_button_for_each_merge_field(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();

        $component = Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->mountTableAction('sendEmail', $lead);

        foreach (LeadEmailMerge::fields() as $token => $label) {
            $component->assertMountedActionModalSee($label);
            $component->assertMountedActionModalSee('data-merge-field="'.$token.'"', escape: false);
        }
    }

    public function test_each_merge_field_is_replaced_from_the_same_list(): void
    {
        $lead = Lead::factory()->make([
            'first_name' => 'Grace',
            'location' => 'Coral Gables',
        ]);
        $agent = User::factory()->make([
            'name' => 'Ada Agent',
        ]);

        $template = implode(' ', array_keys(LeadEmailMerge::fields()));
        $result = (new LeadEmailMerge)->apply($template, $lead, $agent);

        foreach (array_keys(LeadEmailMerge::fields()) as $token) {
            $this->assertStringNotContainsString($token, $result);
        }

        $this->assertStringContainsString('Grace', $result);
        $this->assertStringContainsString('Ada Agent', $result);
        $this->assertStringContainsString('Coral Gables', $result);
    }

    public function test_agent_queues_an_email_and_logs_an_outgoing_activity(): void
    {
        Mail::fake();

        $location = Location::factory()->create([
            'address' => "100 Main St\nMiami, FL 33101",
        ]);
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Grace',
            'email' => 'grace@example.com',
            'location' => 'Coral Gables',
        ]);
        $lead->agents()->attach($agent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('sendEmail', $lead, data: [
                'subject' => 'Hello {first_name}',
                'body' => "Hi {first_name},\nThis is {agent_name} about {property_location}.",
            ])
            ->assertHasNoTableActionErrors();

        $lead->refresh();
        $activity = $lead->activities()->first();

        $this->assertNotNull($activity);
        $this->assertSame($agent->id, $activity->user_id);
        $this->assertSame(LeadActivityType::Email, $activity->type);
        $this->assertSame(LeadActivityDirection::Out, $activity->direction);
        $this->assertSame('Hello Grace', $activity->meta['subject']);
        $this->assertSame('queued', $activity->meta['status']);
        $this->assertSame("Hi Grace,\nThis is Ada Agent about Coral Gables.", $activity->body);
        $this->assertIsString($lead->reply_token);
        $this->assertSame(32, strlen($lead->reply_token));

        Mail::assertQueued(LeadMessage::class, function (LeadMessage $mail) use ($lead, $agent, $activity): bool {
            $envelope = $mail->envelope();

            return $mail->hasTo('grace@example.com')
                && $mail->emailSubject === 'Hello Grace'
                && $mail->messageId === $activity->meta['message_id']
                && $mail->replyToAddress === 'lead-'.$lead->reply_token.'@inbound.test'
                && $envelope->from->address === config('mail.from.address')
                && $envelope->from->name === $agent->name
                && $envelope->replyTo[0]->address === $mail->replyToAddress;
        });
    }

    public function test_rendered_email_escapes_the_body_and_includes_the_footer(): void
    {
        $this->travelTo('2026-12-05 12:00:00');

        $location = Location::factory()->create([
            'name' => 'Downtown',
            'address' => '100 Main St, Miami, FL',
        ]);
        $agent = User::factory()->for($location)->create(['name' => 'Ada Agent']);
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => "<script>alert('xss')</script>",
            'email' => 'grace@example.com',
            'location' => 'Coral Gables',
        ]);
        $lead->ensureReplyToken();

        $mail = new LeadMessage(
            lead: $lead,
            sender: $agent,
            emailSubject: 'Hello',
            emailBody: "Hi <script>alert('xss')</script>",
            messageId: 'message-1@example.com',
            replyToAddress: $lead->replyToAddress(),
        );

        $html = $mail->render();
        $symfony = new Email;
        foreach ($mail->envelope()->using as $callback) {
            $callback($symfony);
        }

        $this->assertStringContainsString('alert', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $text = view('mail.lead-message-text', [
            'lead' => $lead,
            'emailBody' => $mail->emailBody,
            'emailSubject' => $mail->emailSubject,
        ])->render();

        $this->assertStringContainsString('100 Main St, Miami, FL', $html);
        $this->assertStringContainsString('Downtown', $html);
        $this->assertStringContainsString($lead->unsubscribeUrl(), $html);
        $this->assertStringContainsString('100 Main St, Miami, FL', $text);
        $this->assertSame('<message-1@example.com>', $symfony->getHeaders()->get('Message-ID')?->getBodyAsString());

        $this->get($lead->unsubscribeUrl())
            ->assertOk()
            ->assertSee('You are unsubscribed');

        $this->assertSame('2026-12-05 12:00:00', $lead->fresh()->email_opt_out_at?->toDateTimeString());
    }

    public function test_send_requires_a_subject_and_a_message(): void
    {
        Mail::fake();

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('sendEmail', $lead, data: [
                'subject' => null,
                'body' => null,
            ])
            ->assertHasTableActionErrors([
                'subject' => 'required',
                'body' => 'required',
            ]);

        Mail::assertNothingQueued();
        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_opted_out_lead_cannot_be_emailed_and_the_dialog_says_why(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-05 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->forceFill(['email_opt_out_at' => now()])->saveQuietly();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->mountTableAction('sendEmail', $lead)
            ->assertMountedActionModalSee('This lead unsubscribed from email on Dec 5, 2026.');

        try {
            app(SendLeadEmail::class)->send($lead, $agent, 'Hello', 'Body');
            $this->fail('An opted-out lead was emailed.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'This lead unsubscribed from email on Dec 5, 2026.',
                $exception->errors()['subject'][0],
            );
        }

        Mail::assertNothingQueued();
        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_lead_without_an_email_address_cannot_be_emailed(): void
    {
        Mail::fake();

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create(['email' => null]);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->mountTableAction('sendEmail', $lead)
            ->assertMountedActionModalSee('This lead has no email address.');

        Mail::assertNothingQueued();
    }

    public function test_missing_inbound_domain_warns_and_still_sends_to_the_agent(): void
    {
        Mail::fake();
        config(['services.mailgun.inbound_domain' => null]);

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create([
            'email' => 'ada.agent@example.com',
        ]);
        $lead = Lead::factory()->recycle($location)->create([
            'email' => 'grace@example.com',
        ]);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->mountTableAction('sendEmail', $lead)
            ->assertMountedActionModalSee("Inbound email isn't configured, so replies won't be logged.")
            ->fillForm([
                'subject' => 'Hello',
                'body' => 'Still sending.',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Email queued.');

        $lead->refresh();
        $activity = $lead->activities()->first();

        $this->assertNotNull($activity);
        $this->assertNull($lead->reply_token);
        $this->assertSame('queued', $activity->meta['status']);
        $this->assertSame('Still sending.', $activity->body);

        Mail::assertQueued(LeadMessage::class, function (LeadMessage $mail) use ($agent): bool {
            return $mail->hasTo('grace@example.com')
                && $mail->replyToAddress === 'ada.agent@example.com'
                && $mail->envelope()->replyTo[0]->address === $agent->email
                && $mail->usesMailer('log') === false;
        });
    }

    public function test_local_environment_logs_the_email_instead_of_delivering_it(): void
    {
        Mail::fake();
        $this->app['env'] = 'local';
        config([
            'mail.default' => 'mailgun',
            'services.mailgun.inbound_domain' => 'inbound.test',
        ]);

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Grace',
            'email' => 'grace@example.com',
        ]);

        $this->actingAs($agent);

        $activity = app(SendLeadEmail::class)->send(
            $lead,
            $agent,
            'Hello {first_name}',
            'Logged locally.',
        );

        $this->assertSame(LeadActivityDirection::Out, $activity->direction);
        $this->assertSame('logged', $activity->meta['status']);
        $this->assertSame('Logged locally.', $activity->body);
        $this->assertSame(
            'Email logged. Nothing was delivered.',
            LeadEmailAction::make()->getSuccessNotificationTitle(),
        );

        Mail::assertQueued(LeadMessage::class, function (LeadMessage $mail): bool {
            return $mail->hasTo('grace@example.com')
                && $mail->usesMailer('log')
                && $mail->emailSubject === 'Hello Grace';
        });
    }

    public function test_broker_can_email_a_lead_in_any_office(): void
    {
        Mail::fake();

        $broker = User::factory()->broker()->create(['name' => 'Blair Broker']);
        $lead = Lead::factory()->create([
            'first_name' => 'Grace',
            'email' => 'grace@example.com',
        ]);

        Livewire::actingAs($broker)
            ->test(ListLeads::class)
            ->callTableAction('sendEmail', $lead, data: [
                'subject' => 'Hello {first_name}',
                'body' => 'From {agent_name}',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('From Blair Broker', $lead->activities()->first()?->body);

        Mail::assertQueued(LeadMessage::class, function (LeadMessage $mail): bool {
            return $mail->hasTo('grace@example.com')
                && $mail->envelope()->from->name === 'Blair Broker';
        });
    }

    public function test_agent_cannot_email_a_lead_outside_their_office(): void
    {
        Mail::fake();

        $agent = User::factory()->create();
        $lead = Lead::factory()->create();

        $this->assertFalse($agent->can('sendEmail', $lead));

        $this->expectException(ActionNotResolvableException::class);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertTableActionHidden('sendEmail', $lead);
    }

    public function test_agent_cannot_email_a_teammates_lead_when_the_office_limits_leads(): void
    {
        Mail::fake();

        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $theirs = Lead::factory()->recycle($location)->create();
        $theirs->agents()->attach($teammate);

        $this->assertFalse($agent->can('sendEmail', $theirs));

        $this->expectException(ActionNotResolvableException::class);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertTableActionHidden('sendEmail', $theirs);
    }

    public function test_trashed_lead_cannot_be_emailed(): void
    {
        Mail::fake();

        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->delete();

        Livewire::actingAs($manager)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionHidden('sendEmail');

        $this->assertSame(
            'Trashed leads cannot be emailed.',
            app(SendLeadEmail::class)->refusalReason($lead),
        );

        try {
            app(SendLeadEmail::class)->send($lead, $manager, 'Hello', 'Body');
            $this->fail('A trashed lead was emailed.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        Mail::assertNothingQueued();
        $this->assertNotNull($lead->fresh()->deleted_at);
    }

    public function test_checking_an_action_plan_email_task_completes_it_without_a_second_activity(): void
    {
        Mail::fake();

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create(['first_name' => 'Grace']);
        $lead->agents()->attach($agent);
        $emailTask = $this->planTask($lead, $agent, TaskType::Email);
        $callTask = $this->planTask($lead, $agent, TaskType::Call);
        $manual = Task::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => TaskType::Email,
            'notes' => 'Manual email',
        ]);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->mountTableAction('sendEmail', $lead)
            ->assertMountedActionModalSee('New buyer')
            ->fillForm([
                'subject' => 'Hello {first_name}',
                'body' => 'The planned note.',
                'complete_task_ids' => [$emailTask->id],
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertNotNull($emailTask->fresh()->completed_at);
        $this->assertNull($callTask->fresh()->completed_at);
        $this->assertNull($manual->fresh()->completed_at);
        $this->assertSame(1, $lead->activities()->count());
        $this->assertSame(LeadActivityDirection::Out, $lead->activities()->first()?->direction);

        app(EmailTaskCompletion::class)->complete($lead, $agent, [$callTask->id, $manual->id]);

        $this->assertNull($callTask->fresh()->completed_at);
        $this->assertNull($manual->fresh()->completed_at);
    }

    public function test_sending_without_checking_a_task_leaves_the_plan_task_open(): void
    {
        Mail::fake();

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);
        $emailTask = $this->planTask($lead, $agent, TaskType::Email);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('sendEmail', $lead, data: [
                'subject' => 'Hello',
                'body' => 'A different note.',
                'complete_task_ids' => [],
            ])
            ->assertHasNoTableActionErrors();

        $this->assertNull($emailTask->fresh()->completed_at);
        $this->assertSame(1, LeadActivity::query()->count());
    }

    public function test_outgoing_email_shows_on_the_activity_timeline(): void
    {
        Mail::fake();

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create(['first_name' => 'Grace']);
        $lead->agents()->attach($agent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('sendEmail', $lead, data: [
                'subject' => 'Hello {first_name}',
                'body' => 'Just checking in.',
            ]);

        Livewire::actingAs($agent)
            ->test(ActivitiesRelationManager::class, [
                'ownerRecord' => $lead,
                'pageClass' => EditLead::class,
            ])
            ->assertSee('Out')
            ->assertSee('Hello Grace')
            ->assertSee('Just checking in.');
    }

    private function planTask(Lead $lead, User $agent, TaskType $type): Task
    {
        $plan = ActionPlan::factory()->create([
            'location_id' => $lead->location_id,
            'name' => 'New buyer',
        ]);
        $step = ActionPlanStep::factory()->create([
            'action_plan_id' => $plan->id,
            'task_type' => $type,
            'note_template' => 'Follow up with {first_name}',
        ]);
        $enrollment = ActionPlanEnrollment::factory()->create([
            'lead_id' => $lead->id,
            'action_plan_id' => $plan->id,
        ]);

        return Task::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => $type,
            'action_plan_enrollment_id' => $enrollment->id,
            'action_plan_step_id' => $step->id,
            'due_at' => '2026-12-06 15:00:00',
            'notes' => 'Send the intro',
        ]);
    }
}
