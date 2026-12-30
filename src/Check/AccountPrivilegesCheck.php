<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;

/**
 * Never returns "pass": metadata can reveal write access, but cannot prove that
 * an account has none.
 */
final class AccountPrivilegesCheck implements AuditCheckInterface
{
    public const CODE = 'ACC-001';

    private const TITLE = 'Account write privileges';

    private const RECOMMENDATION = 'Use a dedicated account with only the read privileges it needs. '
        . 'See docs/security.md.';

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
            $access = $context->adapter->inspectAccess();
        } catch (MetadataUnavailableException $exception) {
            return [new AuditFinding(
                self::CODE,
                Severity::Unknown,
                self::TITLE,
                'The privileges of the account could not be inspected. ' . $exception->getMessage(),
                [],
                self::RECOMMENDATION,
            )];
        }

        [$severity, $description] = match (true) {
            $access->writePrivileges !== [] => [
                Severity::Warning,
                'The account holds privileges that allow changes.',
            ],
            $access->uncertainties !== [] => [
                Severity::Unknown,
                'No definite write privileges were found, but the inspection is inconclusive.',
            ],
            default => [
                Severity::Info,
                'No write privileges were found in the inspected metadata. This is not a guarantee '
                . 'that the account is read-only.',
            ],
        };

        return [new AuditFinding(
            code: self::CODE,
            severity: $severity,
            title: self::TITLE,
            description: $description,
            evidence: array_filter([
                'write_privileges' => $access->writePrivileges,
                'uncertainties' => $access->uncertainties,
                'not_inspected' => $access->notInspected,
                'read_only_flags' => $access->readOnlyFlags,
                'read_only_flags_note' => 'Server and session flags are not proof of missing privileges.',
            ], static fn (array|string $value): bool => $value !== []),
            recommendation: $severity === Severity::Info ? null : self::RECOMMENDATION,
        )];
    }
}
