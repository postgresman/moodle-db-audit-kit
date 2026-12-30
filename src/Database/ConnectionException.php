<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use RuntimeException;

/**
 * Its message is safe to display: it never contains the database password.
 */
final class ConnectionException extends RuntimeException
{
}
