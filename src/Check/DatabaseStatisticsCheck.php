<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TableStatistics;

final class DatabaseStatisticsCheck implements AuditCheckInterface
{
    public const CODE = 'DB-007';

    private const TITLE = 'Database statistics';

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
            $report = $context->adapter->getStatistics($limit);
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

        // Without maintenance history the estimates are the only result.
        $isConclusive = $report->maintenanceIsReported ?? $this->hasEstimates($report->tables);

        return [new AuditFinding(
            code: self::CODE,
            severity: $isConclusive ? Severity::Info : Severity::Unknown,
            title: self::TITLE,
            description: match (true) {
                $report->maintenanceIsReported === true => 'Statistics and recorded maintenance of the largest '
                    . 'tables. They are indicators for further investigation, not proof of a problem or of good '
                    . 'performance.',
                $report->maintenanceIsReported === false => 'Estimates for the largest tables are listed, but it '
                    . 'cannot be determined from the available metadata when table statistics were last maintained.',
                $isConclusive => 'Estimates for the largest tables. They are indicators for further investigation, '
                    . 'not proof of a problem or of good performance. This database engine does not report when '
                    . 'table statistics were last maintained.',
                default => 'The server lists tables, but reports no estimates for them.',
            },
            evidence: [
                'limit' => $limit,
                ...($report->maintenanceIsReported === null ? ['maintenance_history' => 'not available'] : []),
                'settings' => $report->settings,
                'notes' => $report->notes,
                'tables' => array_map(static fn (TableStatistics $table): array => [
                    'schema' => $table->schema,
                    'table' => $table->table,
                    ...$table->values,
                ], $report->tables),
            ],
        )];
    }

    /**
     * @param list<TableStatistics> $tables
     */
    private function hasEstimates(array $tables): bool
    {
        foreach ($tables as $table) {
            if (array_filter($table->values, is_int(...)) !== []) {
                return true;
            }
        }

        return false;
    }
}
