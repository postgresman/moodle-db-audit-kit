<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use Closure;
use InvalidArgumentException;
use LogicException;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use PDO;
use PDOException;
use Throwable;

/**
 * Runs the adapters' metadata queries and converts their values.
 */
final class MetadataReader
{
    /** PostgreSQL reports it when lock_timeout expires. */
    private const LOCK_NOT_AVAILABLE = '55P03';

    /** Set when the connection broke during a transaction of this reader. */
    private ?ConnectionLostException $connectionLost = null;

    /**
     * @param string|null $lockTimeoutSql limits lock waits until the end of a transaction and returns a row
     */
    public function __construct(
        private readonly PDO $connection,
        private readonly ?string $lockTimeoutSql = null,
    ) {
    }

    /**
     * Returns a reader that runs every query in a transaction of its own, after the given SQL.
     *
     * A setting of the session would outlive the audit when a connection pooler hands the server
     * connection to another client. The end of the transaction always restores the previous value.
     */
    public function withLockTimeout(string $sql): self
    {
        return new self($this->connection, $sql);
    }

    /**
     * @param string $sql SQL without user input. When a limit is given it must contain ":row_limit"
     * @param array<string, string> $values bound by placeholder name
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws MetadataUnavailableException
     */
    public function rows(string $sql, ?int $limit = null, array $values = []): array
    {
        if ($limit !== null && ($limit < 1 || $limit > AuditConfiguration::MAX_TOP_TABLES)) {
            throw new InvalidArgumentException(sprintf(
                'The row limit must be between 1 and %d.',
                AuditConfiguration::MAX_TOP_TABLES,
            ));
        }

        if ($this->lockTimeoutSql === null) {
            return $this->fetch($sql, $limit, $values);
        }

        return $this->inTransaction(function () use ($sql, $limit, $values): array {
            $this->limitLockWaits();

            return $this->fetch($sql, $limit, $values);
        });
    }

    /**
     * @param Closure(): list<array<array-key, mixed>> $operation
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws MetadataUnavailableException
     */
    private function inTransaction(Closure $operation): array
    {
        // PDO reports a broken PostgreSQL connection as being in a transaction. Without this, it would
        // look like a transaction of the caller.
        if ($this->connectionLost !== null) {
            throw $this->connectionLost;
        }

        // Ending a transaction that belongs to the caller would commit or discard the caller's work,
        // and joining it would extend the lock timeout to the rest of it.
        if ($this->connection->inTransaction()) {
            throw new LogicException('Metadata cannot be read inside a transaction that was started elsewhere.');
        }

        try {
            $this->connection->beginTransaction();
            $rows = $operation();
            $this->connection->commit();

            return $rows;
        } catch (Throwable $exception) {
            $isUsable = $this->rollBackIfOpen();

            if ($exception instanceof PDOException) {
                $exception = self::unavailable($exception);
            }

            if (!$isUsable && $exception instanceof MetadataUnavailableException) {
                $exception = $this->connectionLost = new ConnectionLostException(
                    'The database connection was lost. ' . $exception->getMessage(),
                );
            }

            throw $exception;
        }
    }

