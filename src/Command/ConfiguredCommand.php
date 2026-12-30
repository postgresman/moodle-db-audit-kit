<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Command;

use MoodleDbAuditKit\Configuration\ConfigurationException;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\DTO\Configuration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base for commands that need a valid configuration file before doing anything.
 */
abstract class ConfiguredCommand extends Command
{
    public function __construct(private readonly ConfigurationLoader $configurationLoader)
    {
        parent::__construct();
    }

    abstract protected function executeWithConfiguration(
        Configuration $configuration,
        OutputInterface $output,
    ): int;

    protected function configure(): void
    {
        $this->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Path to the YAML configuration file');
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getOption('config');

        if (!is_string($path) || $path === '') {
            $this->writeError($output, 'The --config option is required, e.g. --config=config/audit.yaml');

            return ExitCode::INVALID_CONFIGURATION;
        }

        try {
            $configuration = $this->configurationLoader->load($path);
        } catch (ConfigurationException $exception) {
            $this->writeError($output, $exception->getMessage());

            return ExitCode::INVALID_CONFIGURATION;
        }

        return $this->executeWithConfiguration($configuration, $output);
    }

    final protected function writeError(OutputInterface $output, string $message): void
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errorOutput->writeln('<error>' . OutputFormatter::escape($message) . '</error>');
    }
}
