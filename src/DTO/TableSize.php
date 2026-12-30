<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

/**
 * Null means that the server did not report the value.
 */
final readonly class TableSize
{
    /**
     * @param int|null $estimatedRows an estimate, never an exact count
     */
    public function __construct(
        public string $schema,
        public string $table,
        public ?int $estimatedRows,
        public ?int $totalBytes,
        public ?int $dataBytes,
        public ?int $indexBytes,
    ) {
    }
}
