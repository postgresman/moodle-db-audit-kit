<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'version', description: 'Display the application version')]
final class VersionCommand extends Command
{
    public function __construct(
        private readonly string $applicationName,
        private readonly string $applicationVersion,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('%s %s', $this->applicationName, $this->applicationVersion));

        return Command::SUCCESS;
    }
}
