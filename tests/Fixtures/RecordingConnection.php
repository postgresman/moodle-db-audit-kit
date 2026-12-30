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

    /** @var list<array{int|string, mixed, int}> */
    public array $boundValues = [];

    /**
     * @param array<string, list<array<string, mixed>>|PDOException> $responses keyed by SQL fragment
     */
    public function __construct(private readonly array $responses)
    {
        // Deliberately does not open a connection.
    }

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        $this->queries[] = $query;

        foreach ($this->responses as $fragment => $response) {
            if (str_contains($query, $fragment)) {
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
        }

        Assert::fail('Unexpected query: ' . $query);
    }

    public static function denied(): PDOException
    {
        $exception = new PDOException('Access denied for user secret_user@secret_host');
        $exception->errorInfo = ['42000', 1142, 'Access denied for user secret_user@secret_host'];

        return $exception;
    }
}
