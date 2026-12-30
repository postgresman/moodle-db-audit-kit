<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Database\ConnectionException;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\DTO\Configuration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'connection:test', description: 'Validate the configuration and test the database connection')]
final class ConnectionTestCommand extends ConfiguredCommand
{
    public function __construct(
        ConfigurationLoader $configurationLoader,
        private readonly ConnectionFactory $connectionFactory,
    ) {
        parent::__construct($configurationLoader);
    }

    protected function executeWithConfiguration(Configuration $configuration, OutputInterface $output): int
    {
        try {
            $this->connectionFactory->create($configuration->database, $configuration->audit->timeout);
        } catch (ConnectionException $exception) {
            $this->writeError($output, $exception->getMessage());

            return ExitCode::CONNECTION_FAILED;
        }

        $output->writeln(sprintf('<info>Connection successful</info> (driver: %s).', $configuration->database->driver));
        $output->writeln('Note: this does not verify that the database account is read-only. See docs/security.md.');

        return Command::SUCCESS;
    }
}
