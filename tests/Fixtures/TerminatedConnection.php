<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Fixtures;

use Closure;
use PDO;
use PDOStatement;

/**
 * Real PostgreSQL connection that is terminated just before a certain query is sent, inside the
 * transaction of that query.
 */
final class TerminatedConnection extends PDO
{
    public string $fragment = '';

    /** @var (Closure(string): void)|null ends the server process with the given ID */
    public ?Closure $terminate = null;

    /** @var list<string>|null what is sent from the terminated query on */
    public ?array $sent = null;

    public function beginTransaction(): bool
    {
        $this->note('begin');

        return parent::beginTransaction();
    }

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->sent === null && $this->terminate !== null && str_contains($query, $this->fragment)) {
            $result = $this->query('SELECT pg_backend_pid()');
            $backend = $result === false ? null : $result->fetchColumn();
            ($this->terminate)(is_scalar($backend) ? (string) $backend : '');
            $this->sent = [];
        }

        $this->note('query');

        return parent::prepare($query, $options);
    }

    private function note(string $operation): void
    {
        if ($this->sent !== null) {
            $this->sent[] = $operation;
        }
    }
}
