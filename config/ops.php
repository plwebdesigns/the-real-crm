<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Operations alerts
    |--------------------------------------------------------------------------
    |
    | alert_email receives a direct (not queued) copy of a failed-job alert.
    | Leave it empty to keep the alert in the app only.
    |
    | forge_heartbeat_url is optional. When it is set, the scheduler pings it
    | after app:heartbeat. Forge then emails if cron stops.
    |
    */

    'alert_email' => env('OPS_ALERT_EMAIL'),

    'forge_heartbeat_url' => env('FORGE_HEARTBEAT_URL'),

];
