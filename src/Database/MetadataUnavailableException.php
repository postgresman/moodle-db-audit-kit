<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use RuntimeException;

/**
 * Its message is safe to display: it never contains text from the database
 * driver, which may name accounts and hosts.
 */
final class MetadataUnavailableException extends RuntimeException
{
}
