<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

/**
 * The connection works, but the time to wait for locks could not be limited.
 */
final class LockTimeoutException extends MetadataUnavailableException
{
}
