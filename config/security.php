<?php

return [

    /*
    |--------------------------------------------------------------------------
    | MFA enforcement
    |--------------------------------------------------------------------------
    |
    | "on" sends super admins, brokers, and office managers to MFA setup, and
    | agents when their office requires it. "off" stops forcing setup. People
    | who already turned MFA on are still challenged at login. The public demo
    | sets this to off so the advertised one-step logins keep working.
    |
    */

    'mfa_enforcement' => env('MFA_ENFORCEMENT', 'on') !== 'off',

    /*
    |--------------------------------------------------------------------------
    | Demo mode
    |--------------------------------------------------------------------------
    |
    | The public demo sets MFA_DEMO_MODE=true. Enforcement is forced off, and
    | nobody can enroll, remember a device, or turn on email codes, so a
    | visitor cannot lock a shared demo account. An APP_ENV of production or
    | prod, in any capitalization, ignores this flag and logs a warning.
    | The check reads the application environment, so it still applies after
    | config:cache. The application still boots.
    |
    */

    'demo_mode' => filter_var(env('MFA_DEMO_MODE', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Email authentication codes
    |--------------------------------------------------------------------------
    |
    | Filament can email a one-time code. Production mail is not confirmed yet
    | (the default mailer is "log"), so this stays off until a real mailer is
    | in place. Codes are sent synchronously when the flag is on.
    |
    */

    'mfa_email_codes' => filter_var(env('MFA_EMAIL_CODES', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Roles that must enroll
    |--------------------------------------------------------------------------
    |
    | Agents are optional unless their office sets require_mfa_for_all.
    | Brokers and super admins with no office follow this list only.
    |
    */

    'mfa_required_roles' => [
        'super_admin',
        'broker',
        'office_manager',
    ],

    'remember_device_days' => 30,

    'step_up_minutes' => 15,

];
