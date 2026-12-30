<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

/**
 * Null means that the server did not report the value.
 */
final readonly class TableStorage
{
    /**
     * @param array<string, bool|int|string|null> $engineDetails values that only this engine reports
     */
    public function __construct(
        public string $schema,
        public string $table,
        public ?int $dataBytes,
        public ?int $indexBytes,
        public ?int $totalBytes,
        public array $engineDetails,
    ) {
    }
}
