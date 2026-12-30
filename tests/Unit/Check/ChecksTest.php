<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Check;

use MoodleDbAuditKit\Check\AccountPrivilegesCheck;
use MoodleDbAuditKit\Check\ConnectionCheck;
use MoodleDbAuditKit\Check\DatabaseSizeCheck;
use MoodleDbAuditKit\Check\LargestTablesCheck;
use MoodleDbAuditKit\Check\ServerVersionCheck;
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
use MoodleDbAuditKit\DTO\LargestTables;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\DTO\ServerInfo;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TableSize;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

        self::assertSame(Severity::Unknown, $this->runCheck(new LargestTablesCheck(), $adapter)->severity);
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
            tablePrefix: 'mdl_',
        );

        self::assertTrue($check->supports($context));
        $findings = $check->run($context);
        self::assertCount(1, $findings);

        return $findings[0];
    }
}
