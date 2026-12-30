<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use InvalidArgumentException;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\Database\PostgreSqlAdapter;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\TablePresence;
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

    public function testLockTimeoutIsExplained(): void
    {
        $error = new \PDOException('canceling statement due to lock timeout on secret_table');
        $error->errorInfo = ['55P03', 7, 'secret_table'];

        try {
            $this->adapter(['LIMIT' => $error])->getTableStorage(5);
            self::fail('The query should have failed.');
        } catch (MetadataUnavailableException $exception) {
            self::assertStringContainsString('locked by another session', $exception->getMessage());
            self::assertStringNotContainsString('secret', (string) $exception);
        }
    }

    public function testRejectsInvalidLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->adapter([])->getLargestTables(1001);
    }

    public function testStorageKeepsMissingValuesUnknown(): void
    {
        $tables = $this->adapter(['toast_bytes' => [
            [
                'schema_name' => 'public',
                'relation_name' => 'mdl_a',
                'data_bytes' => 20,
                'index_bytes' => 10,
                'toast_bytes' => 0,
                'total_bytes' => 35,
            ],
            ['schema_name' => 'other', 'relation_name' => 'mdl_a', 'total_bytes' => null],
        ]])->getTableStorage(5)->tables;

        self::assertSame(35, $tables[0]->totalBytes);
        self::assertSame(['toast_bytes' => 0, 'partitioned' => null], $tables[0]->engineDetails);
        self::assertSame('other', $tables[1]->schema);
        self::assertNull($tables[1]->totalBytes);
        self::assertSame(['toast_bytes' => null, 'partitioned' => null], $tables[1]->engineDetails);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function indexRow(string $index, int $ordinal, string $definition, array $values = []): array
    {
        return $values + [
            'schema_name' => 'public',
            'relation_name' => 'mdl_a',
            'index_name' => $index,
            'access_method' => 'btree',
            'is_primary' => false,
            'is_unique' => false,
            'is_valid' => true,
            'is_ready' => true,
            'is_partial' => false,
            'predicate' => null,
            'ordinal' => $ordinal,
            'is_key' => true,
            'is_expression' => false,
            'definition' => $definition,
            'is_descending' => false,
        ];
    }

    public function testGroupsIndexColumnsInOrder(): void
    {
        $partial = ['is_partial' => true, 'predicate' => '(deleted = 0)', 'is_unique' => true];
        $indexes = $this->adapter(['pg_get_indexdef' => [
            self::indexRow('mixed', 4, 'included', $partial + ['is_key' => false]),
            self::indexRow('mixed', 2, 'lower(b)', $partial + ['is_expression' => true, 'is_descending' => true]),
            self::indexRow('mixed', 1, 'a', $partial),
            self::indexRow('mixed', 3, '(c + 1)', $partial + ['is_expression' => true]),
            self::indexRow('pkey', 1, 'id', ['is_primary' => true, 'is_unique' => true]),
            self::indexRow('pkey', 1, 'id', ['schema_name' => 'other']),
        ]])->getIndexes(5)->indexes;

        self::assertCount(3, $indexes);
        self::assertTrue($indexes[0]->hasExpressions);
        self::assertFalse($indexes[1]->hasExpressions);
        self::assertSame(['a', '(lower(b)) DESC', '(c + 1)'], $indexes[0]->keyColumns);
        self::assertTrue($indexes[0]->unique);
        self::assertFalse($indexes[0]->primary);
        self::assertSame([
            'included_columns' => ['included'],
            'partial_predicate' => '(deleted = 0)',
            'valid' => true,
            'ready' => true,
        ], $indexes[0]->engineDetails);
        self::assertTrue($indexes[1]->primary);
        self::assertSame('', $indexes[1]->engineDetails['partial_predicate']);
        self::assertSame('other', $indexes[2]->schema);
    }

    /**
     * @return iterable<string, array{bool|null, bool|null, bool}>
     */
    public static function indexStates(): iterable
    {
        yield 'valid and ready' => [true, true, true];
        yield 'invalid' => [false, true, false];
        yield 'not ready' => [true, false, false];
        yield 'unknown' => [null, null, false];
    }

    #[DataProvider('indexStates')]
    public function testIndexState(?bool $valid, ?bool $ready, bool $usable): void
    {
        $index = $this->adapter(['pg_get_indexdef' => [
            self::indexRow('ix', 1, 'a', ['is_valid' => $valid, 'is_ready' => $ready]),
        ]])->getIndexes(5)->indexes[0];

        self::assertSame($usable, $index->usable);
    }

    /**
     * @return iterable<string, array{bool|null, bool|null, string}>
     */
    public static function nullOrders(): iterable
    {
        yield 'ascending default' => [false, false, 'a'];
        yield 'ascending, nulls first' => [false, true, 'a NULLS FIRST'];
        yield 'descending default' => [true, true, 'a DESC'];
        yield 'descending, nulls last' => [true, false, 'a DESC NULLS LAST'];
        yield 'unknown' => [null, null, 'a'];
    }

    #[DataProvider('nullOrders')]
    public function testShowsOnlyUnusualNullOrder(?bool $descending, ?bool $nullsFirst, string $expected): void
    {
        $index = $this->adapter(['pg_get_indexdef' => [
            self::indexRow('ix', 1, 'a', ['is_descending' => $descending, 'is_nulls_first' => $nullsFirst]),
        ]])->getIndexes(5)->indexes[0];

        self::assertSame([$expected], $index->keyColumns);
    }

    public function testPutsExpressionsOnOneLine(): void
    {
        $index = $this->adapter(['pg_get_indexdef' => [
            self::indexRow('ix', 1, "(\nCASE\n    WHEN a THEN 'x  y'\nEND)", [
                'is_expression' => true,
                'is_partial' => true,
                'predicate' => "\nCASE\n    WHEN (j ? 'k'::text) THEN true\nEND",
            ]),
        ]])->getIndexes(5)->indexes[0];

        self::assertSame(["(CASE WHEN a THEN 'x  y' END)"], $index->keyColumns);
        self::assertSame(
            "CASE WHEN (j ? 'k'::text) THEN true END",
            $index->engineDetails['partial_predicate'],
        );
    }

    public function testListsTablesWithoutIndexes(): void
    {
        $inventory = $this->adapter(['pg_get_indexdef' => [
            ['schema_name' => 'public', 'relation_name' => 'mdl_plain', 'index_name' => null, 'ordinal' => null],
            self::indexRow('ix', 1, 'a'),
        ]])->getIndexes(5);

        self::assertCount(1, $inventory->indexes);
        self::assertSame(['public.mdl_plain'], $inventory->tablesWithoutIndexes);
    }

    public function testExplainsPartitionedTablesOnlyWhenThereAreAny(): void
    {
        $row = ['schema_name' => 'public', 'relation_name' => 'mdl_a', 'total_bytes' => 0];

        foreach ([true, false] as $partitioned) {
            $adapter = $this->adapter([
                'track_counts' => [],
                'LIMIT' => [['is_partitioned' => $partitioned] + $row],
            ]);
            $storage = $adapter->getTableStorage(5);
            self::assertSame($partitioned, $storage->tables[0]->engineDetails['partitioned']);

            foreach (
                [
                    $adapter->getLargestTables(5)->measurement,
                    implode(' ', $storage->notes),
                    implode(' ', $adapter->getStatistics(5)->notes),
                ] as $text
            ) {
                self::assertSame($partitioned ? 1 : 0, substr_count($text, 'do not mean that it is empty'));
            }
        }
    }

    public function testIndexIdentityIsBinarySafe(): void
    {
        $indexes = $this->adapter(['pg_get_indexdef' => [
            self::indexRow('ix', 1, 'a', ['relation_name' => "t\xE9"]),
            self::indexRow('ix', 1, 'a', ['relation_name' => "t\xE8"]),
            self::indexRow('c', 1, 'a', ['relation_name' => 'a";s:1:"b']),
            self::indexRow('b";s:1:"c', 1, 'a', ['relation_name' => 'a']),
        ]])->getIndexes(5)->indexes;

        self::assertCount(4, $indexes);
    }

    public function testUnreadablePredicateIsUnknown(): void
    {
        $index = $this->adapter(['pg_get_indexdef' => [
            self::indexRow('ix', 1, 'a', ['is_partial' => true]),
        ]])->getIndexes(5)->indexes[0];

        self::assertNull($index->engineDetails['partial_predicate']);
        self::assertTrue($index->hasExpressions);
    }

    public function testStatisticsKeepMissingTimestampsVisible(): void
    {
        $report = $this->adapter([
            'n_dead_tup' => [[
                'schema_name' => 'public',
                'relation_name' => 'mdl_a',
                'estimated_live_rows' => 5,
                'estimated_dead_rows' => null,
                'estimated_changes_since_analyze' => 0,
                'last_analyze' => null,
                'last_autoanalyze' => '2026-01-02 03:04:05 UTC',
            ]],
            'track_counts' => [['track_counts' => true, 'autovacuum' => false, 'stats_reset' => null]],
        ])->getStatistics(5);

        self::assertTrue($report->maintenanceIsReported);
        self::assertSame([
            'estimated_live_rows' => 5,
            'estimated_dead_rows' => null,
            'estimated_changes_since_analyze' => 0,
            'last_analyze' => 'not recorded',
            'last_autoanalyze' => '2026-01-02 03:04:05 UTC',
            'last_vacuum' => 'not recorded',
            'last_autovacuum' => 'not recorded',
        ], $report->tables[0]->values);
        self::assertSame(
            ['track_counts' => true, 'autovacuum' => false, 'statistics_reset' => 'not recorded'],
            $report->settings,
        );
    }

    public function testStatisticsAreInconclusiveWhenCollectionIsOffOrUnknown(): void
    {
        foreach ([[['track_counts' => false]], [], RecordingConnection::denied()] as $settings) {
            $report = $this->adapter(['n_dead_tup' => [[]], 'track_counts' => $settings])->getStatistics(5);

            self::assertFalse($report->maintenanceIsReported);
        }

        self::assertNull($report->settings['statistics_reset']);
    }

    public function testRecognizesTablesInTheSearchPathOnly(): void
    {
        $found = static fn (string $table, string $schema, bool $usable = true): array => [
            'relation_name' => $table,
            'schema_name' => $schema,
            'is_usable' => $usable,
        ];
        $connection = new RecordingConnection([
            'current_schemas' => [['schema_name' => 'moodle'], ['schema_name' => 'public']],
            'IN (:value_0, :value_1, :value_2, :value_3)' => [
                $found('t_both', 'archive'),
                $found('t_both', 'public'),
                $found('t_hidden', 'secret', false),
                $found('t_other', 'archive'),
            ],
        ]);

        $recognition = (new PostgreSqlAdapter(new MetadataReader($connection)))
            ->recognizeTables(['t_both', 't_hidden', 't_other', 't_absent']);

        self::assertSame(['moodle', 'public'], $recognition->inspectedSchemas);
        self::assertSame([
            't_both' => TablePresence::Present,
            't_hidden' => TablePresence::Unknown,
            't_other' => TablePresence::Missing,
            't_absent' => TablePresence::Missing,
        ], $recognition->tables);
        self::assertSame(
            ['t_both' => ['archive'], 't_hidden' => ['secret'], 't_other' => ['archive']],
            $recognition->otherSchemas,
        );
        self::assertSame(['value_0', 't_both', PDO::PARAM_STR], $connection->boundValues[0]);
    }

    public function testNothingIsMissingWithoutAnySchemaToInspect(): void
    {
        $recognition = $this->adapter(['current_schemas' => [], 'IN (' => []])->recognizeTables(['t']);

        self::assertSame(['t' => TablePresence::Unknown], $recognition->tables);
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
        yield 'trigger' => ['can_create_trigger', 'TRIGGER on at least one table'];
        yield 'schema owner' => ['owns_schema', 'ownership of at least one schema'];
        yield 'database owner' => ['owns_database', 'ownership of the database'];
        yield 'function owner' => ['owns_function', 'ownership of at least one function or procedure'];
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
        yield 'grant in unusable schema' => ['has_unusable_write_grants', 'schemas it cannot currently use'];
        yield 'references' => ['can_reference', 'REFERENCES'];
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

    public function testIncompleteRoleInformationIsInconclusive(): void
    {
        $access = $this->inspect(['superuser' => null]);

        self::assertSame([], $access->writePrivileges);
        self::assertSame(['The server returned incomplete information about the account.'], $access->uncertainties);
    }

    public function testMissingRoleIsUnavailable(): void
    {
        $this->expectException(MetadataUnavailableException::class);

        $this->adapter(['rolsuper' => []])->inspectAccess();
    }

    public function testMissingFlagsAreUnknownAndDoNotDiscardPrivileges(): void
    {
        $access = $this->inspect(['can_insert' => true], RecordingConnection::denied());

        self::assertSame(['INSERT on at least one table'], $access->writePrivileges);
        self::assertSame([
            'session_default_transaction_read_only' => null,
            'session_transaction_read_only' => null,
            'server_in_recovery' => null,
        ], $access->readOnlyFlags);
    }

    /**
     * @param array<string, bool|null> $values columns that differ from "no privilege"
     */
    private function inspect(array $values, ?\PDOException $flagsError = null): AccessInspection
    {
        // bool_or() returns NULL when there are no objects.
        $row = static fn (?bool $default, string ...$columns): array => [array_merge(
            array_fill_keys($columns, $default),
            array_intersect_key($values, array_flip($columns)),
        )];

        return $this->adapter([
            'rolsuper' => $row(
                false,
                'superuser',
                'create_role',
                'create_database',
                'create_schema',
                'owns_database',
                'role_switched',
                'has_uninherited_roles',
                'has_predefined_write_role',
            ),
            'can_insert' => $row(
                null,
                'can_insert',
                'can_update',
                'can_delete',
                'can_truncate',
                'can_create_trigger',
                'can_reference',
                'has_unusable_write_grants',
                'owns_relation',
            ),
            'can_advance_sequence' => $row(null, 'can_advance_sequence'),
            'can_create_in_schema' => $row(null, 'can_create_in_schema', 'owns_schema'),
            'has_definer_functions' => $row(false, 'has_definer_functions', 'owns_function'),
            'pg_is_in_recovery' => $flagsError ?? [['server_in_recovery' => true]],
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
