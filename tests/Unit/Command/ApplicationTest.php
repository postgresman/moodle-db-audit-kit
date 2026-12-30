<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Command;

use MoodleDbAuditKit\Application;
use MoodleDbAuditKit\Command\AuditCommand;
use MoodleDbAuditKit\Command\ConnectionTestCommand;
use MoodleDbAuditKit\Command\ExitCode;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class ApplicationTest extends TestCase
{
    private const CONFIG = __DIR__ . '/../../../config/audit.example.yaml';

    protected function setUp(): void
    {
        putenv('MOODLE_DB_PASSWORD=' . ConfigurationFixture::PASSWORD);
    }

    protected function tearDown(): void
    {
        putenv('MOODLE_DB_PASSWORD');
    }

    public function testListShowsTheCommands(): void
    {
        $tester = $this->runApplication(['command' => 'list']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        foreach (['version', 'connection:test', 'audit'] as $command) {
            self::assertMatchesRegularExpression('/^\s+' . $command . '\s/m', $tester->getDisplay());
        }
    }

    public function testVersionShowsTheApplicationVersion(): void
    {
        $tester = $this->runApplication(['command' => 'version']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('Moodle DB Audit Kit ' . Application::VERSION . "\n", $tester->getDisplay(true));
    }

    public function testConfigOptionIsRequired(): void
    {
        $tester = $this->runApplication(['command' => 'audit']);

        self::assertSame(ExitCode::INVALID_CONFIGURATION, $tester->getStatusCode());
        self::assertStringContainsString('--config option is required', $tester->getDisplay());
    }

    public function testInvalidConfigurationIsReported(): void
    {
        putenv('MOODLE_DB_PASSWORD');

        $tester = $this->runApplication(['command' => 'connection:test', '--config' => self::CONFIG]);

        self::assertSame(ExitCode::INVALID_CONFIGURATION, $tester->getStatusCode());
        self::assertStringContainsString('"MOODLE_DB_PASSWORD"', $tester->getDisplay());
    }

    public function testAuditDoesNotPretendToHaveRun(): void
    {
        $tester = new CommandTester(new AuditCommand(new ConfigurationLoader()));

        self::assertSame(ExitCode::NOT_IMPLEMENTED, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('no audit was performed', $tester->getDisplay());
    }

    public function testConnectionTestReportsSuccess(): void
    {
        $pdo = $this->createStub(PDO::class);
        $factory = new ConnectionFactory(['mysql'], static fn (): PDO => $pdo);
        $tester = new CommandTester(new ConnectionTestCommand(new ConfigurationLoader(), $factory));

        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('Connection successful', $tester->getDisplay());
        self::assertStringContainsString('does not verify that the database account is read-only', $tester->getDisplay());
    }

    public function testConnectionTestReportsFailureWithoutThePassword(): void
    {
        $factory = new ConnectionFactory(
            ['mysql'],
            static fn (string $dsn, string $username, string $password): PDO => throw new PDOException(
                "Refused <$password>",
            ),
        );
        $tester = new CommandTester(new ConnectionTestCommand(new ConfigurationLoader(), $factory));

        self::assertSame(ExitCode::CONNECTION_FAILED, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('Refused <********>', $tester->getDisplay());
        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $tester->getDisplay());
    }

    /**
     * @param array<string, string> $input
     */
    private function runApplication(array $input): ApplicationTester
    {
        $application = Application::create();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run($input);

        return $tester;
    }
}