    /**
     * @return bool whether the connection is still usable. The server never refuses to roll back, so a
     *     failure means that the connection is lost. The server then ends the transaction itself.
     */
    private function rollBackIfOpen(): bool
    {
        try {
            return !$this->connection->inTransaction() || $this->connection->rollBack();
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * @throws LockTimeoutException
     */
    private function limitLockWaits(): void
    {
        $reason = '';

        try {
            if ($this->fetch((string) $this->lockTimeoutSql) !== []) {
                return;
            }
        } catch (MetadataUnavailableException $exception) {
            $reason = ' ' . $exception->getMessage();
        }

        throw new LockTimeoutException('The PostgreSQL lock timeout of the audit could not be set.' . $reason);
    }

    /**
     * @param array<string, string> $values
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws MetadataUnavailableException
     */
    private function fetch(string $sql, ?int $limit = null, array $values = []): array
    {
        try {
            $statement = $this->connection->prepare($sql, $this->statementOptions());

            if ($limit !== null) {
                $statement->bindValue('row_limit', $limit, PDO::PARAM_INT);
            }

            foreach ($values as $name => $value) {
                $statement->bindValue($name, $value);
            }

            $statement->execute();
            $rows = [];

            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }

            return $rows;
        } catch (PDOException $exception) {
            throw self::unavailable($exception);
        }
    }

    /**
     * Named prepared statements belong to the server connection as well, and would be left behind in a
     * pooler. Without them the driver still sends the values separately from the SQL.
     *
     * @return array<int, bool>
     */
    private function statementOptions(): array
    {
        if ($this->lockTimeoutSql === null) {
            return [];
        }

        // The PDO::PGSQL_* constants are deprecated since PHP 8.5; Pdo\Pgsql exists since 8.4.
        $constant = class_exists('Pdo\Pgsql')
            ? 'Pdo\Pgsql::ATTR_DISABLE_PREPARES'
            : 'PDO::PGSQL_ATTR_DISABLE_PREPARES';
        $attribute = defined($constant) ? constant($constant) : null;

        return is_int($attribute) ? [$attribute => true] : [];
    }

    private static function unavailable(PDOException $exception): MetadataUnavailableException
    {
        $state = $exception->errorInfo[0] ?? null;

        if ($state === self::LOCK_NOT_AVAILABLE) {
            return new MetadataUnavailableException(
                'A table is locked by another session, and waiting for it took too long '
                . '(SQLSTATE ' . self::LOCK_NOT_AVAILABLE . '). Repeat the audit when the lock is released.',
            );
        }

        return new MetadataUnavailableException(sprintf(
            'The server did not answer a metadata query%s.',
            is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 ? " (SQLSTATE $state)" : '',
        ));
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws MetadataUnavailableException
     */
    public function row(string $sql): array
    {
        return $this->rows($sql)[0]
            ?? throw new MetadataUnavailableException('The server returned no metadata.');
    }

    /**
     * Reads flags that are only additional evidence. If the server does not report them they are
     * null, so that this does not discard the results they accompany.
     *
     * @param non-empty-list<string> $names expected column names
     *
     * @return array<string, bool|null>
     */
    public function optionalFlags(string $sql, array $names): array
    {
        $row = $this->optionalRow($sql);
        $flags = [];

        foreach ($names as $name) {
            $flags[$name] = self::toNullableBool($row[$name] ?? null);
        }

        return $flags;
    }

    /**
     * Reads additional evidence whose absence must not discard the results it accompanies. Callers
     * have to report missing values as unknown.
     *
     * @return array<array-key, mixed> empty when the server does not report it
     *
     * @throws ConnectionLostException because the audit cannot be completed then
     */
    public function optionalRow(string $sql): array
    {
        try {
            return $this->rows($sql)[0] ?? [];
        } catch (ConnectionLostException $exception) {
            throw $exception;
        } catch (MetadataUnavailableException) {
            return [];
        }
    }

    /**
     * @param non-empty-list<string> $values
     *
     * @return non-empty-array<string, string> values keyed by placeholder name
     */
    public static function placeholders(array $values): array
    {
        $placeholders = [];

        foreach ($values as $position => $value) {
            $placeholders['value_' . $position] = $value;
        }

        return $placeholders;
    }

    /**
     * Identifies the object that a row belongs to. Names can contain any bytes, so the key keeps the
     * type and length of every part.
     *
     * @param array<array-key, mixed> $row
     */
    public static function groupKey(array $row, string ...$columns): string
    {
        return serialize(array_map(
            static fn (string $column): ?string => is_scalar($row[$column] ?? null) ? (string) $row[$column] : null,
            array_values($columns),
        ));
    }

    /**
     * Drivers return large and DECIMAL numbers as strings.
     */
    public static function toInt(mixed $value): ?int
    {
        $integer = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $integer === false ? null : $integer;
    }

    public static function toString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * For values whose absence must stay visible.
     */
    public static function toNullableString(mixed $value): ?string
    {
        $string = self::toString($value);

        return $string === '' ? null : $string;
    }

    public static function toNullableBool(mixed $value): ?bool
    {
        return $value === null ? null : self::toBool($value);
    }

    public static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't'], true);
    }
}
