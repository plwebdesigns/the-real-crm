<?php

namespace App\Providers;

use App\Http\Responses\EmailVerificationResponse;
use App\Http\Responses\LoginResponse;
use App\Models\LeadDocument;
use App\Support\SaleDocumentChecklist;
use Filament\Auth\Http\Responses\Contracts\EmailVerificationResponse as EmailVerificationResponseContract;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(SaleDocumentChecklist::class);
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
    }
}
