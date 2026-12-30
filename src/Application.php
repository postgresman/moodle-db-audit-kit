<?php

declare(strict_types=1);

namespace MoodleDbAuditKit;

use MoodleDbAuditKit\Check\AccountPrivilegesCheck;
use MoodleDbAuditKit\Check\ConnectionCheck;
use MoodleDbAuditKit\Check\DatabaseSizeCheck;
use MoodleDbAuditKit\Check\LargestTablesCheck;
use MoodleDbAuditKit\Check\ServerVersionCheck;
use MoodleDbAuditKit\Command\AuditCommand;
use MoodleDbAuditKit\Command\ConnectionTestCommand;
use MoodleDbAuditKit\Command\FindingRenderer;
use MoodleDbAuditKit\Command\VersionCommand;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Support\CheckRegistry;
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
        $connectionFactory = new ConnectionFactory();

        $checks = new CheckRegistry();
        $checks->register(new ConnectionCheck());
        $checks->register(new ServerVersionCheck());
        $checks->register(new DatabaseSizeCheck());
        $checks->register(new LargestTablesCheck());
        $checks->register(new AccountPrivilegesCheck());

        $console = new ConsoleApplication(self::NAME, self::VERSION);
        $console->addCommand(new VersionCommand(self::NAME, self::VERSION));
        $console->addCommand(new ConnectionTestCommand($configurationLoader, $connectionFactory));
        $console->addCommand(new AuditCommand(
            $configurationLoader,
            new AuditContextFactory($connectionFactory),
            $checks,
            new FindingRenderer(),
        ));

        return $console;
    }
}
