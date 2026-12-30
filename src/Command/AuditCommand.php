<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

use MoodleDbAuditKit\DTO\Configuration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'audit', description: 'Run the database audit (not implemented yet)')]
final class AuditCommand extends ConfiguredCommand
{
    /**
     * Returns a non-zero code on purpose, so that scripts cannot mistake this
     * for an audit that ran and found nothing.
     */
    protected function executeWithConfiguration(Configuration $configuration, OutputInterface $output): int
    {
        $this->writeError(
            $output,
            'Audit checks are not implemented yet. The configuration is valid, but no audit was performed.',
        );

        return ExitCode::NOT_IMPLEMENTED;
    }
}
