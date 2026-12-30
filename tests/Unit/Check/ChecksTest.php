<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Check;

use MoodleDbAuditKit\Check\AccountPrivilegesCheck;
use MoodleDbAuditKit\Check\ConnectionCheck;
use MoodleDbAuditKit\Check\DatabaseSizeCheck;
use MoodleDbAuditKit\Check\DatabaseStatisticsCheck;
use MoodleDbAuditKit\Check\IndexInventoryCheck;
use MoodleDbAuditKit\Check\LargestTablesCheck;
use MoodleDbAuditKit\Check\SchemaRecognitionCheck;
use MoodleDbAuditKit\Check\ServerVersionCheck;
use MoodleDbAuditKit\Check\TableStorageCheck;
use MoodleDbAuditKit\Command\FindingRenderer;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Contracts\DatabaseAdapterInterface;
use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\DatabaseSize;
use MoodleDbAuditKit\DTO\IndexInfo;
use MoodleDbAuditKit\DTO\IndexInventory;
use MoodleDbAuditKit\DTO\LargestTables;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\DTO\SchemaRecognition;
use MoodleDbAuditKit\DTO\ServerInfo;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\StatisticsReport;
use MoodleDbAuditKit\DTO\StorageReport;
use MoodleDbAuditKit\DTO\TablePresence;
use MoodleDbAuditKit\DTO\TableSize;
use MoodleDbAuditKit\DTO\TableStatistics;
use MoodleDbAuditKit\DTO\TableStorage;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class ChecksTest extends TestCase
{
    public function testConnectionPassDoesNotImplyReadOnly(): void
    {
        $finding = $this->runCheck(new ConnectionCheck(), $this->createStub(DatabaseAdapterInterface::class));

        self::assertSame('DB-001', $finding->code);
        self::assertSame(Severity::Pass, $finding->severity);
        self::assertStringContainsString('does not show whether the account is read-only', $finding->description);
    }

    /**
     * @return iterable<string, array{AuditCheckInterface, string, Severity}>
     */
    public static function checksWithoutMetadata(): iterable
    {
        yield 'connection' => [new ConnectionCheck(), 'DB-001', Severity::Critical];
        yield 'version' => [new ServerVersionCheck(), 'DB-002', Severity::Unknown];
        yield 'size' => [new DatabaseSizeCheck(), 'DB-003', Severity::Unknown];
        yield 'tables' => [new LargestTablesCheck(), 'DB-004', Severity::Unknown];
        yield 'storage' => [new TableStorageCheck(), 'DB-005', Severity::Unknown];
        yield 'indexes' => [new IndexInventoryCheck(), 'DB-006', Severity::Unknown];
        yield 'statistics' => [new DatabaseStatisticsCheck(), 'DB-007', Severity::Unknown];
        yield 'schema' => [new SchemaRecognitionCheck(), 'DB-008', Severity::Unknown];
        yield 'privileges' => [new AccountPrivilegesCheck(), 'ACC-001', Severity::Unknown];
    }

    #[DataProvider('checksWithoutMetadata')]
    public function testUnavailableMetadataIsNeverSuccess(
        AuditCheckInterface $check,
        string $code,
        Severity $severity,
    ): void {
        $exception = new MetadataUnavailableException('No metadata.');
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('ping')->willThrowException($exception);
        $adapter->method('getServerInfo')->willThrowException($exception);
        $adapter->method('getDatabaseSize')->willThrowException($exception);
        $adapter->method('getLargestTables')->willThrowException($exception);
        $adapter->method('getTableStorage')->willThrowException($exception);
        $adapter->method('getIndexes')->willThrowException($exception);
        $adapter->method('getStatistics')->willThrowException($exception);
        $adapter->method('recognizeTables')->willThrowException($exception);
        $adapter->method('inspectAccess')->willThrowException($exception);

        $finding = $this->runCheck($check, $adapter);

        self::assertSame($code, $finding->code);
        self::assertSame($code, $check->getName());
        self::assertSame($severity, $finding->severity);
    }

    /**
     * @return iterable<string, array{DatabaseDriver, string|null, string, Severity}>
     */
    public static function servers(): iterable
    {
        yield 'mysql' => [DatabaseDriver::MySql, 'MySQL', '8.0.46', Severity::Pass];
        yield 'old mysql' => [DatabaseDriver::MySql, 'MySQL', '5.7.44', Severity::Warning];
        yield 'mariadb' => [DatabaseDriver::MySql, 'MariaDB', '10.11.6', Severity::Warning];
        yield 'mysql without version' => [DatabaseDriver::MySql, 'MySQL', 'unexpected', Severity::Unknown];
        yield 'postgresql' => [DatabaseDriver::PostgreSql, 'PostgreSQL', '15.4', Severity::Pass];
        yield 'first supported postgresql' => [DatabaseDriver::PostgreSql, 'PostgreSQL', '15.0', Severity::Pass];
        yield 'old postgresql' => [DatabaseDriver::PostgreSql, 'PostgreSQL', '14.9', Severity::Warning];
        yield 'unrecognized' => [DatabaseDriver::PostgreSql, null, '15.4', Severity::Unknown];
    }

    #[DataProvider('servers')]
    public function testServerVersion(
        DatabaseDriver $driver,
        ?string $engine,
        string $version,
        Severity $severity,
    ): void {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getServerInfo')->willReturn(new ServerInfo($engine, $version));

        $finding = $this->runCheck(new ServerVersionCheck(), $adapter, $driver);

        self::assertSame($severity, $finding->severity);
        self::assertSame(['engine' => $engine ?? 'unrecognized', 'version' => $version], $finding->evidence);
    }

    public function testDatabaseSizeKeepsNumbersAndOmitsWhatIsNotReported(): void
    {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getDatabaseSize')->willReturn(new DatabaseSize(0, null, null, 'How it is measured'));

        $finding = $this->runCheck(new DatabaseSizeCheck(), $adapter);

        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame(['total_bytes' => 0, 'measurement' => 'How it is measured'], $finding->evidence);
    }

    public function testLargestTablesUsesConfiguredLimitAndLabelsEstimates(): void
    {
        $adapter = $this->createMock(DatabaseAdapterInterface::class);
        $adapter->expects(self::once())->method('getLargestTables')->with(20)->willReturn(new LargestTables(
            [new TableSize('moodle', 'b', 1, 30, 20, 10), new TableSize('moodle', 'a', null, 5, 5, 0)],
            'Some estimate',
            'How it is measured',
        ));

        $finding = $this->runCheck(new LargestTablesCheck(), $adapter);

        self::assertSame(Severity::Info, $finding->severity);
        self::assertStringContainsString('estimates, not exact counts', $finding->description);
        self::assertSame('Some estimate', $finding->evidence['row_estimate_source']);
        self::assertSame([
            [
                'schema' => 'moodle',
                'table' => 'b',
                'estimated_rows' => 1,
                'total_bytes' => 30,
                'data_bytes' => 20,
                'index_bytes' => 10,
            ],
            [
                'schema' => 'moodle',
                'table' => 'a',
                'estimated_rows' => null,
                'total_bytes' => 5,
                'data_bytes' => 5,
                'index_bytes' => 0,
            ],
        ], $finding->evidence['tables']);
    }

    public function testNoVisibleTablesIsUnknown(): void
    {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getLargestTables')->willReturn(new LargestTables([], '', ''));
        $adapter->method('getTableStorage')->willReturn(new StorageReport([], []));
        $adapter->method('getIndexes')->willReturn(new IndexInventory([], []));
        $adapter->method('getStatistics')->willReturn(new StatisticsReport([], [], true, []));

        self::assertSame(Severity::Unknown, $this->runCheck(new LargestTablesCheck(), $adapter)->severity);
        self::assertSame(Severity::Unknown, $this->runCheck(new TableStorageCheck(), $adapter)->severity);
        self::assertSame(Severity::Unknown, $this->runCheck(new IndexInventoryCheck(), $adapter)->severity);
        self::assertSame(Severity::Unknown, $this->runCheck(new DatabaseStatisticsCheck(), $adapter)->severity);
    }

    public function testTableStorageListsEngineDetails(): void
    {
        $adapter = $this->createMock(DatabaseAdapterInterface::class);
        $adapter->expects(self::once())->method('getTableStorage')->with(20)->willReturn(new StorageReport(
            [new TableStorage('public', 'a', 20, null, 30, ['toast_bytes' => 5])],
            ['A note'],
        ));

        $finding = $this->runCheck(new TableStorageCheck(), $adapter);

        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame(['A note'], $finding->evidence['notes']);
        self::assertSame([[
            'schema' => 'public',
            'table' => 'a',
            'data_bytes' => 20,
            'index_bytes' => null,
            'toast_bytes' => 5,
            'total_bytes' => 30,
        ]], $finding->evidence['tables']);
    }

    public function testIndexInventoryIsDescriptive(): void
    {
        $index = static fn (string $name, bool $usable): IndexInfo => new IndexInfo(
            'public',
            'a',
            $name,
            false,
            true,
            'btree',
            ['x', 'y'],
            $usable,
            ['valid' => $usable],
        );
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getIndexes')->willReturnOnConsecutiveCalls(
            new IndexInventory([$index('good', true)], []),
            new IndexInventory([$index('good', true), $index('bad', false)], []),
        );

        $finding = $this->runCheck(new IndexInventoryCheck(), $adapter);
        self::assertSame(Severity::Info, $finding->severity);
        self::assertNull($finding->recommendation);
        self::assertStringContainsString('does not show whether an index is used', $finding->description);
        self::assertSame([[
            'schema' => 'public',
            'table' => 'a',
            'index' => 'good',
            'primary' => false,
            'unique' => true,
            'type' => 'btree',
            'key_columns' => ['x', 'y'],
            'valid' => true,
        ]], $finding->evidence['indexes']);

        $finding = $this->runCheck(new IndexInventoryCheck(), $adapter);
        self::assertSame(Severity::Warning, $finding->severity);
        self::assertSame(['bad on public.a'], $finding->evidence['invalid_or_not_ready']);
        self::assertStringNotContainsStringIgnoringCase('drop', (string) $finding->recommendation);
        self::assertStringContainsString('still being built', (string) $finding->recommendation);
        self::assertStringContainsString('failed build', (string) $finding->recommendation);
        self::assertStringContainsString(
            'partitioned table also stays invalid until every partition has a matching attached index',
            (string) $finding->recommendation,
        );
    }

    public function testWarnsOnceAboutLiteralsInExpressions(): void
    {
        $index = static fn (string $name, bool $hasExpressions): IndexInfo => new IndexInfo(
            'public',
            'a',
            $name,
            false,
            false,
            'btree',
            ["(email = 'jane@example.com')"],
            true,
            [],
            $hasExpressions,
        );
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getIndexes')->willReturnOnConsecutiveCalls(
            new IndexInventory([$index('a', true), $index('b', false), $index('c', true)], []),
            new IndexInventory([$index('b', false)], []),
        );

        $output = new BufferedOutput();
        $finding = $this->runCheck(new IndexInventoryCheck(), $adapter);
        (new FindingRenderer())->render($finding, $output);
        $text = $output->fetch();

        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame(1, substr_count($text, 'can contain sensitive or personal values'));
        self::assertLessThan(strpos($text, 'jane@example.com'), strpos($text, 'privacy warning'));

        $finding = $this->runCheck(new IndexInventoryCheck(), $adapter);
        self::assertArrayNotHasKey('privacy_warning', $finding->evidence);
    }

    public function testTablesWithoutIndexesAreListedWithoutJudgement(): void
    {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getIndexes')->willReturn(new IndexInventory([], ['A note'], ['public.plain']));

        $finding = $this->runCheck(new IndexInventoryCheck(), $adapter);

        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame(['public.plain'], $finding->evidence['no_indexes_found_for']);
        self::assertSame(
            ['A note', 'A table without indexes is not necessarily a problem.'],
            $finding->evidence['notes'],
        );
        self::assertArrayNotHasKey('indexes', $finding->evidence);
    }

    public function testStatisticsWithoutTimestampsAreNotAProblem(): void
    {
        $tables = [new TableStatistics('public', 'a', ['last_analyze' => 'not recorded'])];
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getStatistics')->willReturnOnConsecutiveCalls(
            new StatisticsReport($tables, ['track_counts' => true], true, []),
            new StatisticsReport($tables, ['track_counts' => false], false, []),
        );

        $finding = $this->runCheck(new DatabaseStatisticsCheck(), $adapter);
        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame(
            [['schema' => 'public', 'table' => 'a', 'last_analyze' => 'not recorded']],
            $finding->evidence['tables'],
        );
        self::assertSame(
            Severity::Unknown,
            $this->runCheck(new DatabaseStatisticsCheck(), $adapter)->severity,
        );
    }

    public function testStatisticsOfEnginesWithoutMaintenanceHistoryAreInformational(): void
    {
        $table = static fn (?int $rows): TableStatistics => new TableStatistics(
            'moodle',
            'a',
            ['estimated_rows' => $rows, 'storage_engine' => 'InnoDB'],
        );
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('getStatistics')->willReturnOnConsecutiveCalls(
            new StatisticsReport([$table(null), $table(0)], [], null, []),
            new StatisticsReport([$table(null)], [], null, []),
        );

        $finding = $this->runCheck(new DatabaseStatisticsCheck(), $adapter);
        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame('not available', $finding->evidence['maintenance_history']);
        self::assertIsArray($finding->evidence['tables']);
        self::assertSame(
            ['schema' => 'moodle', 'table' => 'a', 'estimated_rows' => 0, 'storage_engine' => 'InnoDB'],
            $finding->evidence['tables'][1],
        );

        $finding = $this->runCheck(new DatabaseStatisticsCheck(), $adapter);
        self::assertSame(Severity::Unknown, $finding->severity);
        self::assertStringContainsString('no estimates', $finding->description);
    }

    /**
     * @return iterable<string, array{int, TablePresence, Severity, string}>
     */
    public static function recognitions(): iterable
    {
        yield 'all' => [7, TablePresence::Missing, Severity::Pass, 'neither identifies the Moodle version'];
        yield 'some missing' => [3, TablePresence::Missing, Severity::Warning, 'Only some'];
        yield 'some hidden' => [3, TablePresence::Unknown, Severity::Unknown, 'may still exist'];
        yield 'none' => [0, TablePresence::Missing, Severity::Warning, 'None of the selected'];
        yield 'none visible' => [0, TablePresence::Unknown, Severity::Unknown, 'may still exist'];
    }

    #[DataProvider('recognitions')]
    public function testSchemaRecognition(
        int $present,
        TablePresence $absent,
        Severity $severity,
        string $description,
    ): void {
        $adapter = $this->createStub(DatabaseAdapterInterface::class);
        $adapter->method('recognizeTables')->willReturnCallback(
            static function (array $names) use ($present, $absent): SchemaRecognition {
                $tables = [];

                foreach (array_filter($names, is_string(...)) as $name) {
                    $tables[$name] = count($tables) < $present ? TablePresence::Present : $absent;
                }

                return new SchemaRecognition(['public'], $tables, ['x_user' => ['archive']]);
            },
        );

        $finding = $this->runCheck(new SchemaRecognitionCheck(), $adapter, prefix: 'x_');

        self::assertSame($severity, $finding->severity);
        self::assertStringContainsString($description, $finding->description);
        self::assertSame("$present of 7 selected tables", $finding->evidence['matched']);
        self::assertIsArray($finding->evidence['tables']);
        self::assertSame([
            'x_user',
            'x_course',
            'x_context',
            'x_config',
            'x_course_modules',
            'x_logstore_standard_log',
            'x_task_scheduled',
        ], array_column($finding->evidence['tables'], 'table'));
        self::assertSame(['archive'], array_column($finding->evidence['tables'], 'other_schemas')[0]);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, Severity}>
     */
    public static function inspections(): iterable
    {
        yield 'write privileges' => [['INSERT'], [], Severity::Warning];
        yield 'write privileges and uncertainty' => [['INSERT'], ['Roles'], Severity::Warning];
        yield 'uncertainty' => [[], ['Roles'], Severity::Unknown];
        yield 'nothing found' => [[], [], Severity::Info];
    }

    /**
     * @param list<string> $writePrivileges
     * @param list<string> $uncertainties
     */
    #[DataProvider('inspections')]
    public function testReadOnlyFlagsDoNotChangeThePrivilegeResult(
        array $writePrivileges,
        array $uncertainties,
        Severity $severity,
    ): void {
        foreach ([true, false] as $flag) {
            $adapter = $this->createStub(DatabaseAdapterInterface::class);
            $adapter->method('inspectAccess')->willReturn(
                new AccessInspection($writePrivileges, $uncertainties, ['session_read_only' => $flag], ['Gaps']),
            );

            $finding = $this->runCheck(new AccountPrivilegesCheck(), $adapter);

            self::assertSame($severity, $finding->severity);
            self::assertSame(['Gaps'], $finding->evidence['not_inspected']);
        }
    }

    private function runCheck(
        AuditCheckInterface $check,
        DatabaseAdapterInterface $adapter,
        DatabaseDriver $driver = DatabaseDriver::MySql,
        string $prefix = 'mdl_',
    ): AuditFinding {
        $context = new AuditContext(
            connection: $this->createStub(PDO::class),
            driver: $driver,
            adapter: $adapter,
            configuration: new Configuration(
                ConfigurationFixture::database($driver->value),
                new AuditConfiguration('free', 5, 20),
                new ReportConfiguration('html', 'report.html'),
            ),
            tablePrefix: $prefix,
        );

        self::assertTrue($check->supports($context));
        $findings = $check->run($context);
        self::assertCount(1, $findings);

        return $findings[0];
    }
}
