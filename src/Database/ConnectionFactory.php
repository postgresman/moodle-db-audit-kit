<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use Closure;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\DTO\TlsMode;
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
        $tlsOptions = $driver === DatabaseDriver::MySql && $configuration->tls !== null
            ? $this->mySqlTlsOptions($configuration->tls)
            : [];

        try {
            $connection = ($this->connector)(
                $dsn,
                $configuration->username,
                $configuration->password->reveal(),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    // Both supported drivers treat this as the connection timeout.
                    PDO::ATTR_TIMEOUT => $timeoutSeconds,
                ] + $tlsOptions,
            );
        } catch (PDOException $exception) {
            // The original exception is deliberately not chained: its message is
            // not redacted and would be printed with the previous exceptions.
            $message = $configuration->password->redactFrom($exception->getMessage());

            throw new ConnectionException(sprintf(
                'Could not connect to the %s database "%s" at %s:%d%s: %s',
                $driver->value,
                $configuration->database,
                $configuration->host,
                $configuration->port,
                $configuration->tls === null ? '' : ' using TLS',
                $configuration->tls === null ? $message : $configuration->tls->redactFrom($message),
            ));
        }

        if ($tlsOptions !== []) {
            $this->assertMySqlSessionIsEncrypted($connection);
        }

        return $connection;
    }

    private function buildDsn(DatabaseDriver $driver, DatabaseConfiguration $configuration): string
    {
        $tls = $configuration->tls;
        $values = [
            'host' => $configuration->host,
            'database' => $configuration->database,
            'tls.ca' => $tls?->ca,
            'tls.cert' => $tls?->cert,
            'tls.key' => $tls?->key,
        ];

        // PDO has no escaping for DSN values, so anything that could start
        // another DSN parameter is refused, even if validation was bypassed.
        foreach ($values as $field => $value) {
            if ($value !== null && preg_match('/[\s;=\'"\\\\\x00-\x1F]/', $value) === 1) {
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

        if ($driver === DatabaseDriver::MySql) {
            return $dsn . ';charset=utf8mb4';
        }

        return $tls === null ? $dsn : $dsn . $this->postgreSqlTlsParameters($tls);
    }

    private function postgreSqlTlsParameters(TlsConfiguration $tls): string
    {
        // libpq prefers GSSAPI encryption over TLS when both are possible, whatever the
        // sslmode, so it is disabled to get the TLS connection that was asked for.
        $parameters = ';sslmode=' . $tls->mode->value . ';gssencmode=disable';

        foreach (['sslrootcert' => $tls->ca, 'sslcert' => $tls->cert, 'sslkey' => $tls->key] as $name => $path) {
            if ($path !== null) {
                $parameters .= ";$name=$path";
            }
        }

        return $parameters;
    }

    /**
     * @return non-empty-array<int, mixed>
     *
     * @throws ConnectionException when the installed driver lacks an option
     */
    private function mySqlTlsOptions(TlsConfiguration $tls): array
    {
        if ($tls->mode === TlsMode::VerifyCa) {
            throw new ConnectionException('The PHP MySQL driver does not support the TLS mode "verify-ca".');
        }

        if ($tls->mode === TlsMode::VerifyFull && $tls->ca === null) {
            throw new ConnectionException('The TLS mode "verify-full" requires a CA certificate.');
        }

        $options = [
            $this->mySqlTlsAttribute('VERIFY_SERVER_CERT') => $tls->mode === TlsMode::VerifyFull,
        ];

        // The option above does not enable TLS by itself. One of the options below must be
        // present, or the driver silently connects without encryption.
        if ($tls->ca !== null) {
            $options[$this->mySqlTlsAttribute('CA')] = $tls->ca;
        } else {
            $options[$this->mySqlTlsAttribute('CIPHER')] = 'DEFAULT';
        }

        if ($tls->cert !== null && $tls->key !== null) {
            $options[$this->mySqlTlsAttribute('CERT')] = $tls->cert;
            $options[$this->mySqlTlsAttribute('KEY')] = $tls->key;
        }

        return $options;
    }

    private function mySqlTlsAttribute(string $name): int
    {
        // The PDO::MYSQL_* constants are deprecated since PHP 8.5; Pdo\Mysql exists since 8.4.
        $constant = (class_exists('Pdo\Mysql') ? 'Pdo\Mysql::ATTR_SSL_' : 'PDO::MYSQL_ATTR_SSL_') . $name;
        $attribute = defined($constant) ? constant($constant) : null;

        if (!is_int($attribute)) {
            throw new ConnectionException(sprintf(
                'The installed PHP MySQL driver does not support the TLS option "%s".',
                $name,
            ));
        }

        return $attribute;
    }

    /**
     * libpq refuses to connect without the requested TLS mode. The MySQL driver gives no
     * such guarantee, so the server is asked.
     */
    private function assertMySqlSessionIsEncrypted(PDO $connection): void
    {
        try {
            $rows = (new MetadataReader($connection))->rows("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        } catch (MetadataUnavailableException) {
            $rows = [];
        }

        if (MetadataReader::toString($rows[0]['Value'] ?? null) === '') {
            throw new ConnectionException(
                'TLS was requested, but the server did not confirm that the connection is encrypted.',
            );
        }
    }
}
