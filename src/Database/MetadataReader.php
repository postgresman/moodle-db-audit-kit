<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use InvalidArgumentException;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use PDO;
use PDOException;

/**
 * Runs the adapters' metadata queries and converts their values.
 */
final class MetadataReader
{
    public function __construct(private readonly PDO $connection)
    {
    }

    /**
     * @param string $sql constant SQL. When a limit is given it must contain ":row_limit"
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws MetadataUnavailableException
     */
    public function rows(string $sql, ?int $limit = null): array
    {
        if ($limit !== null && ($limit < 1 || $limit > AuditConfiguration::MAX_TOP_TABLES)) {
            throw new InvalidArgumentException(sprintf(
                'The row limit must be between 1 and %d.',
                AuditConfiguration::MAX_TOP_TABLES,
            ));
        }

        try {
            $statement = $this->connection->prepare($sql);

            if ($limit !== null) {
                $statement->bindValue('row_limit', $limit, PDO::PARAM_INT);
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
            $state = $exception->errorInfo[0] ?? null;

            throw new MetadataUnavailableException(sprintf(
                'The server did not answer a metadata query%s.',
                is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 ? " (SQLSTATE $state)" : '',
            ));
        }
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

    public static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't'], true);
    }
}
