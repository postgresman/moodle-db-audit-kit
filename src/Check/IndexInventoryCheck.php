<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\IndexInfo;
use MoodleDbAuditKit\DTO\Severity;

/**
 * Describes indexes. It deliberately does not judge whether an index is needed.
 */
final class IndexInventoryCheck implements AuditCheckInterface
{
    public const CODE = 'DB-006';

    private const TITLE = 'Index inventory';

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
            $inventory = $context->adapter->getIndexes($limit);
        } catch (MetadataUnavailableException $exception) {
            return [new AuditFinding(self::CODE, Severity::Unknown, self::TITLE, $exception->getMessage())];
        }

        if ($inventory->indexes === [] && $inventory->tablesWithoutIndexes === []) {
            return [new AuditFinding(
                self::CODE,
                Severity::Unknown,
                self::TITLE,
                'The server reported no indexes. There are none, or the account cannot see the tables.',
            )];
        }

        $unusable = [];
        $hasExpressions = false;

        foreach ($inventory->indexes as $index) {
            $hasExpressions = $hasExpressions || $index->hasExpressions;

            if (!$index->usable) {
                $unusable[] = "$index->name on $index->schema.$index->table";
            }
        }

        $notes = $inventory->notes;
        $evidence = ['table_limit' => $limit];

        if ($inventory->tablesWithoutIndexes !== []) {
            $evidence['no_indexes_found_for'] = $inventory->tablesWithoutIndexes;
            $notes[] = 'A table without indexes is not necessarily a problem.';
        }

        $evidence['notes'] = $notes;

        if ($hasExpressions) {
            $evidence['privacy_warning'] = 'Index expressions and predicates in this list can contain sensitive or '
                . 'personal values. Review them before sharing this report.';
        }

        if ($inventory->indexes !== []) {
            $evidence['indexes'] = array_map(static fn (IndexInfo $index): array => [
                'schema' => $index->schema,
                'table' => $index->table,
                'index' => $index->name,
                'primary' => $index->primary,
                'unique' => $index->unique,
                'type' => $index->type,
                'key_columns' => $index->keyColumns,
                ...$index->engineDetails,
            ], $inventory->indexes);
        }

        $scope = 'This is a description only. It does not show whether an index is used, redundant or safe to drop.';

        if ($unusable !== []) {
            return [new AuditFinding(
                self::CODE,
                Severity::Warning,
                self::TITLE,
                'Some indexes are invalid or not ready, so the server does not fully use them. ' . $scope,
                ['invalid_or_not_ready' => $unusable] + $evidence,
                'Find out whether these indexes are still being built or are left over from a failed build. An index '
                . 'on a partitioned table also stays invalid until every partition has a matching attached index. '
                . 'Ask a database administrator before changing them.',
            )];
        }

        return [new AuditFinding(
            self::CODE,
            Severity::Info,
            self::TITLE,
            'Indexes of the largest tables. ' . $scope,
            $evidence,
        )];
    }
}
