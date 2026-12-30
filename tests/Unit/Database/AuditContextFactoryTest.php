<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Database\LockTimeoutException;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PHPUnit\Framework\TestCase;

final class AuditContextFactoryTest extends TestCase
{
    public function testChecksTheLockTimeoutOnPostgreSqlOnly(): void
    {
        $connection = new RecordingConnection(['' => [['alive' => 1]]]);

        $this->create('mysql', $connection);
        self::assertSame([], $connection->events);

        $this->create('pgsql', $connection);
        self::assertSame(['begin', 'lock timeout', 'query', 'commit'], $connection->events);
    }

    public function testDoesNotAuditWithUnlimitedLockWaits(): void
    {
        $this->expectException(LockTimeoutException::class);

        $this->create('pgsql', new RecordingConnection([], RecordingConnection::denied()));
    }

    public function testLeavesOtherFailuresToTheConnectionCheck(): void
    {
        $connection = new RecordingConnection(['' => RecordingConnection::denied()]);

        $this->create('pgsql', $connection);
        self::assertSame(['begin', 'lock timeout', 'query', 'rollback'], $connection->events);
    }

    private function create(string $driver, RecordingConnection $connection): void
    {
        (new AuditContextFactory(new ConnectionFactory([$driver], static fn (): RecordingConnection => $connection)))
            ->create(new Configuration(
                ConfigurationFixture::database($driver),
                new AuditConfiguration('free', 5, 20),
                new ReportConfiguration('html', 'report.html'),
            ));
    }
}
