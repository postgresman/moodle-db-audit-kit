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
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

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

    public function testAllChecksAreRegistered(): void
    {
        $codes = [];

        foreach (Application::checks()->all() as $check) {
            $codes[] = $check->getName();
        }

        self::assertSame([
            'DB-001', 'DB-002', 'DB-003', 'DB-004', 'DB-005', 'DB-006', 'DB-007', 'DB-008', 'ACC-001',
        ], $codes);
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

    public function testAuditReportsAConnectionLostWhileSettingTheLockTimeout(): void
    {
        $tester = $this->executePostgreSqlAudit(
            new RecordingConnection([], RecordingConnection::connectionLost()),
        );

        self::assertSame(ExitCode::CONNECTION_FAILED, $tester->getStatusCode());
        $text = $tester->getDisplay(true);
        self::assertStringContainsString('[CRITICAL] DB-001', $text);
        self::assertStringContainsString('The database connection was lost.', $text);
        self::assertStringContainsString('(SQLSTATE HY000)', $text);
        self::assertStringEndsWith("The audit was not performed.\n", $text);
        self::assertStringNotContainsString('connection works', $text);
        self::assertStringNotContainsString('T-001', $text);
        self::assertStringNotContainsString('secret', $text);
        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $text);
    }

    public function testAuditStopsWhenTheConnectionIsLost(): void
    {
        // The check reports the failure as unknown, and the connection turns out to be lost.
        $connection = new RecordingConnection(['alive' => [['alive' => 1]]]);
        $check = $this->createStub(AuditCheckInterface::class);
        $check->method('getName')->willReturn('T-001');
        $check->method('supports')->willReturn(true);
        $check->method('run')->willReturnCallback(static function () use ($connection): array {
            $connection->lost = true;

            return [new AuditFinding('T-001', Severity::Unknown, 'Title', 'Description')];
        });
        $next = $this->createMock(AuditCheckInterface::class);
        $next->method('getName')->willReturn('T-002');
        $next->expects(self::never())->method('run');
        $tester = $this->executePostgreSqlAudit($connection, $check, $next);

        self::assertSame(ExitCode::CONNECTION_FAILED, $tester->getStatusCode());
        $text = $tester->getDisplay(true);
        self::assertStringContainsString('[UNKNOWN] T-001', $text);
        self::assertStringEndsWith("The database connection was lost. The audit was not completed.\n", $text);
        self::assertStringNotContainsString('secret', $text);
    }

    public function testAuditContinuesAfterAnUnknownResultOnAUsableConnection(): void
    {
        $tester = $this->auditTester(
            static fn (): PDO => new RecordingConnection(['alive' => [['alive' => 1]]]),
            new AuditFinding('T-001', Severity::Unknown, 'Title', 'Description'),
            new AuditFinding('T-002', Severity::Info, 'Title', 'Description'),
        );

        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => self::CONFIG]));
        self::assertStringContainsString('Findings: 1 unknown, 1 info.', $tester->getDisplay());
    }

    private function executePostgreSqlAudit(PDO $connection, AuditCheckInterface ...$checks): CommandTester
    {
        $file = tempnam(sys_get_temp_dir(), 'audit');
        self::assertNotFalse($file);
        $data = ConfigurationFixture::data();
        $data['database']['driver'] = 'pgsql';
        file_put_contents($file, Yaml::dump($data));
        $registry = new CheckRegistry();
        array_map($registry->register(...), $checks);
        $tester = new CommandTester(new AuditCommand(
            new ConfigurationLoader(),
            new AuditContextFactory(new ConnectionFactory(['pgsql'], static fn (): PDO => $connection)),
            $registry,
            new FindingRenderer(),
        ));

        try {
            $tester->execute(['--config' => $file]);
        } finally {
            unlink($file);
        }

        return $tester;
    }

    public function testAuditReportsThatTheLockTimeoutCouldNotBeSet(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'audit');
        self::assertNotFalse($file);
        $data = ConfigurationFixture::data();
        $data['database']['driver'] = 'pgsql';
        file_put_contents($file, Yaml::dump($data));
        $connection = new RecordingConnection([], RecordingConnection::denied());
        $tester = $this->auditTester(
            static fn (): PDO => $connection,
            new AuditFinding('T-001', Severity::Info, 'Title', 'Description'),
        );

        try {
            $exitCode = $tester->execute(['--config' => $file]);
        } finally {
            unlink($file);
        }

        self::assertSame(ExitCode::NOT_IMPLEMENTED, $exitCode);
        self::assertSame(
            'The database connection works. The PostgreSQL lock timeout of the audit could not be set. '
            . "The server did not answer a metadata query (SQLSTATE 42000).\n"
            . "The audit was not performed, because it could wait for locked tables without limit.\n",
            $tester->getDisplay(true),
        );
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
            new AuditContextFactory(new ConnectionFactory(['mysql', 'pgsql'], $connector)),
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
