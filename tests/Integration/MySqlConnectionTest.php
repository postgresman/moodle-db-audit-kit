<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Database\DatabaseDriver;
use PDO;

final class MySqlConnectionTest extends ConnectionTestCase
{
    protected function driver(): DatabaseDriver
    {
        return DatabaseDriver::MySql;
    }

    protected function environmentPrefix(): string
    {
        return 'MYSQL';
    }

    protected function minimumServerVersion(): string
    {
        return '8.0';
    }

    protected function isEncrypted(PDO $connection): bool
    {
        $statement = $connection->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        self::assertNotFalse($statement);

        return !in_array($statement->fetchColumn(1), ['', false, null], true);
    }
}
