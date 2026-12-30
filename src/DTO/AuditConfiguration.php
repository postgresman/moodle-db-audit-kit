<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class AuditConfiguration
{
    public const MAX_TOP_TABLES = 1000;

    /**
     * @param int $timeout seconds
     */
    public function __construct(
        public string $profile,
        public int $timeout,
        public int $topTables,
    ) {
    }
}
