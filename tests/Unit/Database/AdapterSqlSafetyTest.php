<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use MoodleDbAuditKit\Contracts\DatabaseAdapterInterface;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MySqlAdapter;
use MoodleDbAuditKit\Database\PostgreSqlAdapter;
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the SQL that the adapters really send.
 */
final class AdapterSqlSafetyTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<MySqlAdapter|PostgreSqlAdapter>, int}>
     */
    public static function adapters(): iterable
    {
        yield 'mysql' => [MySqlAdapter::class, 12];
        yield 'pgsql' => [PostgreSqlAdapter::class, 16];
    }

    /**
     * @param class-string<MySqlAdapter|PostgreSqlAdapter> $class
     */
    #[DataProvider('adapters')]
    public function testOnlyReadsMetadata(string $class, int $expectedQueries): void
    {
        // The empty fragment matches every query.
        $connection = new RecordingConnection([
            '' => [['version' => '1.0', 'server_version' => '1.0', 'total_bytes' => 1]],
        ]);
        $this->exercise(new $class(new MetadataReader($connection)));

        self::assertCount($expectedQueries, $connection->queries);

        foreach ([...$connection->lockTimeoutQueries, ...$connection->queries] as $query) {
            // Privilege names such as 'INSERT' are only ever arguments of has_*_privilege().
            $statement = preg_replace("/'[^']*'/", "''", $query) ?? '';

            self::assertMatchesRegularExpression('/\A(SELECT|SHOW GRANTS)\b/', $statement);
            self::assertDoesNotMatchRegularExpression(
                '/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|CALL|SET|INTO|LOCK'
                . '|BEGIN|EXPLAIN|ANALYZE)\b|COUNT\s*\(|;/i',
                $statement,
            );
            self::assertStringNotContainsString('mdl_', $query);
        }
    }

    private function exercise(DatabaseAdapterInterface $adapter): void
    {
        $adapter->ping();
        $adapter->getServerInfo();
        $adapter->getDatabaseSize();
        $adapter->getLargestTables(5);
        $adapter->getTableStorage(5);
        $adapter->getIndexes(5);
        $adapter->getStatistics(5);
        // The names must be bound, never part of the SQL.
        $adapter->recognizeTables(['mdl_user', 'mdl_course']);
        $adapter->inspectAccess();
    }
}
