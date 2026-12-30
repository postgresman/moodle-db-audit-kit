<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use LogicException;
use MoodleDbAuditKit\Database\ConnectionLostException;
use MoodleDbAuditKit\Database\LockTimeoutException;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\Database\MySqlAdapter;
use MoodleDbAuditKit\Database\PostgreSqlAdapter;
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PHPUnit\Framework\TestCase;

final class LockTimeoutTest extends TestCase
{
    public function testEveryQueryRunsInItsOwnTransactionAfterTheTimeout(): void
    {
        $connection = new RecordingConnection(['' => [['server_version' => '15.0', 'total_bytes' => 1]]]);
        $adapter = new PostgreSqlAdapter(new MetadataReader($connection));
        $adapter->ping();
        $adapter->getServerInfo();
        $adapter->getDatabaseSize();
        $adapter->getLargestTables(5);
        $adapter->getTableStorage(5);
        $adapter->getIndexes(5);
        $adapter->getStatistics(5);
        $adapter->recognizeTables(['mdl_user']);
        $adapter->inspectAccess();

        self::assertCount(16, $connection->queries);
        self::assertSame(
            array_merge(...array_fill(0, 16, ['begin', 'lock timeout', 'query', 'commit'])),
            $connection->events,
        );
        self::assertCount(16, $connection->lockTimeoutQueries);

        foreach (array_unique($connection->lockTimeoutQueries) as $query) {
            // The last argument limits the setting to the transaction.
            self::assertMatchesRegularExpression('/\ASELECT set_config\(.+,\s+true\s+\)/s', $query);
        }
    }

    public function testMySqlQueriesNeedNoTransaction(): void
    {
        $connection = new RecordingConnection(['' => [[]]]);
        (new MySqlAdapter(new MetadataReader($connection)))->getTableStorage(5);

        self::assertSame(['query'], $connection->events);
    }

    public function testFailedQueryIsRolledBack(): void
    {
        $connection = new RecordingConnection(['toast' => RecordingConnection::denied(), 'alive' => [['alive' => 1]]]);
        $adapter = new PostgreSqlAdapter(new MetadataReader($connection));

        try {
            $adapter->getTableStorage(5);
            self::fail('The query should have failed.');
        } catch (MetadataUnavailableException $exception) {
            self::assertNotInstanceOf(LockTimeoutException::class, $exception);
        }

        self::assertSame(['begin', 'lock timeout', 'query', 'rollback'], $connection->events);
        $adapter->ping();
        self::assertSame('commit', $connection->events[array_key_last($connection->events)]);
    }

    public function testQueryIsNotSentWithoutTheTimeout(): void
    {
        foreach ([RecordingConnection::denied(), []] as $response) {
            $connection = new RecordingConnection(['alive' => [['alive' => 1]]], $response);

            try {
                (new PostgreSqlAdapter(new MetadataReader($connection)))->ping();
                self::fail('The timeout should have been required.');
            } catch (LockTimeoutException $exception) {
                self::assertStringStartsWith(
                    'The PostgreSQL lock timeout of the audit could not be set.',
                    $exception->getMessage(),
                );
                self::assertStringNotContainsString('secret', (string) $exception);
            }

            self::assertSame(['begin', 'lock timeout', 'rollback'], $connection->events);
        }
    }

    public function testDoesNotTouchATransactionOfTheCaller(): void
    {
        $connection = new RecordingConnection(['' => [[]]]);
        $connection->beginTransaction();

        try {
            (new PostgreSqlAdapter(new MetadataReader($connection)))->ping();
            self::fail('The transaction should have been noticed.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('started elsewhere', $exception->getMessage());
        }

        self::assertSame(['begin'], $connection->events);
        self::assertTrue($connection->inTransaction());
    }

    public function testLostConnectionIsNotMistakenForATransactionOfTheCaller(): void
    {
        $lost = RecordingConnection::connectionLost();
        $idle = new RecordingConnection([]);
        $idle->lost = true;

        foreach ([
            'before the transaction' => [$idle, ['begin', 'rollback']],
            'timeout' => [new RecordingConnection([], $lost), ['begin', 'lock timeout', 'rollback']],
            'query' => [new RecordingConnection(['' => $lost]), ['begin', 'lock timeout', 'query', 'rollback']],
        ] as $moment => [$connection, $events]) {
            $adapter = new PostgreSqlAdapter(new MetadataReader($connection));

            // The second call must not use the connection again.
            foreach ([1, 2] as $call) {
                try {
                    $adapter->ping();
                    self::fail('The lost connection should have been noticed.');
                } catch (ConnectionLostException $exception) {
                    self::assertStringStartsWith('The database connection was lost.', $exception->getMessage());
                    // The first error, not the one of the rollback.
                    self::assertStringContainsString('(SQLSTATE HY000)', $exception->getMessage());
                    self::assertStringNotContainsString('secret', (string) $exception);
                }

                self::assertSame($events, $connection->events, "$moment, call $call");
            }

            self::assertTrue($connection->inTransaction());
        }
    }

    public function testOnlyALostConnectionMakesOptionalMetadataFail(): void
    {
        $denied = new RecordingConnection(['' => RecordingConnection::denied()]);
        self::assertSame([], $this->reader($denied)->optionalRow('SELECT 1'));
        self::assertSame(['flag' => null], $this->reader($denied)->optionalFlags('SELECT 1', ['flag']));

        $this->expectException(ConnectionLostException::class);
        $this->reader(new RecordingConnection(['' => RecordingConnection::connectionLost()]))->optionalRow('SELECT 1');
    }

    private function reader(RecordingConnection $connection): MetadataReader
    {
        return (new MetadataReader($connection))->withLockTimeout('SELECT set_config()');
    }
}
