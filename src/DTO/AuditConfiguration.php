<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class AuditConfiguration
{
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
