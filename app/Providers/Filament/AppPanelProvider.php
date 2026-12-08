<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AppAuthentication;
use App\Filament\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EditProfile;
use App\Filament\Widgets\AssignedLeadsTable;
use App\Filament\Widgets\LeadsStatsOverview;
use App\Filament\Widgets\MyTasksTable;
use App\Filament\Widgets\SalesStatsOverview;
use App\Http\Controllers\Auth\AcceptEmailVerificationController;
use App\Http\Controllers\LeadDocumentController;
use App\Http\Controllers\LeadEmailUnsubscribeController;
use App\Http\Controllers\LeadImportErrorReportController;
use App\Http\Controllers\LeadImportSampleController;
use App\Http\Controllers\MailgunInboundWebhookController;
use App\Http\Controllers\SaleDocumentController;
use App\Http\Controllers\StoreLeadImportController;
use App\Http\Middleware\EnsureMfaChallengePassed;
use App\Http\Middleware\EnsureMfaPolicySatisfied;
use App\Http\Middleware\EnsurePasswordIsSet;
use App\Models\User;
use App\Notifications\Mfa\EmailAuthenticationCode;
use App\Support\Audit\DemoPrivacy;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('')
            ->login(Login::class)
            ->multiFactorAuthentication(function (): array {
                if (DemoPrivacy::enabled()) {
                    return [];
                }

                $providers = [
                    AppAuthentication::make()
                        ->recoverable()
                        ->recoveryCodeCount(8)
                        ->codeWindow(1),
                ];

                if (config('security.mfa_email_codes')) {
                    $providers[] = EmailAuthentication::make()
                        ->codeNotification(EmailAuthenticationCode::class);
                }

                return $providers;
            }, isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureMfaPolicySatisfied::class)
            ->passwordReset()
            ->emailVerification()
            ->profile(EditProfile::class)
            ->databaseNotifications()
            ->routes(function (): void {
                Route::get('/email-verification/accept/{user}/{hash}', AcceptEmailVerificationController::class)
                    ->middleware(['signed', 'throttle:6,1'])
                    ->name('auth.email-verification.accept');

                Route::post('/webhooks/mailgun/inbound', MailgunInboundWebhookController::class)
                    ->middleware('throttle:mailgun-inbound')
                    ->name('webhooks.mailgun.inbound');

                Route::get('/email/unsubscribe/{lead}', LeadEmailUnsubscribeController::class)
                    ->middleware(['signed', 'throttle:6,1'])
                    ->name('leads.email.unsubscribe');
            })
            ->authenticatedRoutes(function (): void {
                Route::get('/sales/{sale}/documents/{document}', SaleDocumentController::class)
                    ->scopeBindings()
                    ->name('sales.documents.show');

                Route::get('/leads/{lead}/documents/{document}', LeadDocumentController::class)
                    ->scopeBindings()
                    ->name('leads.documents.show');

                Route::post('/lead-imports', StoreLeadImportController::class)
                    ->name('lead-imports.store');

                Route::get('/lead-imports/samples/{sample}', LeadImportSampleController::class)
                    ->where('sample', '[A-Za-z0-9\-]+\.csv')
                    ->name('lead-imports.samples');

                Route::get('/lead-imports/{leadImport}/errors', LeadImportErrorReportController::class)
                    ->whereNumber('leadImport')
                    ->name('lead-imports.errors');
            })
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): View => view('filament.favicon'),
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): View => view('filament.login-demo'),
            )
            ->brandName(fn (): ?string => config('app.company_name'))
            ->homeUrl(function (): string {
                $user = auth()->user();

                if ($user instanceof User) {
                    return Dashboard::landingUrlFor($user);
                }

                return Dashboard::getUrl();
            })
            ->sidebarCollapsibleOnDesktop()
            ->colors([
                'primary' => Color::Lime,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                SalesStatsOverview::class,
                LeadsStatsOverview::class,
                AssignedLeadsTable::class,
                MyTasksTable::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsurePasswordIsSet::class,
                EnsureMfaChallengePassed::class,
                EnsureMfaPolicySatisfied::class,
            ], isPersistent: true);
    }
}
