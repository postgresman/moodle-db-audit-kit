<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class Configuration
{
    public function __construct(
        public DatabaseConfiguration $database,
        public AuditConfiguration $audit,
        public ReportConfiguration $report,
    ) {
    }
}
