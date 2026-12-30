<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;

final class DatabaseSizeCheck implements AuditCheckInterface
{
    public const CODE = 'DB-003';

    private const TITLE = 'Database size';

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
        try {
            $size = $context->adapter->getDatabaseSize();
        } catch (MetadataUnavailableException $exception) {
            return [new AuditFinding(self::CODE, Severity::Unknown, self::TITLE, $exception->getMessage())];
        }

        return [new AuditFinding(
            code: self::CODE,
            severity: Severity::Info,
            title: self::TITLE,
            description: 'Size reported by database metadata. Size alone does not indicate query performance '
                . 'or database health.',
            evidence: array_filter([
                'total_bytes' => $size->totalBytes,
                'data_bytes' => $size->dataBytes,
                'index_bytes' => $size->indexBytes,
                'measurement' => $size->measurement,
            ], static fn (int|string|null $value): bool => $value !== null),
        )];
    }
}
