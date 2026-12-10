<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Nightly demo reset
    |--------------------------------------------------------------------------
    |
    | The 3:00 AM migrate:fresh --seed is scheduled only when this is true and
    | APP_ENV is staging. Destructive commands are prohibited when this is
    | false or the app is in production. Application code reads this through
    | config(), never env(), because Forge runs config:cache.
    |
    | filter_var() treats the string "false" as false. A (bool) cast would
    | treat that string as true and arm the reset on a server that set the
    | variable to false in the environment.
    |
    */

    'nightly_reset' => filter_var(env('DEMO_NIGHTLY_RESET', false), FILTER_VALIDATE_BOOLEAN),

];
