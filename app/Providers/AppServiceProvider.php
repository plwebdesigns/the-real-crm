<?php

namespace App\Providers;

use App\Http\Responses\EmailVerificationResponse;
use App\Http\Responses\LoginResponse;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadDocument;
use App\Support\ActionPlanEnroller;
use App\Support\PendingActionPlanEnrollments;
use App\Support\SaleDocumentChecklist;
use Filament\Auth\Http\Responses\Contracts\EmailVerificationResponse as EmailVerificationResponseContract;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Resources\Events\RecordCreated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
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
    }
}
