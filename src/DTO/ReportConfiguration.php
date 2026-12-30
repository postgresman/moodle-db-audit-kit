<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class ReportConfiguration
{
    public function __construct(
        public string $format,
        public string $output,
    ) {
    }
}
