<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class StatisticsReport
{
    /**
     * @param list<TableStatistics> $tables largest first
     * @param array<string, bool|int|string|null> $settings server state that affects the statistics
     * @param bool|null $maintenanceIsReported whether the server reports when statistics were maintained;
     *     null when the engine has no such information
     * @param list<string> $notes scope and limitations of the metadata
     */
    public function __construct(
        public array $tables,
        public array $settings,
        public ?bool $maintenanceIsReported,
        public array $notes,
    ) {
    }
}
