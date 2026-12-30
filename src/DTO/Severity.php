<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

enum Severity: string
{
    case Critical = 'critical';
    case Warning = 'warning';
    case Info = 'info';
    case Pass = 'pass';
    case Unknown = 'unknown';
}
