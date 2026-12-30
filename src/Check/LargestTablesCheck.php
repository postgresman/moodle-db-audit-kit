<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TableSize;

final class LargestTablesCheck implements AuditCheckInterface
{
    public const CODE = 'DB-004';

    private const TITLE = 'Largest tables';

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
            $result = $context->adapter->getLargestTables($limit);
        } catch (MetadataUnavailableException $exception) {
            return [new AuditFinding(self::CODE, Severity::Unknown, self::TITLE, $exception->getMessage())];
        }

        if ($result->tables === []) {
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
            description: 'Largest tables by total size. Row numbers are estimates, not exact counts. '
                . 'Size or row estimates alone do not prove that a table is a performance problem.',
            evidence: [
                'limit' => $limit,
                'row_estimate_source' => $result->rowEstimateSource,
                'measurement' => $result->measurement,
                'tables' => array_map(static fn (TableSize $table): array => [
                    'schema' => $table->schema,
                    'table' => $table->table,
                    'estimated_rows' => $table->estimatedRows,
                    'total_bytes' => $table->totalBytes,
                    'data_bytes' => $table->dataBytes,
                    'index_bytes' => $table->indexBytes,
                ], $result->tables),
            ],
        )];
    }
}
