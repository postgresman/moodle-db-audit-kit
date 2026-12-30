<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use InvalidArgumentException;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\Database\MySqlAdapter;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\TablePresence;
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySqlAdapterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string|null}>
     */
    public static function servers(): iterable
    {
        yield 'mysql' => ['8.0.46', 'MySQL Community Server - GPL', 'MySQL', '8.0.46'];
        yield 'suffix' => ['8.4.3-log', 'Percona Server', 'MySQL', '8.4.3'];
        yield 'mariadb by version' => ['10.11.6-MariaDB', 'Distribution', 'MariaDB', '10.11.6'];
        yield 'mariadb by comment' => ['11.4.2', 'mariadb.org binary distribution', 'MariaDB', '11.4.2'];
        yield 'not a version' => ['unexpected', '', 'MySQL', null];
    }

    #[DataProvider('servers')]
    public function testDetectsServer(string $version, string $comment, string $engine, ?string $numeric): void
    {
        $server = $this->adapter(['VERSION()' => [['version' => $version, 'version_comment' => $comment]]])
            ->getServerInfo();

        self::assertSame($engine, $server->engine);
        self::assertSame($version, $server->reportedVersion);
        self::assertSame($numeric, $server->numericVersion());
    }

    public function testMissingVersionIsNotInvented(): void
    {
        $this->expectException(MetadataUnavailableException::class);

        $this->adapter(['VERSION()' => [['version' => null, 'version_comment' => null]]])->getServerInfo();
    }

    public function testNormalizesSizesReturnedAsStrings(): void
    {
        $size = $this->adapter([
            'SUM(' => [['total_bytes' => '300', 'data_bytes' => '200', 'index_bytes' => '100']],
        ])->getDatabaseSize();

        self::assertSame([300, 200, 100], [$size->totalBytes, $size->dataBytes, $size->indexBytes]);
    }

    public function testNullSizeIsUnavailableAndNotZero(): void
    {
        $this->expectException(MetadataUnavailableException::class);
        $this->expectExceptionMessage('or the account cannot see its tables');

        $this->adapter([
            'SUM(' => [['total_bytes' => null, 'data_bytes' => null, 'index_bytes' => null]],
        ])->getDatabaseSize();
    }

    public function testNormalizesLargestTablesAndBindsTheLimit(): void
    {
        $row = [
            'schema_name' => 'moodle',
            'relation_name' => 'mdl_log',
            'estimated_rows' => '42',
            'data_bytes' => 20,
            'index_bytes' => 10,
            'total_bytes' => 30,
        ];
        $connection = new RecordingConnection([
            'LIMIT' => [$row, ['relation_name' => 'mdl_broken', 'total_bytes' => null] + $row],
        ]);

        $result = (new MySqlAdapter(new MetadataReader($connection)))->getLargestTables(7);

        self::assertCount(2, $result->tables);
        self::assertSame('moodle', $result->tables[0]->schema);
        self::assertSame('mdl_log', $result->tables[0]->table);
        self::assertSame(42, $result->tables[0]->estimatedRows);
        self::assertSame(30, $result->tables[0]->totalBytes);
        self::assertSame(20, $result->tables[0]->dataBytes);
        self::assertSame(10, $result->tables[0]->indexBytes);
        self::assertNull($result->tables[1]->totalBytes);
        self::assertStringContainsString('table_rows (an estimate', $result->rowEstimateSource);
        self::assertStringContainsString('ORDER BY total_bytes DESC', $connection->queries[0]);
        self::assertStringEndsWith('LIMIT :row_limit', $connection->queries[0]);
        self::assertSame([['row_limit', 7, PDO::PARAM_INT]], $connection->boundValues);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidLimits(): iterable
    {
        yield 'negative' => [-1];
        yield 'zero' => [0];
        yield 'too high' => [1001];
    }

    #[DataProvider('invalidLimits')]
    public function testRejectsInvalidLimitBeforeQuerying(int $limit): void
    {
        $connection = new RecordingConnection([]);

        try {
            (new MySqlAdapter(new MetadataReader($connection)))->getLargestTables($limit);
            self::fail('The limit should have been rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $connection->queries);
        }
    }

    public function testStorageKeepsMissingValuesUnknown(): void
    {
        $tables = $this->adapter(['data_free' => [
            [
                'schema_name' => 'moodle',
                'relation_name' => 'mdl_a',
                'storage_engine' => 'InnoDB',
                'data_bytes' => '20',
                'index_bytes' => 0,
                'total_bytes' => '20',
                'free_bytes' => '7',
            ],
            ['schema_name' => 'moodle', 'relation_name' => 'mdl_b', 'data_bytes' => null],
        ]])->getTableStorage(5)->tables;

        self::assertSame([20, 0, 20], [
            $tables[0]->dataBytes,
            $tables[0]->indexBytes,
            $tables[0]->totalBytes,
        ]);
        self::assertSame(['free_bytes' => 7, 'storage_engine' => 'InnoDB'], $tables[0]->engineDetails);
        self::assertNull($tables[1]->dataBytes);
        self::assertNull($tables[1]->totalBytes);
        self::assertSame(['free_bytes' => null, 'storage_engine' => null], $tables[1]->engineDetails);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function indexRow(string $table, string $index, int $ordinal, array $values): array
    {
        return $values + [
            'schema_name' => 'moodle',
            'relation_name' => $table,
            'index_name' => $index,
            'non_unique' => 1,
            'index_type' => 'BTREE',
            'ordinal' => $ordinal,
            'column_name' => null,
            'expression' => null,
            'prefix_length' => null,
            'sort_order' => 'A',
            'estimated_cardinality' => $ordinal * 10,
            'is_visible' => 'YES',
        ];
    }

    public function testGroupsIndexColumnsInOrder(): void
    {
        $indexes = $this->adapter(['information_schema.statistics' => [
            self::indexRow('mdl_a', 'PRIMARY', 1, ['column_name' => 'id', 'non_unique' => 0]),
            self::indexRow('mdl_a', 'mixed', 3, ['expression' => 'lower(`c`)', 'sort_order' => 'D']),
            self::indexRow('mdl_a', 'mixed', 1, ['column_name' => 'a']),
            self::indexRow('mdl_a', 'mixed', 2, ['column_name' => 'b', 'prefix_length' => 20]),
            // The same index name on another table is another index.
            self::indexRow('mdl_b', 'mixed', 1, ['is_visible' => 'NO', 'estimated_cardinality' => null]),
            self::indexRow('mdl_b', 'odd', 1, ['column_name' => 'x', 'is_visible' => null, 'non_unique' => '0']),
        ]])->getIndexes(5)->indexes;

        self::assertCount(4, $indexes);
        self::assertTrue($indexes[0]->primary);
        self::assertTrue($indexes[0]->unique);
        self::assertSame(['a', 'b(20)', '(lower(`c`)) DESC'], $indexes[1]->keyColumns);
        self::assertFalse($indexes[1]->primary);
        self::assertFalse($indexes[1]->unique);
        self::assertSame(['visible' => true, 'estimated_cardinality' => 30], $indexes[1]->engineDetails);
        self::assertSame('mdl_b', $indexes[2]->table);
        self::assertSame(['(unknown expression)'], $indexes[2]->keyColumns);
        self::assertSame(['visible' => false, 'estimated_cardinality' => null], $indexes[2]->engineDetails);
        self::assertTrue($indexes[3]->unique);
        self::assertNull($indexes[3]->engineDetails['visible']);
    }

    public function testSpatialIndexHasNoPrefixLength(): void
    {
        $indexes = $this->adapter(['information_schema.statistics' => [
            self::indexRow('mdl_a', 'g_ix', 1, [
                'column_name' => 'g',
                'index_type' => 'SPATIAL',
                'prefix_length' => 32,
            ]),
            self::indexRow('mdl_a', 'p_ix', 1, ['column_name' => 'p', 'prefix_length' => 32]),
        ]])->getIndexes(5)->indexes;

        self::assertFalse($indexes[0]->hasExpressions);
        self::assertSame(['g'], $indexes[0]->keyColumns);
        self::assertSame(['p(32)'], $indexes[1]->keyColumns);
    }

    public function testListsTablesWithoutIndexes(): void
    {
        $inventory = $this->adapter(['information_schema.statistics' => [
            ['schema_name' => 'moodle', 'relation_name' => 'mdl_plain', 'index_name' => null, 'ordinal' => null],
            self::indexRow('mdl_a', 'ix', 1, ['column_name' => 'a']),
        ]])->getIndexes(5);

        self::assertCount(1, $inventory->indexes);
        self::assertSame(['moodle.mdl_plain'], $inventory->tablesWithoutIndexes);
    }

    public function testExpressionTextIsNotAltered(): void
    {
        $expression = "concat(`a`,_utf8mb4\\'it\\\\\\'s  x\\')";
        $index = $this->adapter(['information_schema.statistics' => [
            self::indexRow('mdl_a', 'ix', 1, ['expression' => $expression]),
        ]])->getIndexes(5)->indexes[0];

        self::assertSame(["($expression)"], $index->keyColumns);
        self::assertTrue($index->hasExpressions);
    }

    public function testIndexIdentityIsBinarySafe(): void
    {
        $indexes = $this->adapter(['information_schema.statistics' => [
            self::indexRow("t\xE9", 'ix', 1, []),
            self::indexRow("t\xE8", 'ix', 1, []),
            self::indexRow('a";s:1:"b', 'c', 1, []),
            self::indexRow('a', 'b";s:1:"c', 1, []),
        ]])->getIndexes(5)->indexes;

        self::assertCount(4, $indexes);
    }

    public function testReadsIndexesOfServersWithoutExpressionColumn(): void
    {
        $connection = new RecordingConnection([
            's.expression' => RecordingConnection::denied(),
            'NULL AS expression' => [['index_name' => 'ix', 'ordinal' => 1, 'column_name' => 'a']],
        ]);

        $indexes = (new MySqlAdapter(new MetadataReader($connection)))->getIndexes(5)->indexes;

        self::assertSame(['a'], $indexes[0]->keyColumns);
    }

    public function testExplainsThatTablesCanBeHidden(): void
    {
        $adapter = $this->adapter(['@@global' => [], 'information_schema' => [[]]]);

        foreach ([$adapter->getTableStorage(5), $adapter->getIndexes(5), $adapter->getStatistics(5)] as $result) {
            self::assertSame(1, substr_count(implode(' ', $result->notes), 'Only tables visible to the account'));
        }
    }

    public function testIndexPermissionErrorIsNotAnEmptyInventory(): void
    {
        $this->expectException(MetadataUnavailableException::class);

        $this->adapter(['information_schema.statistics' => RecordingConnection::denied()])->getIndexes(5);
    }

    public function testStatisticsNeverClaimToKnowMaintenance(): void
    {
        $report = $this->adapter([
            'avg_row_length' => [['relation_name' => 'mdl_a', 'estimated_rows' => 5, 'average_row_bytes' => null]],
            '@@global.innodb_stats' => RecordingConnection::denied(),
        ])->getStatistics(5);

        self::assertNull($report->maintenanceIsReported);
        self::assertSame(
            ['estimated_rows' => 5, 'average_row_bytes' => null, 'storage_engine' => null],
            $report->tables[0]->values,
        );
        self::assertSame([
            'innodb_stats_persistent' => null,
            'innodb_stats_auto_recalc' => null,
            'information_schema_stats_expiry_seconds' => null,
        ], $report->settings);
    }

    /**
     * @return iterable<string, array{int|null, string, TablePresence}>
     */
    public static function nameCases(): iterable
    {
        yield 'case-sensitive, same case' => [0, 'mdl_user', TablePresence::Present];
        yield 'case-sensitive, other case' => [0, 'MDL_User', TablePresence::Unknown];
        yield 'case-insensitive' => [2, 'MDL_User', TablePresence::Present];
        yield 'lowercase' => [1, 'mdl_user', TablePresence::Present];
        yield 'unknown setting' => [null, 'mdl_user', TablePresence::Present];
    }

    #[DataProvider('nameCases')]
    public function testRecognizesTablesByBoundNames(?int $nameCase, string $found, TablePresence $expected): void
    {
        $connection = new RecordingConnection([
            'lower_case_table_names' => [['schema_name' => 'moodle', 'name_case' => $nameCase]],
            'IN (:value_0, :value_1)' => [['relation_name' => $found]],
        ]);

        $recognition = (new MySqlAdapter(new MetadataReader($connection)))
            ->recognizeTables(['mdl_user', 'mdl_course']);

        self::assertSame(['moodle'], $recognition->inspectedSchemas);
        // An absent table may be hidden, so it is never "missing".
        self::assertSame(['mdl_user' => $expected, 'mdl_course' => TablePresence::Unknown], $recognition->tables);
        self::assertSame(
            [['value_0', 'mdl_user', PDO::PARAM_STR], ['value_1', 'mdl_course', PDO::PARAM_STR]],
            $connection->boundValues,
        );
    }

    public function testServerErrorDetailsAreNotRevealed(): void
    {
        try {
            $this->adapter(['SUM(' => RecordingConnection::denied()])->getDatabaseSize();
            self::fail('The query should have failed.');
        } catch (MetadataUnavailableException $exception) {
            self::assertStringContainsString('SQLSTATE 42000', $exception->getMessage());
            self::assertStringNotContainsString('secret', (string) $exception);
        }
    }

    public function testReadOnlyGrantsHaveNoFindings(): void
    {
        $access = $this->inspect([
            'GRANT PROCESS, REPLICATION CLIENT ON *.* TO `audit`@`%`',
            'GRANT SELECT, SHOW VIEW ON `moodle`.* TO `audit`@`%`',
            'GRANT SELECT (`id`, `name`) ON `other`.`t` TO `audit`@`%`',
        ]);

        self::assertSame([], $access->writePrivileges);
        self::assertSame([], $access->uncertainties);
        self::assertSame([
            'server_read_only' => true,
            'server_super_read_only' => false,
            'session_transaction_read_only' => false,
        ], $access->readOnlyFlags);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function writeGrants(): iterable
    {
        yield 'all on schema' => [
            ['GRANT USAGE ON *.* TO `u`@`%`', 'GRANT ALL PRIVILEGES ON `moodle`.* TO `u`@`%`'],
            ['ALL PRIVILEGES (schema or object)'],
        ];
        yield 'global' => [['GRANT SELECT, INSERT, DROP ON *.* TO `u`@`%`'], ['INSERT (global)', 'DROP (global)']];
        yield 'single column' => [
            ['GRANT SELECT (`id`), UPDATE (`a`, `b`) ON `moodle`.`t` TO `u`@`%`'],
            ['UPDATE (schema or object)'],
        ];
        yield 'revoke of a read privilege' => [
            ['GRANT SELECT, INSERT ON *.* TO `u`@`%`', 'REVOKE SELECT ON `mysql`.* FROM `u`@`%`'],
            ['INSERT (global)'],
        ];
        yield 'revoke of another write privilege' => [
            ['GRANT INSERT, UPDATE ON *.* TO `u`@`%`', 'REVOKE UPDATE ON `moodle`.* FROM `u`@`%`'],
            ['INSERT (global)'],
        ];
        yield 'revoke of a schema that also has its own grant' => [
            [
                'GRANT INSERT ON *.* TO `u`@`%`',
                'GRANT INSERT ON `other`.* TO `u`@`%`',
                'REVOKE INSERT ON `moodle`.* FROM `u`@`%`',
            ],
            ['INSERT (schema or object)'],
        ];
        yield 'active nested role' => [
            ['GRANT SELECT, DELETE ON `moodle`.* TO `u`@`%`', 'GRANT `outer`@`%` TO `u`@`%`'],
            ['DELETE (schema or object)'],
        ];
        yield 'ANSI quotes' => [['GRANT DELETE ON "moodle".* TO "u"@"%"'], ['DELETE (schema or object)']];
    }

    /**
     * @param list<string> $grants
     * @param list<string> $expected
     */
    #[DataProvider('writeGrants')]
    public function testFindsWritePrivileges(array $grants, array $expected): void
    {
        self::assertSame($expected, $this->inspect($grants)->writePrivileges);
    }

    public function testNamesCannotBeMistakenForPrivileges(): void
    {
        $access = $this->inspect(['GRANT SELECT ON `x`` ON *.* TO y, INSERT, (`.* TO `DELETE ON`@`%`']);

        self::assertSame([], $access->writePrivileges);
        self::assertSame([], $access->uncertainties);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function inconclusiveGrants(): iterable
    {
        yield 'none' => [[], 'returned no grants'];
        yield 'role' => [['GRANT USAGE ON *.* TO `u`@`%`', 'GRANT `writer`@`%` TO `u`@`%`'], 'has roles'];
        yield 'dynamic' => [['GRANT SYSTEM_VARIABLES_ADMIN ON *.* TO `u`@`%`'], 'SYSTEM_VARIABLES_ADMIN'];
        yield 'routine' => [['GRANT EXECUTE ON PROCEDURE `moodle`.`p` TO `u`@`%`'], 'EXECUTE'];
        yield 'grant option' => [['GRANT SELECT ON `m`.* TO `u`@`%` WITH GRANT OPTION'], 'GRANT OPTION'];
        yield 'partial revoke' => [
            ['GRANT SELECT, INSERT ON *.* TO `u`@`%`', 'REVOKE INSERT ON `moodle`.* FROM `u`@`%`'],
            'Partial revokes limit these global privileges, so their effect is not determined: INSERT.',
        ];
        yield 'unreadable revoke' => [
            ['GRANT INSERT ON *.* TO `u`@`%`', 'REVOKE something else'],
            'Partial revokes',
        ];
    }

    /**
     * @param list<string> $grants
     */
    #[DataProvider('inconclusiveGrants')]
    public function testInconclusiveGrantsAreReportedAsSuch(array $grants, string $reason): void
    {
        $access = $this->inspect($grants);

        self::assertSame([], $access->writePrivileges);
        self::assertCount(1, $access->uncertainties);
        self::assertStringContainsString($reason, $access->uncertainties[0]);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>|\PDOException}>
     */
    public static function missingFlags(): iterable
    {
        yield 'error' => [RecordingConnection::denied()];
        yield 'no row' => [[]];
        yield 'null' => [[['server_read_only' => null]]];
    }

    /**
     * @param list<array<string, mixed>>|\PDOException $flags
     */
    #[DataProvider('missingFlags')]
    public function testMissingFlagsAreUnknownAndDoNotDiscardPrivileges(array|\PDOException $flags): void
    {
        $access = $this->adapter([
            'SHOW GRANTS' => [['Grants' => 'GRANT INSERT ON `moodle`.* TO `u`@`%`']],
            '@@global.read_only' => $flags,
        ])->inspectAccess();

        self::assertSame(['INSERT (schema or object)'], $access->writePrivileges);
        self::assertSame([
            'server_read_only' => null,
            'server_super_read_only' => null,
            'session_transaction_read_only' => null,
        ], $access->readOnlyFlags);
    }

    /**
     * @param list<string> $grants
     */
    private function inspect(array $grants): AccessInspection
    {
        return $this->adapter([
            'SHOW GRANTS' => array_map(static fn (string $grant): array => ['Grants for u@%' => $grant], $grants),
            '@@global.read_only' => [[
                'server_read_only' => 1,
                'server_super_read_only' => 0,
                'session_transaction_read_only' => 0,
            ]],
        ])->inspectAccess();
    }

    /**
     * @param array<string, list<array<string, mixed>>|\PDOException> $responses
     */
    private function adapter(array $responses): MySqlAdapter
    {
        return new MySqlAdapter(new MetadataReader(new RecordingConnection($responses)));
    }
}
