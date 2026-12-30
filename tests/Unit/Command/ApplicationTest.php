<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Command;

use Closure;
use MoodleDbAuditKit\Application;
use MoodleDbAuditKit\Command\AuditCommand;
use MoodleDbAuditKit\Command\ConnectionTestCommand;
use MoodleDbAuditKit\Command\ExitCode;
use MoodleDbAuditKit\Command\FindingRenderer;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\Support\CheckRegistry;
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

    public function testAuditWithoutChecksDoesNotPretendToHaveRun(): void
    {
        $tester = $this->auditTester(fn (): PDO => $this->createStub(PDO::class));

        self::assertSame(ExitCode::NOT_IMPLEMENTED, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('No audit was performed', $tester->getDisplay());
    }

    public function testAuditReportsFindingsAndItsLimits(): void
    {
        $tester = $this->auditTester(
            fn (): PDO => $this->createStub(PDO::class),
            new AuditFinding('T-001', Severity::Warning, 'Title', 'Description'),
        );

        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('[WARNING] T-001 Title', $tester->getDisplay());
        self::assertStringContainsString('Findings: 1 warning.', $tester->getDisplay());
        self::assertStringContainsString('T-001. This is not a complete audit', $tester->getDisplay());
        self::assertStringContainsString('Report files are not implemented yet', $tester->getDisplay());
    }

    public function testAuditStopsWhenTheConnectionIsNotUsable(): void
    {
        $tester = $this->auditTester(
            fn (): PDO => $this->createStub(PDO::class),
            new AuditFinding('DB-001', Severity::Critical, 'Title', 'Description'),
        );

        self::assertSame(ExitCode::CONNECTION_FAILED, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringNotContainsString('Findings:', $tester->getDisplay());
    }

    public function testAuditReportsConnectionFailureWithoutDetails(): void
    {
        $tester = $this->auditTester(
            static fn (string $dsn, string $username, string $password): PDO => throw new PDOException(
                "Refused $username $password",
            ),
        );

        self::assertSame(ExitCode::CONNECTION_FAILED, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('[CRITICAL] DB-001', $tester->getDisplay());
        self::assertStringContainsString('The audit was not performed', $tester->getDisplay());
        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $tester->getDisplay());
        self::assertStringNotContainsString('moodle_audit', $tester->getDisplay());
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
     * @param Closure(string, string, string, array<int, mixed>): PDO $connector
     */
    private function auditTester(Closure $connector, AuditFinding ...$findings): CommandTester
    {
        $registry = new CheckRegistry();

        foreach ($findings as $finding) {
            $check = $this->createStub(AuditCheckInterface::class);
            $check->method('getName')->willReturn($finding->code);
            $check->method('supports')->willReturn(true);
            $check->method('run')->willReturn([$finding]);
            $registry->register($check);
        }

        return new CommandTester(new AuditCommand(
            new ConfigurationLoader(),
            new AuditContextFactory(new ConnectionFactory(['mysql'], $connector)),
            $registry,
            new FindingRenderer(),
        ));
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
