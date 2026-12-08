<?php

namespace Tests\Feature\Ops;

use App\Models\User;
use App\Support\Ops\DestructiveCommandGuard;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class DestructiveCommandGuardTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        config(['demo.nightly_reset' => true]);
        DestructiveCommandGuard::apply();

        parent::tearDown();
    }

    public function test_the_existing_schedules_stay_registered(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn (Event $event): string => (string) $event->command);

        $this->assertTrue($commands->contains(fn (string $command): bool => str_contains($command, 'tasks:send-due-reminders')));
        $this->assertTrue($commands->contains(fn (string $command): bool => str_contains($command, 'model:prune')));
        $this->assertTrue($commands->contains(fn (string $command): bool => str_contains($command, 'app:heartbeat')));
        $this->assertTrue($commands->contains(fn (string $command): bool => str_contains($command, 'migrate:fresh')));
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function resetGuardMatrix(): array
    {
        return [
            'production flag off' => ['production', false, true],
            'production flag on' => ['production', true, true],
            'staging flag off' => ['staging', false, true],
            'staging flag on' => ['staging', true, false],
            'local flag off' => ['local', false, true],
            'local flag on' => ['local', true, false],
        ];
    }

    #[DataProvider('resetGuardMatrix')]
    public function test_destructive_commands_follow_the_reset_flag(string $environment, bool $nightlyReset, bool $prohibited): void
    {
        $user = User::factory()->create();
        $this->app['env'] = $environment;
        config(['demo.nightly_reset' => $nightlyReset]);
        DestructiveCommandGuard::apply();

        foreach (['migrate:fresh', 'db:wipe', 'migrate:rollback', 'migrate:refresh', 'migrate:reset'] as $command) {
            $this->assertSame($prohibited, $this->commandIsProhibited($command), $command);

            if (! $prohibited) {
                continue;
            }

            $this->artisan($command, ['--force' => true])
                ->assertFailed()
                ->expectsOutputToContain('This command is prohibited from running in this environment.');
        }

        if (! $prohibited) {
            $this->artisan('migrate:rollback', ['--pretend' => true, '--force' => true])->assertSuccessful();
        }

        $this->assertModelExists($user);
    }

    public function test_production_schedule_never_lists_migrate_fresh(): void
    {
        config(['demo.nightly_reset' => true]);

        $this->artisan('schedule:list', ['--environment' => 'production'])
            ->expectsOutputToContain('app:heartbeat')
            ->expectsOutputToContain('tasks:send-due-reminders')
            ->expectsOutputToContain('model:prune')
            ->doesntExpectOutputToContain('migrate:fresh');

        $reset = $this->resetEvent();
        $this->assertSame(['staging'], $reset->environments);
        $this->assertFalse($reset->runsInEnvironment('production'));
        $this->assertTrue($reset->runsInEnvironment('staging'));
    }

    public function test_the_reset_runs_only_on_staging_when_the_flag_is_on(): void
    {
        $this->travelTo(Carbon::parse('2026-06-15 03:00:00', 'America/New_York'));
        $reset = $this->resetEvent();

        $this->app['env'] = 'staging';
        config(['demo.nightly_reset' => true]);
        $this->assertTrue($reset->isDue($this->app));
        $this->assertTrue($reset->filtersPass($this->app));

        config(['demo.nightly_reset' => false]);
        $this->assertTrue($reset->isDue($this->app));
        $this->assertFalse($reset->filtersPass($this->app));

        $this->app['env'] = 'production';
        config(['demo.nightly_reset' => true]);
        $this->assertFalse($reset->isDue($this->app));
    }

    public function test_a_production_server_env_stays_prohibited_when_artisan_env_is_overridden(): void
    {
        $previousGetenv = getenv('APP_ENV');
        $previousServer = $_SERVER['APP_ENV'] ?? null;
        $previousEnv = $_ENV['APP_ENV'] ?? null;

        try {
            $this->app['env'] = 'staging';
            config([
                'app.env' => 'staging',
                'demo.nightly_reset' => true,
            ]);
            putenv('APP_ENV=Production');
            $_SERVER['APP_ENV'] = 'Production';
            $_ENV['APP_ENV'] = 'Production';

            $this->assertTrue(DestructiveCommandGuard::prohibited());
            DestructiveCommandGuard::apply();
            $this->assertTrue($this->commandIsProhibited('migrate:fresh'));
        } finally {
            $this->restoreAppEnv($previousGetenv, $previousServer, $previousEnv);
            $this->app['env'] = 'testing';
            config(['app.env' => 'testing', 'demo.nightly_reset' => true]);
            DestructiveCommandGuard::apply();
        }
    }

    public function test_cached_config_keeps_a_string_false_from_arming_the_reset(): void
    {
        $cache = $this->artisanProcess([
            'APP_ENV' => 'staging',
            'DEMO_NIGHTLY_RESET' => 'false',
        ], 'config:cache');

        try {
            $this->assertTrue($cache->successful(), $cache->errorOutput()."\n".$cache->output());

            /** @var array<string, mixed> $cached */
            $cached = require base_path('bootstrap/cache/config.php');

            $this->assertFalse($cached['demo']['nightly_reset']);

            $fresh = $this->artisanProcess([
                'APP_ENV' => 'staging',
                'DEMO_NIGHTLY_RESET' => 'true',
            ], 'migrate:fresh', '--force');

            $combined = $fresh->output().$fresh->errorOutput();
            $this->assertFalse($fresh->successful(), $combined);
            $this->assertStringContainsString(
                'This command is prohibited from running in this environment.',
                $combined,
            );
        } finally {
            $this->artisanProcess([], 'config:clear');

            $cachedConfig = base_path('bootstrap/cache/config.php');

            if (is_file($cachedConfig)) {
                unlink($cachedConfig);
            }
        }
    }

    private function restoreAppEnv(mixed $getenv, mixed $server, mixed $env): void
    {
        $value = is_string($getenv) && $getenv !== '' ? $getenv : 'testing';
        putenv('APP_ENV='.$value);

        if (is_string($server)) {
            $_SERVER['APP_ENV'] = $server;
        } else {
            $_SERVER['APP_ENV'] = $value;
        }

        if (is_string($env)) {
            $_ENV['APP_ENV'] = $env;
        } else {
            $_ENV['APP_ENV'] = $value;
        }
    }

    private function resetEvent(): Event
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'migrate:fresh'));

        $this->assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function commandIsProhibited(string $command): bool
    {
        $class = match ($command) {
            'migrate:fresh' => FreshCommand::class,
            'db:wipe' => WipeCommand::class,
            'migrate:rollback' => RollbackCommand::class,
            'migrate:refresh' => RefreshCommand::class,
            'migrate:reset' => ResetCommand::class,
        };

        $method = new ReflectionMethod($class, 'isProhibited');

        return $method->invoke($this->app->make($class), true);
    }

    /**
     * @param  array<string, string>  $environment
     */
    private function artisanProcess(array $environment, string ...$arguments): ProcessResult
    {
        $inherited = getenv();

        return Process::path(base_path())
            ->timeout(180)
            ->env(array_merge(is_array($inherited) ? $inherited : [], $environment))
            ->run([PHP_BINARY, 'artisan', ...$arguments]);
    }
}
