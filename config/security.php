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
