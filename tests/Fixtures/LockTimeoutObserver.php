<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Fixtures;

use PDO;
use PDOStatement;

/**
 * Real PostgreSQL connection that notes which lock timeout is in effect when a metadata query is sent.
 */
final class LockTimeoutObserver extends PDO
{
    /** @var list<string> milliseconds */
    public array $observed = [];

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (!str_contains($query, "set_config(")) {
            $this->observed[] = $this->lockTimeout();
        }

        return parent::prepare($query, $options);
    }

    public function lockTimeout(): string
    {
        $result = $this->query("SELECT setting FROM pg_settings WHERE name = 'lock_timeout'");
        $value = $result === false ? null : $result->fetchColumn();

        return is_scalar($value) ? (string) $value : '';
    }
}
