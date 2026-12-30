<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;

final class ConnectionCheck implements AuditCheckInterface
{
    public const CODE = 'DB-001';

    private const TITLE = 'Database connection';

    public function getName(): string
    {
        return self::CODE;
    }

    public function supports(AuditContext $context): bool
    {
        return true;
    }

    public function run(AuditContext $context): array
    {
        try {
            $context->adapter->ping();
        } catch (MetadataUnavailableException) {
            return [self::connectionFailed($context->driver->value)];
        }

        return [new AuditFinding(
            code: self::CODE,
            severity: Severity::Pass,
            title: self::TITLE,
            description: 'The connection is established and answers queries. '
                . 'This does not show whether the account is read-only.',
            evidence: ['driver' => $context->driver->value],
        )];
    }

    /**
     * Also used when there is no connection, and therefore no context to run with.
     */
    public static function connectionFailed(string $driver): AuditFinding
    {
        return new AuditFinding(
            code: self::CODE,
            severity: Severity::Critical,
            title: self::TITLE,
            description: 'The configured database connection could not be established or is not usable.',
            evidence: ['driver' => $driver],
            recommendation: 'Run the connection:test command with the same configuration to see the reason.',
        );
    }
}
