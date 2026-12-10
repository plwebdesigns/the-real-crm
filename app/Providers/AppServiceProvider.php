<?php

namespace App\Providers;

use App\Http\Responses\EmailVerificationResponse;
use App\Http\Responses\LoginResponse;
use App\Listeners\AuditAuthEvents;
use App\Models\ActionPlan;
use App\Models\ActionPlanStep;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Models\LeadUser;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\MilestoneTemplateStep;
use App\Models\PersonalAccessToken;
use App\Models\Sale;
use App\Models\SaleUser;
use App\Models\SavedList;
use App\Models\User;
use App\Observers\AuditObserver;
use App\Support\ActionPlanEnroller;
use App\Support\Audit\AuditContext;
use App\Support\Audit\DemoPrivacy;
use App\Models\SystemHeartbeat;
use App\Support\ActionPlanEnroller;
use App\Support\Ops\DestructiveCommandGuard;
use App\Support\Ops\FailedJobAlerter;
use App\Support\Ops\HeartbeatRecorder;
use App\Support\PendingActionPlanEnrollments;
use App\Support\SaleDocumentChecklist;
use Filament\Auth\Http\Responses\Contracts\EmailVerificationResponse as EmailVerificationResponseContract;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Resources\Events\RecordCreated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AuditContext::class);
        $this->app->scoped(SaleDocumentChecklist::class);
        $this->app->scoped(PendingActionPlanEnrollments::class);
        $this->app->bind(EmailVerificationResponseContract::class, EmailVerificationResponse::class);
        $this->app->bind(LoginResponseContract::class, LoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DestructiveCommandGuard::apply();

        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            app(HeartbeatRecorder::class)->recordScheduledTask($event->task->command, SystemHeartbeat::StatusOk);
        });

        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            app(HeartbeatRecorder::class)->recordScheduledTask($event->task->command, SystemHeartbeat::StatusFailed);
        });

        Event::listen(Looping::class, function (): void {
            app(HeartbeatRecorder::class)->record(SystemHeartbeat::QueueWorker);
        });

        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            $name = $event->job->resolveName();

            app(HeartbeatRecorder::class)->record(SystemHeartbeat::QueueJob, meta: [
                'job' => class_basename(is_string($name) && $name !== '' ? $name : 'job'),
            ]);
        });

        Event::listen(MessageSent::class, function (MessageSent $event): void {
            $mailer = $event->data['mailer'] ?? null;

            app(HeartbeatRecorder::class)->record(SystemHeartbeat::MailSent, meta: [
                'mailer' => is_string($mailer) ? $mailer : null,
            ]);
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            try {
                app(FailedJobAlerter::class)->alert($event);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Event::subscribe(AuditAuthEvents::class);

        // Logs a warning and does nothing else when production has MFA_DEMO_MODE set.
        DemoPrivacy::enabled();

        $this->registerAuditObservers();

        config([
            // Lead and sale documents are the only Livewire uploads, and they share one allowlist.
            'livewire.temporary_file_upload.rules' => LeadDocument::temporaryUploadRules(),
        ]);

        Event::listen(RecordCreated::class, function (Model $record): void {
            if (! $record instanceof Lead) {
                return;
            }

            $lead = $record->fresh();

            if ($lead instanceof Lead) {
                app(ActionPlanEnroller::class)->flushNewLead($lead);
            }
        });

        RateLimiter::for('intake', function (Request $request): Limit {
            $endpoint = $request->route('endpoint');
            $key = $endpoint instanceof IntakeEndpoint ? $endpoint->public_id : 'unknown';

            return Limit::perMinute(60)->by($key.'|'.$request->ip());
        });

        RateLimiter::for('mailgun-inbound', function (Request $request): Limit {
            return Limit::perMinute(120)->by('mailgun-inbound|'.$request->ip());
        });

        RateLimiter::for('api-v1', function (Request $request): Limit {
            $token = $request->user()?->currentAccessToken();
            $key = $token instanceof PersonalAccessToken
                ? 'token|'.$token->getKey()
                : 'ip|'.$request->ip();

            return Limit::perMinute(max(1, (int) config('api.v1_per_minute')))->by($key);
        });
    }

    private function registerAuditObservers(): void
    {
        foreach ([
            Lead::class,
            Sale::class,
            SaleUser::class,
            LeadUser::class,
            User::class,
            Location::class,
            ActionPlan::class,
            ActionPlanStep::class,
            MilestoneTemplate::class,
            MilestoneTemplateStep::class,
            SavedList::class,
            IntakeEndpoint::class,
            PersonalAccessToken::class,
        ] as $model) {
            $model::observe(AuditObserver::class);
        }
    }
}
