<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

/**
 * The connection was established, but broke while metadata was read. It cannot be used again.
 */
final class ConnectionLostException extends MetadataUnavailableException
{
}
