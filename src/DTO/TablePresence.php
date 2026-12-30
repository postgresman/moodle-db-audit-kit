<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

enum TablePresence: string
{
    case Present = 'present';
    case Missing = 'missing';

    /** Not visible to the account: missing or inaccessible. */
    case Unknown = 'unknown';
}
