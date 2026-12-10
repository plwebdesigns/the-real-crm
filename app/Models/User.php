<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\RememberedDevices;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\Email\Concerns\InteractsWithEmailAuthentication;
use Filament\Auth\MultiFactor\Email\Contracts\HasEmailAuthentication;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'role', 'location_id', 'receives_task_reminder_emails', 'routing_paused'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasEmailAuthentication, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, InteractsWithEmailAuthentication, Notifiable;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'agent',
        'receives_task_reminder_emails' => false,
        'routing_paused' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_set_at' => 'datetime',
            'role' => UserRole::class,
            'deactivated_at' => 'datetime',
            'receives_task_reminder_emails' => 'boolean',
            'routing_paused' => 'boolean',
            'last_assigned_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->isDirty('password')) {
                $user->password_set_at = now();
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('password')) {
                app(RememberedDevices::class)->forgetAll($user, 'password_changed');
            }
        });
    }

    public function hasEnabledMfa(): bool
    {
        if (DemoPrivacy::enabled()) {
            return false;
        }

        if (filled($this->getAppAuthenticationSecret())) {
            return true;
        }

        return (bool) config('security.mfa_email_codes') && $this->hasEmailAuthentication();
    }

    public function hasSetPassword(): bool
    {
        return $this->password_set_at !== null;
    }

    /**
     * Build the signed link that confirms this email address.
     */
    public function emailVerificationUrl(): string
    {
        return URL::temporarySignedRoute(
            Filament::getDefaultPanel()->generateRouteName('auth.email-verification.accept'),
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            [
                'user' => $this->getKey(),
                'hash' => sha1($this->getEmailForVerification()),
            ],
        );
    }

    /**
     * Send Filament's signed verification link after the surrounding transaction commits.
     */
    public function sendEmailVerificationNotification(): void
    {
        $notification = app(VerifyEmail::class);
        $notification->url = $this->emailVerificationUrl();

        $this->notify($notification->afterCommit());
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return ! $this->isDeactivated();
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function deactivate(): void
    {
        if ($this->isDeactivated()) {
            return;
        }

        $this->tokens()->get()->each->delete();
        app(RememberedDevices::class)->forgetAll($this, 'deactivated');

        $this->forceFill([
            'deactivated_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();

        DB::table('sessions')->where('user_id', $this->getKey())->delete();
    }

    public function reactivate(): void
    {
        if (! $this->isDeactivated()) {
            return;
        }

        $this->forceFill([
            'deactivated_at' => null,
        ])->save();
    }

    public function isAgent(): bool
    {
        return $this->role === UserRole::Agent;
    }

    public function isOfficeManager(): bool
    {
        return $this->role === UserRole::OfficeManager;
    }

    public function isBroker(): bool
    {
        return $this->role === UserRole::Broker;
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SuperAdmin;
    }

    /**
     * Office manager, broker, or super admin. Replaces the old `is_admin` flag.
     * Brokers administer the firm the way a super admin does.
     */
    public function canAdminister(): bool
    {
        return $this->role instanceof UserRole && $this->role->canAdminister();
    }

    /**
     * Broker or super admin. Firm-wide lists and the edits a super admin can make.
     */
    public function seesAllOffices(): bool
    {
        return $this->role instanceof UserRole && $this->role->seesAllOffices();
    }

    /**
     * Agents in an office that limited the shared pipeline. Office managers,
     * brokers, and super admins always see the whole office or firm.
     */
    public function seesOnlyAssignedLeads(): bool
    {
        if (! $this->isAgent()) {
            return false;
        }

        return (bool) $this->location?->agents_see_own_leads_only;
    }

    public function isReadOnly(): bool
    {
        return $this->role instanceof UserRole && $this->role->isReadOnly();
    }

    public function requiresLocation(): bool
    {
        return ! $this->role instanceof UserRole || $this->role->requiresLocation();
    }

    public function canViewAnalytics(): bool
    {
        return $this->canAdminister() || $this->isBroker();
    }

    public function canViewFirmLookups(): bool
    {
        return $this->isOfficeManager() || $this->isBroker() || $this->isSuperAdmin();
    }

    public function canAccessLocation(?int $locationId): bool
    {
        if ($this->seesAllOffices()) {
            return true;
        }

        return $this->location_id !== null
            && $locationId !== null
            && $this->location_id === $locationId;
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsToMany<Sale, $this, SaleUser>
     */
    public function sales(): BelongsToMany
    {
        return $this->belongsToMany(Sale::class)
            ->using(SaleUser::class)
            ->withPivot(['commission_percent', 'net_commission'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Lead, $this>
     */
    public function leads(): BelongsToMany
    {
        return $this->belongsToMany(Lead::class)
            ->using(LeadUser::class)
            ->withTimestamps();
    }

    /**
     * @return HasMany<LeadActivity, $this>
     */
    public function leadActivities(): HasMany
    {
        return $this->hasMany(LeadActivity::class);
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * @return HasMany<MfaRememberedDevice, $this>
     */
    public function rememberedDevices(): HasMany
    {
        return $this->hasMany(MfaRememberedDevice::class);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllOffices()) {
            return $query;
        }

        return $query->where('location_id', $user->location_id);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    #[Scope]
    protected function atLocation(Builder $query, ?int $locationId): Builder
    {
        if ($locationId === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where('location_id', $locationId);
    }

    /**
     * People who can be put on a lead or a sale for an office: that office's
     * users, plus brokers. Brokers have no office of their own. Super admins
     * are left out because they do not take leads.
     *
     * A null office means "any office", which is the firm-wide picker before
     * an office is chosen.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    #[Scope]
    protected function assignableForOffice(Builder $query, ?int $locationId): Builder
    {
        return $query->where(function (Builder $query) use ($locationId): void {
            $query->where($query->qualifyColumn('role'), UserRole::Broker);

            if ($locationId === null) {
                $query->orWhereNotNull($query->qualifyColumn('location_id'));

                return;
            }

            $query->orWhere($query->qualifyColumn('location_id'), $locationId);
        })->whereNull($query->qualifyColumn('deactivated_at'));
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    #[Scope]
    protected function inLocation(Builder $query, ?int $locationId): Builder
    {
        if ($locationId === null) {
            return $query;
        }

        return $query->where($query->qualifyColumn('location_id'), $locationId);
    }
}
