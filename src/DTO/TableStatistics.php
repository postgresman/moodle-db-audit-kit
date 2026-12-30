<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class TableStatistics
{
    /**
     * @param array<string, int|string|null> $values engine-specific statistics; null means unknown
     */
    public function __construct(
        public string $schema,
        public string $table,
        public array $values,
    ) {
    }
}
