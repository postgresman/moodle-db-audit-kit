<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Database\ConnectionException;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\Support\Secret;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Connects to a real database described by AUDIT_TEST_<PREFIX>_HOST, _PORT,
 * _DATABASE, _USERNAME and _PASSWORD. Skipped when any of them is missing.
 * The Docker Compose "php" service sets them all.
 */
abstract class ConnectionTestCase extends TestCase
{
    abstract protected function driver(): DatabaseDriver;

    abstract protected function environmentPrefix(): string;

    abstract protected function minimumServerVersion(): string;

    public function testConnectsToSupportedServer(): void
    {
        $connection = (new ConnectionFactory())->create(
            $this->configuration($this->environment('PASSWORD')),
            5,
        );
        $version = $connection->getAttribute(PDO::ATTR_SERVER_VERSION);

        self::assertSame($this->driver()->value, $connection->getAttribute(PDO::ATTR_DRIVER_NAME));
        self::assertIsString($version);
        self::assertTrue(
            version_compare($version, $this->minimumServerVersion(), '>='),
            "Unsupported server version: $version",
        );
    }

    public function testWrongPasswordFailsWithoutRevealingIt(): void
    {
        $wrongPassword = 'wrong-S3cr3t-do-not-leak';

        try {
            (new ConnectionFactory())->create($this->configuration($wrongPassword), 5);
            self::fail('The connection should have been refused.');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Could not connect', $exception->getMessage());
            self::assertStringNotContainsString($wrongPassword, (string) $exception);
        }
    }

    private function configuration(string $password): DatabaseConfiguration
    {
        return new DatabaseConfiguration(
            driver: $this->driver()->value,
            host: $this->environment('HOST'),
            port: (int) $this->environment('PORT'),
            database: $this->environment('DATABASE'),
            username: $this->environment('USERNAME'),
            password: new Secret($password),
            prefix: 'mdl_',
        );
    }

    private function environment(string $name): string
    {
        $variable = sprintf('AUDIT_TEST_%s_%s', $this->environmentPrefix(), $name);
        $value = getenv($variable);

        if ($value === false || $value === '') {
            self::markTestSkipped(sprintf('Environment variable %s is not set.', $variable));
        }

        return $value;
    }
}
