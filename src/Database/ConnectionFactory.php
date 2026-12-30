<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use Closure;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use PDO;
use PDOException;
use SensitiveParameter;

/**
 * Opens PDO connections.
 *
 * Connections are NOT read-only by themselves: only the privileges of the
 * database account can enforce that. See docs/security.md.
 */
final class ConnectionFactory
{
    /** @var list<string> */
    private readonly array $availableDrivers;

    /** @var Closure(string, string, string, array<int, mixed>): PDO */
    private readonly Closure $connector;

    /**
     * @param list<string>|null $availableDrivers installed PDO drivers; detected when null
     * @param (Closure(string, string, string, array<int, mixed>): PDO)|null $connector opens the connection
     *     from a DSN, username, password and PDO options; defaults to the PDO constructor
     */
    public function __construct(?array $availableDrivers = null, ?Closure $connector = null)
    {
        $this->availableDrivers = $availableDrivers
            ?? array_values(array_filter(PDO::getAvailableDrivers(), is_string(...)));
        $this->connector = $connector ?? static fn (
            string $dsn,
            string $username,
            #[SensitiveParameter]
            string $password,
            array $options,
        ): PDO => new PDO($dsn, $username, $password, $options);
    }

    /**
     * @throws ConnectionException
     */
    public function create(DatabaseConfiguration $configuration, int $timeoutSeconds): PDO
    {
        $driver = DatabaseDriver::tryFrom($configuration->driver);

        if ($driver === null) {
            throw new ConnectionException(sprintf(
                'Unsupported database driver "%s". Supported drivers: %s.',
                $configuration->driver,
                implode(', ', DatabaseDriver::names()),
            ));
        }

        if (!in_array($driver->value, $this->availableDrivers, true)) {
            throw new ConnectionException(sprintf(
                'The PHP extension "pdo_%s" is not installed or enabled. It is required for the "%s" driver.',
                $driver->value,
                $driver->value,
            ));
        }

        $dsn = $this->buildDsn($driver, $configuration);

        try {
            return ($this->connector)(
                $dsn,
                $configuration->username,
                $configuration->password->reveal(),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    // Both supported drivers treat this as the connection timeout.
                    PDO::ATTR_TIMEOUT => $timeoutSeconds,
                ],
            );
        } catch (PDOException $exception) {
            // The original exception is deliberately not chained: its message is
            // not redacted and would be printed with the previous exceptions.
            throw new ConnectionException(sprintf(
                'Could not connect to the %s database "%s" at %s:%d: %s',
                $driver->value,
                $configuration->database,
                $configuration->host,
                $configuration->port,
                $configuration->password->redactFrom($exception->getMessage()),
            ));
        }
    }

    private function buildDsn(DatabaseDriver $driver, DatabaseConfiguration $configuration): string
    {
        // PDO has no escaping for DSN values, so anything that could start
        // another DSN parameter is refused, even if validation was bypassed.
        foreach (['host' => $configuration->host, 'database' => $configuration->database] as $field => $value) {
            if (preg_match('/[\s;=\'"\\\\\x00-\x1F]/', $value) === 1) {
                throw new ConnectionException(sprintf(
                    'The database configuration value "%s" contains characters that are not allowed in a DSN.',
                    $field,
                ));
            }
        }

        $dsn = sprintf(
            '%s:host=%s;port=%d;dbname=%s',
            $driver->value,
            $configuration->host,
            $configuration->port,
            $configuration->database,
        );

        return $driver === DatabaseDriver::MySql ? $dsn . ';charset=utf8mb4' : $dsn;
    }
}
