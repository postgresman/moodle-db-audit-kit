<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

/**
 * Process exit codes specific to this application. 0 and 1 keep their usual
 * meaning (success, unexpected failure).
 */
final class ExitCode
{
    public const INVALID_CONFIGURATION = 2;
    public const CONNECTION_FAILED = 3;
    /** The requested functionality is not implemented or could not be carried out. */
    public const NOT_IMPLEMENTED = 4;
}
