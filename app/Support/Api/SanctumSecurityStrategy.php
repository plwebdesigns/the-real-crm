<?php

namespace App\Support\Api;

use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\SecurityScheme;

/**
 * Sanctum bearer auth for the generated OpenAPI document.
 *
 * The scheme is created here, when the strategy is resolved, because
 * HttpSecurityScheme cannot be stored in a config file that config:cache
 * exports with var_export.
 */
final class SanctumSecurityStrategy extends MiddlewareAuthSecurityStrategy
{
    /**
     * @param  list<string>  $middleware
     */
    public function __construct(array $middleware = ['auth', 'auth:*'])
    {
        parent::__construct(
            middleware: $middleware,
            scheme: SecurityScheme::http('bearer', 'Sanctum personal access token'),
        );
    }
}
