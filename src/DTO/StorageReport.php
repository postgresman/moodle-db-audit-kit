<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class StorageReport
{
    /**
     * @param list<TableStorage> $tables largest first
     * @param list<string> $notes what the engine includes in the values
     */
    public function __construct(
        public array $tables,
        public array $notes,
    ) {
    }
}
