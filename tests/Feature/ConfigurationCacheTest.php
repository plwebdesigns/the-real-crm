<?php

namespace Tests\Feature;

use App\Support\Api\SanctumSecurityStrategy;
use Closure;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;
use UnitEnum;

class ConfigurationCacheTest extends TestCase
{
    public function test_config_cache_serializes_every_configuration_value(): void
    {
        $this->assertSame([], $this->nonSerializableConfigKeys(config()->all()));

        $cache = Process::path(base_path())
            ->timeout(180)
            ->run([PHP_BINARY, 'artisan', 'config:cache']);

        try {
            $this->assertTrue(
                $cache->successful(),
                $cache->errorOutput()."\n".$cache->output(),
            );

            $cached = require base_path('bootstrap/cache/config.php');

            $this->assertSame(SanctumSecurityStrategy::class, $cached['scramble']['security_strategy'][0]);
            $this->assertSame(
                ['auth', 'auth:*'],
                $cached['scramble']['security_strategy'][1]['middleware'],
            );
            $this->assertSame([], $this->nonSerializableConfigKeys($cached));
        } finally {
            Process::path(base_path())
                ->timeout(180)
                ->run([PHP_BINARY, 'artisan', 'config:clear']);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function nonSerializableConfigKeys(array $config, string $prefix = ''): array
    {
        $keys = [];

        foreach ($config as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                array_push($keys, ...$this->nonSerializableConfigKeys($value, $path));

                continue;
            }

            if ($value instanceof Closure || (is_object($value) && ! $value instanceof UnitEnum)) {
                $keys[] = $path;
            }
        }

        return $keys;
    }
}
