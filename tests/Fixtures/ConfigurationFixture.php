<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Fixtures;

use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\Support\Secret;

final class ConfigurationFixture
{
    public const PASSWORD = 'S3cr3t-do-not-leak';

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function data(): array
    {
        return [
            'database' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'moodle',
                'username' => 'moodle_audit',
                'password_env' => 'MOODLE_DB_PASSWORD',
                'prefix' => 'mdl_',
            ],
            'audit' => ['profile' => 'free', 'timeout' => 5, 'top_tables' => 20],
            'report' => ['format' => 'html', 'output' => './reports/audit.html'],
        ];
    }

    public static function database(
        string $driver = 'mysql',
        string $host = '127.0.0.1',
        int $port = 3306,
        string $database = 'moodle',
        ?TlsConfiguration $tls = null,
    ): DatabaseConfiguration {
        return new DatabaseConfiguration(
            driver: $driver,
            host: $host,
            port: $port,
            database: $database,
            username: 'moodle_audit',
            password: new Secret(self::PASSWORD),
            prefix: 'mdl_',
            tls: $tls,
        );
    }
}
