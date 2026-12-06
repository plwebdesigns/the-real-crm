<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API v1 rate limit
    |--------------------------------------------------------------------------
    |
    | Requests per minute for /api/v1, keyed by the Sanctum token. Requests
    | that somehow have no token fall back to the client IP. Intake keeps
    | its own limiter and is not counted here.
    |
    */

    'v1_per_minute' => (int) env('API_V1_PER_MINUTE', 120),

];
