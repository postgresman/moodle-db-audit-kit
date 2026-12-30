<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Configuration;

use MoodleDbAuditKit\Configuration\ConfigurationException;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use PHPUnit\Framework\TestCase;

final class ConfigurationLoaderTest extends TestCase
{
    private const ENVIRONMENT = ['MOODLE_DB_PASSWORD' => ConfigurationFixture::PASSWORD];

    private string $path;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'audit');
        self::assertIsString($path);
        $this->path = $path;
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testLoadsTheExampleMySqlConfiguration(): void
    {
        $configuration = (new ConfigurationLoader())->load(
            __DIR__ . '/../../../config/audit.example.yaml',
            self::ENVIRONMENT,
        );

        self::assertSame('mysql', $configuration->database->driver);
        self::assertSame('127.0.0.1', $configuration->database->host);
        self::assertSame(3306, $configuration->database->port);
        self::assertSame('moodle', $configuration->database->database);
        self::assertSame('moodle_audit', $configuration->database->username);
        self::assertSame(ConfigurationFixture::PASSWORD, $configuration->database->password->reveal());
        self::assertSame('mdl_', $configuration->database->prefix);
        self::assertSame('free', $configuration->audit->profile);
        self::assertSame(5, $configuration->audit->timeout);
        self::assertSame(20, $configuration->audit->topTables);
        self::assertSame('html', $configuration->report->format);
        self::assertSame('./reports/audit.html', $configuration->report->output);
    }

    public function testLoadsPostgreSqlConfiguration(): void
    {
        file_put_contents($this->path, <<<'YAML'
            database:
              driver: pgsql
              host: db.example.test
              port: 5432
              database: moodle
              username: moodle_audit
              password_env: MOODLE_DB_PASSWORD
              prefix: mdl_
            audit: { profile: free, timeout: 10, top_tables: 50 }
            report: { format: html, output: ./reports/audit.html }
            YAML);

        $configuration = (new ConfigurationLoader())->load($this->path, self::ENVIRONMENT);

        self::assertSame('pgsql', $configuration->database->driver);
        self::assertSame('db.example.test', $configuration->database->host);
        self::assertSame(5432, $configuration->database->port);
        self::assertSame(10, $configuration->audit->timeout);
    }

    public function testRejectsMissingFile(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('does not exist or is not readable');

        (new ConfigurationLoader())->load($this->path . '.missing', self::ENVIRONMENT);
    }

    public function testRejectsEmptyFile(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('must contain the sections');

        (new ConfigurationLoader())->load($this->path, self::ENVIRONMENT);
    }

    public function testReportsYamlSyntaxErrorWithoutQuotingTheFile(): void
    {
        file_put_contents(
            $this->path,
            "database:\n  password: " . ConfigurationFixture::PASSWORD . ": broken\n",
        );

        try {
            (new ConfigurationLoader())->load($this->path, self::ENVIRONMENT);
            self::fail('The file should have been rejected.');
        } catch (ConfigurationException $exception) {
            self::assertStringContainsString('is not valid YAML (near line 2)', $exception->getMessage());
            self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, (string) $exception);
        }
    }
}
