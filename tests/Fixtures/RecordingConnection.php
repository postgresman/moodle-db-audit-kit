<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Fixtures;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Assert;

/**
 * PDO double: answers queries by a fragment of their SQL and records them.
 */
final class RecordingConnection extends PDO
{
    /** @var list<string> */
    public array $queries = [];

    /** @var list<string> */
    public array $lockTimeoutQueries = [];

    /** @var list<string> transaction boundaries, and "query" or "lock timeout", in order */
    public array $events = [];

    private bool $inTransaction = false;

    /** Set by a response of connectionLost(). PDO then keeps reporting a transaction, like pdo_pgsql. */
    public bool $lost = false;

    /** @var list<array{int|string, mixed, int}> */
    public array $boundValues = [];

    /**
     * @param array<string, list<array<string, mixed>>|PDOException> $responses keyed by SQL fragment
     * @param list<array<string, mixed>>|PDOException $lockTimeout response to setting the lock timeout
     */
    public function __construct(
        private readonly array $responses,
        private readonly array|PDOException $lockTimeout = [['lock_timeout' => '2s']],
    ) {
        // Deliberately does not open a connection.
    }

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        if (str_starts_with($query, 'SELECT set_config(')) {
            $this->lockTimeoutQueries[] = $query;
            $this->events[] = 'lock timeout';

            return $this->statement($this->lockTimeout);
        }

        $this->queries[] = $query;
        $this->events[] = 'query';

        foreach ($this->responses as $fragment => $response) {
            if (str_contains($query, $fragment)) {
                return $this->statement($response);
            }
        }

        Assert::fail('Unexpected query: ' . $query);
    }

    public function beginTransaction(): bool
    {
        Assert::assertFalse($this->inTransaction);
        $this->events[] = 'begin';
        $this->inTransaction = true;

        return $this->lost ? throw self::connectionLost() : true;
    }

    public function commit(): bool
    {
        $this->events[] = 'commit';
        $this->inTransaction = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->events[] = 'rollback';

        if ($this->lost) {
            throw new PDOException('Rollback failed for secret_user@secret_host');
        }

        $this->inTransaction = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    /**
     * @param list<array<string, mixed>>|PDOException $response
     */
    private function statement(array|PDOException $response): PDOStatement
    {
        return new class ($this, $response) extends PDOStatement {
            /**
             * @param list<array<string, mixed>>|PDOException $response
             */
            public function __construct(
                private readonly RecordingConnection $connection,
                private readonly array|PDOException $response,
            ) {
            }

            public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
            {
                $this->connection->boundValues[] = [$param, $value, $type];

                return true;
            }

            /**
             * @param array<array-key, mixed>|null $params
             */
            public function execute(?array $params = null): bool
            {
                if ($this->response instanceof PDOException) {
                    $this->connection->lost = ($this->response->errorInfo[0] ?? null) === 'HY000';

                    throw $this->response;
                }

                return true;
            }

            /**
             * @return list<array<string, mixed>>
             */
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return is_array($this->response) ? $this->response : [];
            }
        };
    }

    public static function connectionLost(): PDOException
    {
        $exception = new PDOException('Server closed the connection of secret_user@secret_host');
        $exception->errorInfo = ['HY000', 7, 'Server closed the connection of secret_user@secret_host'];

        return $exception;
    }

    public static function denied(): PDOException
    {
        $exception = new PDOException('Access denied for user secret_user@secret_host');
        $exception->errorInfo = ['42000', 1142, 'Access denied for user secret_user@secret_host'];

        return $exception;
    }
}
