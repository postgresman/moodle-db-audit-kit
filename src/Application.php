<?php

declare(strict_types=1);

namespace MoodleDbAuditKit;

use MoodleDbAuditKit\Check\AccountPrivilegesCheck;
use MoodleDbAuditKit\Check\ConnectionCheck;
use MoodleDbAuditKit\Check\DatabaseSizeCheck;
use MoodleDbAuditKit\Check\DatabaseStatisticsCheck;
use MoodleDbAuditKit\Check\IndexInventoryCheck;
use MoodleDbAuditKit\Check\LargestTablesCheck;
use MoodleDbAuditKit\Check\SchemaRecognitionCheck;
use MoodleDbAuditKit\Check\ServerVersionCheck;
use MoodleDbAuditKit\Check\TableStorageCheck;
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

        $console = new ConsoleApplication(self::NAME, self::VERSION);
        $console->addCommand(new VersionCommand(self::NAME, self::VERSION));
        $console->addCommand(new ConnectionTestCommand($configurationLoader, $connectionFactory));
        $console->addCommand(new AuditCommand(
            $configurationLoader,
            new AuditContextFactory($connectionFactory),
            self::checks(),
            new FindingRenderer(),
        ));

        return $console;
    }

    /**
     * The checks of the audit command, in the order in which they run.
     */
    public static function checks(): CheckRegistry
    {
        $checks = new CheckRegistry();
        $checks->register(new ConnectionCheck());
        $checks->register(new ServerVersionCheck());
        $checks->register(new DatabaseSizeCheck());
        $checks->register(new LargestTablesCheck());
        $checks->register(new TableStorageCheck());
        $checks->register(new IndexInventoryCheck());
        $checks->register(new DatabaseStatisticsCheck());
        $checks->register(new SchemaRecognitionCheck());
        $checks->register(new AccountPrivilegesCheck());

        return $checks;
    }
}
