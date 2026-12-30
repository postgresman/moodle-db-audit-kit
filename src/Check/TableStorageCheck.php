<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TableStorage;

final class TableStorageCheck implements AuditCheckInterface
{
    public const CODE = 'DB-005';

    private const TITLE = 'Table and index sizes';

    public function getName(): string
    {
        return self::CODE;
    }

    public function supports(AuditContext $context): bool
    {
        return true;
    }

    public function run(AuditContext $context): array
    {
        $limit = $context->configuration->audit->topTables;

        try {
            $report = $context->adapter->getTableStorage($limit);
        } catch (MetadataUnavailableException $exception) {
            return [new AuditFinding(self::CODE, Severity::Unknown, self::TITLE, $exception->getMessage())];
        }

        if ($report->tables === []) {
            return [new AuditFinding(
                self::CODE,
                Severity::Unknown,
                self::TITLE,
                'The server reported no tables. The database is empty, or the account cannot see its tables.',
            )];
        }

        return [new AuditFinding(
            code: self::CODE,
            severity: Severity::Info,
            title: self::TITLE,
            description: 'Storage of the tables listed by DB-004, which also shows their estimated rows. The sizes of different database '
                . 'engines are not directly comparable, and a large size does not prove a problem.',
            evidence: [
                'limit' => $limit,
                'notes' => $report->notes,
                'tables' => array_map(static fn (TableStorage $table): array => [
                    'schema' => $table->schema,
                    'table' => $table->table,
                    'data_bytes' => $table->dataBytes,
                    'index_bytes' => $table->indexBytes,
                    ...$table->engineDetails,
                    'total_bytes' => $table->totalBytes,
                ], $report->tables),
            ],
        )];
    }
}
