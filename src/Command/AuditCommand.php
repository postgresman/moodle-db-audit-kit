<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

use MoodleDbAuditKit\Check\ConnectionCheck;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionException;
use MoodleDbAuditKit\Database\ConnectionLostException;
use MoodleDbAuditKit\Database\LockTimeoutException;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\Support\CheckRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'audit', description: 'Run the implemented database checks')]
final class AuditCommand extends ConfiguredCommand
{
    public function __construct(
        ConfigurationLoader $configurationLoader,
        private readonly AuditContextFactory $contextFactory,
        private readonly CheckRegistry $checks,
        private readonly FindingRenderer $renderer,
    ) {
        parent::__construct($configurationLoader);
    }

    protected function executeWithConfiguration(Configuration $configuration, OutputInterface $output): int
    {
        try {
            $context = $this->contextFactory->create($configuration);
        } catch (ConnectionException) {
            $this->renderer->render(ConnectionCheck::connectionFailed($configuration->database->driver), $output);
            $this->writeError($output, 'The audit was not performed.');

            return ExitCode::CONNECTION_FAILED;
        } catch (ConnectionLostException $exception) {
            $this->renderer->render(ConnectionCheck::connectionFailed($configuration->database->driver), $output);
            $this->writeError($output, $exception->getMessage());
            $this->writeError($output, 'The audit was not performed.');

            return ExitCode::CONNECTION_FAILED;
        } catch (LockTimeoutException $exception) {
            $this->writeError($output, 'The database connection works. ' . $exception->getMessage());
            $this->writeError(
                $output,
                'The audit was not performed, because it could wait for locked tables without limit.',
            );

            return ExitCode::NOT_IMPLEMENTED;
        }

        $executed = [];
        $severities = [];

        foreach ($this->checks->all() as $check) {
            if (!$check->supports($context)) {
                continue;
            }

            $executed[] = $check->getName();

            foreach ($check->run($context) as $finding) {
                $this->renderer->render($finding, $output);
                $severities[] = $finding->severity->value;

                if ($finding->code === ConnectionCheck::CODE && $finding->severity === Severity::Critical) {
                    $this->writeError($output, 'The audit was not completed.');

                    return ExitCode::CONNECTION_FAILED;
                }

                if ($finding->severity === Severity::Unknown && $this->isConnectionLost($context)) {
                    $this->writeError($output, 'The database connection was lost. The audit was not completed.');

                    return ExitCode::CONNECTION_FAILED;
                }
            }
        }

        if ($executed === []) {
            $this->writeError($output, 'No checks are available for this database. No audit was performed.');

            return ExitCode::NOT_IMPLEMENTED;
        }

        $summary = [];

        foreach (array_count_values($severities) as $severity => $count) {
            $summary[] = "$count $severity";
        }

        $output->writeln('Findings: ' . implode(', ', $summary) . '.');
        $output->writeln(sprintf(
            'Only these checks are implemented and were run: %s. This is not a complete audit.',
            implode(', ', $executed),
        ));
        $output->writeln('Report files are not implemented yet: the "report" settings were not used.');

        return Command::SUCCESS;
    }

    private function isConnectionLost(AuditContext $context): bool
    {
        try {
            $context->adapter->ping();
        } catch (ConnectionLostException) {
            return true;
        } catch (MetadataUnavailableException) {
            // The connection has another problem, which the findings report.
        }

        return false;
    }
}
