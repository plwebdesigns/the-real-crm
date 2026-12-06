<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class MysqlIdentifierLengthTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const int MysqlIdentifierLimit = 64;

    public function test_every_migration_identifier_fits_in_mysql(): void
    {
        $live = $this->liveSchemaIdentifiers();
        $compiled = $this->compiledMysqlIdentifiers();

        $this->assertSame([], $this->identifiersLongerThanMysqlAllows($live));
        $this->assertSame([], $this->identifiersLongerThanMysqlAllows($compiled));
        $this->assertContains('idem_keys_token_path_key_unique', $compiled);
        $this->assertContains('idem_keys_token_path_key_unique', Schema::getIndexListing('idempotency_keys'));
        $this->assertTrue(
            array_any($compiled, fn (string $name): bool => str_ends_with($name, '_foreign')),
            'MySQL foreign key names were not compiled from the migrations.',
        );
    }

    public function test_idempotency_migration_rebuilds_a_table_left_without_its_unique_index(): void
    {
        Schema::drop('idempotency_keys');

        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('personal_access_token_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 255);
            $table->string('path', 255);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();
        });

        DB::table('migrations')->where('migration', '2026_12_07_180100_create_idempotency_keys_table')->delete();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $indexes = Schema::getIndexListing('idempotency_keys');

        $this->assertContains('idem_keys_token_path_key_unique', $indexes);
        $this->assertContains('idempotency_keys_created_at_index', $indexes);
        $this->assertNotContains(
            'idempotency_keys_personal_access_token_id_path_idempotency_key_unique',
            $indexes,
        );
        $this->assertTrue(
            Schema::hasForeignKey('idempotency_keys', ['user_id']),
            'idempotency_keys is missing the user_id foreign key.',
        );
        $this->assertTrue(
            Schema::hasForeignKey('idempotency_keys', ['personal_access_token_id']),
            'idempotency_keys is missing the personal_access_token_id foreign key.',
        );
        $this->assertDatabaseCount('idempotency_keys', 0);
        $this->assertDatabaseHas('migrations', [
            'migration' => '2026_12_07_180100_create_idempotency_keys_table',
        ]);
    }

    /**
     * Names stored for the migrated schema. SQLite does not keep foreign-key
     * constraint names, so callers also compile the MySQL grammar.
     *
     * @return list<string>
     */
    private function liveSchemaIdentifiers(): array
    {
        $names = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $names[] = $table;

            foreach (Schema::getIndexes($table) as $index) {
                $names[] = $index['name'];
            }

            foreach (Schema::getForeignKeys($table) as $foreign) {
                if (is_string($foreign['name']) && $foreign['name'] !== '') {
                    $names[] = $foreign['name'];
                }
            }
        }

        return $names;
    }

    /**
     * Table, index, and foreign-key names from the MySQL SQL the migrations compile.
     * Copied files are required because the suite has already loaded the originals.
     *
     * @return list<string>
     */
    private function compiledMysqlIdentifiers(): array
    {
        $connectionName = 'mysql_identifier_audit';
        $directory = sys_get_temp_dir().'/mysql-identifiers-'.uniqid('', true);
        $originalDefault = DB::getDefaultConnection();
        $originalSchema = app('db.schema');
        $originalSqliteResolver = Connection::getResolver('sqlite');

        mkdir($directory);

        Connection::resolverFor('sqlite', function ($pdo, $database, $prefix, $config) {
            return new class($pdo, $database, $prefix, $config) extends SQLiteConnection
            {
                public function isMaria(): bool
                {
                    return false;
                }

                public function getServerVersion(): string
                {
                    return '8.0.46';
                }
            };
        });

        config()->set("database.connections.{$connectionName}", [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'prefix_indexes' => true,
            'foreign_key_constraints' => true,
        ]);

        try {
            DB::purge($connectionName);
            DB::setDefaultConnection($connectionName);

            $connection = DB::connection();
            $connection->setSchemaGrammar(new MySqlGrammar($connection));
            app()->forgetInstance('db.schema');
            Schema::clearResolvedInstance();

            $queries = $connection->pretend(function () use ($directory): void {
                $paths = glob(database_path('migrations/*.php')) ?: [];
                sort($paths);

                foreach ($paths as $path) {
                    $copy = $directory.'/'.basename($path);
                    copy($path, $copy);

                    $migration = require $copy;

                    if (! $migration instanceof Migration) {
                        throw new RuntimeException("Migration [{$path}] did not return a migration object.");
                    }

                    try {
                        $migration->up();
                    } catch (Throwable $exception) {
                        throw new RuntimeException(
                            "Compiling [{$path}] for MySQL identifiers failed: {$exception->getMessage()}",
                            previous: $exception,
                        );
                    }
                }
            });
        } finally {
            Connection::resolverFor('sqlite', $originalSqliteResolver ?? function ($pdo, $database, $prefix, $config) {
                return new SQLiteConnection($pdo, $database, $prefix, $config);
            });

            DB::setDefaultConnection($originalDefault);
            DB::purge($connectionName);
            app()->forgetInstance('db.schema');
            app()->instance('db.schema', $originalSchema);
            Schema::clearResolvedInstance();

            foreach (glob($directory.'/*.php') ?: [] as $copy) {
                unlink($copy);
            }

            rmdir($directory);
        }

        $names = [];

        foreach ($queries as $query) {
            $sql = $query['query'];

            if (! preg_match('/^\s*(create|alter)\s/i', $sql)) {
                continue;
            }

            preg_match_all(
                '/\b(?:create(?:\s+temporary)?\s+table|add\s+constraint|add\s+unique|add\s+fulltext|add\s+spatial\s+index|add\s+index)\s+`([^`]+)`/i',
                $sql,
                $matches,
            );

            foreach ($matches[1] as $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function identifiersLongerThanMysqlAllows(array $names): array
    {
        $tooLong = array_values(array_unique(array_filter(
            $names,
            fn (string $name): bool => strlen($name) > self::MysqlIdentifierLimit,
        )));

        sort($tooLong);

        return $tooLong;
    }
}
