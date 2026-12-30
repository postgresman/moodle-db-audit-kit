<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\DTO\TlsMode;
use PDO;

final class PostgreSqlConnectionTest extends ConnectionTestCase
{
    protected function driver(): DatabaseDriver
    {
        return DatabaseDriver::PostgreSql;
    }

    protected function environmentPrefix(): string
    {
        return 'PGSQL';
    }

    protected function minimumServerVersion(): string
    {
        return '15';
    }

    public function testVerifyCaAcceptsCertificateOfAnotherHost(): void
    {
        $connection = $this->connectWithTls(
            new TlsConfiguration(TlsMode::VerifyCa, $this->globalEnvironment('AUDIT_TEST_TLS_CA')),
            gethostbyname($this->globalEnvironment('AUDIT_TEST_PGSQL_HOST')),
        );

        self::assertTrue($this->isEncrypted($connection));
    }

    protected function isEncrypted(PDO $connection): bool
    {
        $statement = $connection->query(
            "SELECT CASE WHEN ssl THEN 'yes' ELSE 'no' END FROM pg_stat_ssl WHERE pid = pg_backend_pid()",
        );
        self::assertNotFalse($statement);

        return $statement->fetchColumn() === 'yes';
    }
}
