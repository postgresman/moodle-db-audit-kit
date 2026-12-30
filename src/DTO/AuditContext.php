<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

use MoodleDbAuditKit\Contracts\DatabaseAdapterInterface;
use MoodleDbAuditKit\Database\DatabaseDriver;
use PDO;

/**
 * Everything a check needs to run.
 */
final readonly class AuditContext
{
    /**
     * @param string|null $databaseVersion null until the server version has been detected
     * @param string $tablePrefix validated Moodle table prefix; may be empty
     */
    public function __construct(
        public PDO $connection,
        public DatabaseDriver $driver,
        public DatabaseAdapterInterface $adapter,
        public Configuration $configuration,
        public string $tablePrefix,
        public ?string $databaseVersion = null,
    ) {
    }
}
