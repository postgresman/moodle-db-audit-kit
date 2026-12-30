<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class LargestTables
{
    /**
     * @param list<TableSize> $tables largest first
     * @param string $rowEstimateSource where the row estimates come from
     * @param string $measurement what the engine includes in the sizes
     */
    public function __construct(
        public array $tables,
        public string $rowEstimateSource,
        public string $measurement,
    ) {
    }
}
