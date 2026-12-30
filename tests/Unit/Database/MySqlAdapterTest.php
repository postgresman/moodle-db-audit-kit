<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use InvalidArgumentException;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\Database\MySqlAdapter;
use MoodleDbAuditKit\DTO\AccessInspection;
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
