<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use InvalidArgumentException;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\Database\PostgreSqlAdapter;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgreSqlAdapterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string|null, string|null}>
     */
    public static function servers(): iterable
    {
        yield 'postgresql' => ['PostgreSQL 15.4 on x86_64', '15.4', 'PostgreSQL', '15.4'];
        yield 'packaged' => ['PostgreSQL 16.2 (Debian)', '16.2 (Debian 16.2-1)', 'PostgreSQL', '16.2'];
        yield 'compatible product' => ['CockroachDB CCL v23.1', '13.0.0', null, '13.0.0'];
        yield 'development version' => ['PostgreSQL 19devel', '19devel', 'PostgreSQL', null];
    }

    #[DataProvider('servers')]
    public function testDetectsServer(string $description, string $version, ?string $engine, ?string $numeric): void
    {
        $server = $this->adapter([
            'version()' => [['description' => $description, 'server_version' => $version]],
        ])->getServerInfo();

        self::assertSame($engine, $server->engine);
        self::assertSame($version, $server->reportedVersion);
        self::assertSame($numeric, $server->numericVersion());
    }

    public function testSizeIsNotSplitIntoDataAndIndexes(): void
    {
        $size = $this->adapter(['pg_database_size' => [['total_bytes' => 9000]]])->getDatabaseSize();

        self::assertSame(9000, $size->totalBytes);
        self::assertNull($size->dataBytes);
        self::assertNull($size->indexBytes);
    }

    public function testMissingSizeIsUnavailable(): void
    {
        $this->expectException(MetadataUnavailableException::class);

        $this->adapter(['pg_database_size' => [['total_bytes' => null]]])->getDatabaseSize();
    }

    public function testNormalizesLargestTablesAndBindsTheLimit(): void
    {
        $connection = new RecordingConnection(['LIMIT' => [[
            'schema_name' => 'public',
            'relation_name' => 'mdl_log',
            'estimated_rows' => 42,
            'total_bytes' => 50,
            'data_bytes' => 20,
            'index_bytes' => 10,
        ]]]);

        $result = (new PostgreSqlAdapter(new MetadataReader($connection)))->getLargestTables(1000);

        self::assertCount(1, $result->tables);
        self::assertSame('public', $result->tables[0]->schema);
        self::assertSame(42, $result->tables[0]->estimatedRows);
        self::assertSame(50, $result->tables[0]->totalBytes);
        self::assertStringContainsString('n_live_tup (an estimate', $result->rowEstimateSource);
        self::assertStringContainsString('ORDER BY total_bytes DESC', $connection->queries[0]);
        self::assertStringEndsWith('LIMIT :row_limit', $connection->queries[0]);
        self::assertSame([['row_limit', 1000, PDO::PARAM_INT]], $connection->boundValues);
    }

    public function testRejectsInvalidLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->adapter([])->getLargestTables(1001);
    }

    public function testAccountWithoutWritePrivileges(): void
    {
        $access = $this->inspect([]);

        self::assertSame([], $access->writePrivileges);
        self::assertSame([], $access->uncertainties);
        self::assertNotSame([], $access->notInspected);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function writePrivileges(): iterable
    {
        yield 'superuser' => ['superuser', 'SUPERUSER'];
        yield 'insert' => ['can_insert', 'INSERT on at least one table'];
        yield 'owner' => ['owns_relation', 'ownership of at least one table or view'];
        yield 'sequence' => ['can_advance_sequence', 'USAGE or UPDATE on at least one sequence'];
        yield 'schema' => ['can_create_in_schema', 'CREATE on at least one schema'];
        yield 'predefined role' => [
            'has_predefined_write_role',
            'a predefined PostgreSQL role that allows writing',
        ];
    }

    #[DataProvider('writePrivileges')]
    public function testFindsWritePrivilege(string $column, string $expected): void
    {
        self::assertSame([$expected], $this->inspect([$column => true])->writePrivileges);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function uncertainties(): iterable
    {
        yield 'uninherited role' => ['has_uninherited_roles', 'does not inherit'];
        yield 'switched role' => ['role_switched', 'different role'];
        yield 'definer function' => ['has_definer_functions', 'SECURITY DEFINER'];
    }

    #[DataProvider('uncertainties')]
    public function testInconclusiveInspectionIsReportedAsSuch(string $column, string $reason): void
    {
        $access = $this->inspect([$column => true]);

        self::assertSame([], $access->writePrivileges);
        self::assertCount(1, $access->uncertainties);
        self::assertStringContainsString($reason, $access->uncertainties[0]);
    }

    /**
     * @param array<string, bool> $values columns that differ from "no privilege"
     */
    private function inspect(array $values): AccessInspection
    {
        // bool_or() returns NULL when there are no objects.
        $row = static fn (string ...$columns): array => [array_merge(
            array_fill_keys($columns, null),
            array_intersect_key($values, array_flip($columns)),
        )];

        return $this->adapter([
            'rolsuper' => $row(
                'superuser',
                'create_role',
                'create_database',
                'create_schema',
                'role_switched',
                'has_uninherited_roles',
                'has_predefined_write_role',
            ),
            'can_insert' => $row('can_insert', 'can_update', 'can_delete', 'can_truncate', 'owns_relation'),
            'can_advance_sequence' => $row('can_advance_sequence'),
            'can_create_in_schema' => $row('can_create_in_schema'),
            'has_definer_functions' => $row('has_definer_functions'),
            'pg_is_in_recovery' => [['server_in_recovery' => true]],
        ])->inspectAccess();
    }

    /**
     * @param array<string, list<array<string, mixed>>|\PDOException> $responses
     */
    private function adapter(array $responses): PostgreSqlAdapter
    {
        return new PostgreSqlAdapter(new MetadataReader(new RecordingConnection($responses)));
    }
}
