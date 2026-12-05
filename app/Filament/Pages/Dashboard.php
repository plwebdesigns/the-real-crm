<?php

namespace App\Filament\Pages;

use App\Models\User;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected static bool $isDiscovered = false;

    /**
     * Where this user lands after signing in, and where `/` sends them.
     */
    public static function landingUrlFor(User $user): string
    {
        if ($user->seesAllOffices()) {
            return Analytics::getUrl();
        }

        return static::getUrl();
    }

    public static function shouldRegisterNavigation(): bool
    {
        $user = auth()->user();

        return ! ($user instanceof User && $user->seesAllOffices());
    }

    public function mount(): void
    {
        $user = auth()->user();

        if ($user instanceof User && $user->seesAllOffices()) {
            $this->redirect(static::landingUrlFor($user));
        }
    }
}
