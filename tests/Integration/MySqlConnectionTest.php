<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Database\DatabaseDriver;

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
}
