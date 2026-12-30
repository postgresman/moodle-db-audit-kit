<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Database\DatabaseDriver;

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
}
