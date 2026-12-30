<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\Configuration;

/**
 * Connects to the configured database and prepares what the checks need.
 */
final class AuditContextFactory
{
    public function __construct(private readonly ConnectionFactory $connectionFactory)
    {
    }

    /**
     * @throws ConnectionException
     */
    public function create(Configuration $configuration): AuditContext
    {
        // The connection factory rejects unsupported drivers, so from() cannot fail afterwards.
        $connection = $this->connectionFactory->create($configuration->database, $configuration->audit->timeout);
        $driver = DatabaseDriver::from($configuration->database->driver);
        $reader = new MetadataReader($connection);

        return new AuditContext(
            connection: $connection,
            driver: $driver,
            adapter: match ($driver) {
                DatabaseDriver::MySql => new MySqlAdapter($reader),
                DatabaseDriver::PostgreSql => new PostgreSqlAdapter($reader),
            },
            configuration: $configuration,
            tablePrefix: $configuration->database->prefix,
        );
    }
}
