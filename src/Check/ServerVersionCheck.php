<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Check;

use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;

final class ServerVersionCheck implements AuditCheckInterface
{
    public const CODE = 'DB-002';

    private const TITLE = 'Database engine and version';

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
            $server = $context->adapter->getServerInfo();
        } catch (MetadataUnavailableException $exception) {
            return [$this->finding(Severity::Unknown, $exception->getMessage(), [])];
        }

        $expectedEngine = $context->driver->engineName();
        $minimumVersion = $context->driver->minimumVersion();
        $version = $server->numericVersion();
        $evidence = ['engine' => $server->engine ?? 'unrecognized', 'version' => $server->reportedVersion];
        $recommendation = sprintf('Use %s %s or newer.', $expectedEngine, $minimumVersion);

        if ($server->engine === null || $version === null) {
            return [$this->finding(
                Severity::Unknown,
                'The server did not identify itself as a known engine and version. Other results may be unreliable.',
                $evidence,
            )];
        }

        if ($server->engine !== $expectedEngine) {
            return [$this->finding(
                Severity::Warning,
                sprintf('The server is %s, which is not supported. Other results may be unreliable.', $server->engine),
                $evidence,
                $recommendation,
            )];
        }

        if (version_compare($version, $minimumVersion, '<')) {
            return [$this->finding(
                Severity::Warning,
                'The server version is older than this tool supports. Other results may be unreliable.',
                $evidence,
                $recommendation,
            )];
        }

        return [$this->finding(
            Severity::Pass,
            'The server engine and version are supported by this tool. This does not show whether they meet the '
            . 'requirements of the installed Moodle version, which is not detected.',
            $evidence,
        )];
    }

    /**
     * @param array<string, string> $evidence
     */
    private function finding(
        Severity $severity,
        string $description,
        array $evidence,
        ?string $recommendation = null,
    ): AuditFinding {
        return new AuditFinding(self::CODE, $severity, self::TITLE, $description, $evidence, $recommendation);
    }
}
