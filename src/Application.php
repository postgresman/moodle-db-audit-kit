<?php

declare(strict_types=1);

namespace MoodleDbAuditKit;

use MoodleDbAuditKit\Command\AuditCommand;
use MoodleDbAuditKit\Command\ConnectionTestCommand;
use MoodleDbAuditKit\Command\VersionCommand;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Database\ConnectionFactory;
use Symfony\Component\Console\Application as ConsoleApplication;

/**
 * Composition root: wires the console commands to their dependencies.
 */
final class Application
{
    public const NAME = 'Moodle DB Audit Kit';
    public const VERSION = '0.1.0-dev';

    public static function create(): ConsoleApplication
    {
        $configurationLoader = new ConfigurationLoader();

        $console = new ConsoleApplication(self::NAME, self::VERSION);
        $console->addCommand(new VersionCommand(self::NAME, self::VERSION));
        $console->addCommand(new ConnectionTestCommand($configurationLoader, new ConnectionFactory()));
        $console->addCommand(new AuditCommand($configurationLoader));

        return $console;
    }
}
