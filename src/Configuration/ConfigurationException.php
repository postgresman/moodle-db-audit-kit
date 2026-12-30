<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Configuration;

use RuntimeException;

/**
 * Its message is safe to display: it never contains rejected values, because a
 * misplaced password could be one of them.
 */
final class ConfigurationException extends RuntimeException
{
    /**
     * @param non-empty-list<string> $errors
     */
    public static function fromErrors(array $errors): self
    {
        return new self("Invalid configuration:\n  - " . implode("\n  - ", $errors));
    }
}
