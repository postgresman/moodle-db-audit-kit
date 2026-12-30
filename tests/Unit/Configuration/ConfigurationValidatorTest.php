<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Configuration;

use MoodleDbAuditKit\Configuration\ConfigurationException;
use MoodleDbAuditKit\Configuration\ConfigurationValidator;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\DTO\TlsMode;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigurationValidatorTest extends TestCase
{
    private const ENVIRONMENT = ['MOODLE_DB_PASSWORD' => ConfigurationFixture::PASSWORD];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function requiredKeys(): iterable
    {
        foreach (ConfigurationFixture::data() as $section => $values) {
            foreach (array_keys($values) as $key) {
                yield "$section.$key" => [$section, $key];
            }
        }
    }

    #[DataProvider('requiredKeys')]
    public function testRejectsMissingKey(string $section, string $key): void
    {
        $data = ConfigurationFixture::data();
        unset($data[$section][$key]);

        self::assertStringContainsString("\"$section.$key\" is required.", $this->errorFor($data));
    }

    public function testRejectsMissingSection(): void
    {
        $data = ConfigurationFixture::data();
        unset($data['database']);

        self::assertStringContainsString('Section "database" is required', $this->errorFor($data));
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'unsupported driver' => ['database', 'driver', 'sqlite'];
        yield 'driver with different case' => ['database', 'driver', 'MySQL'];
        yield 'port zero' => ['database', 'port', 0];
        yield 'port too high' => ['database', 'port', 65536];
        yield 'port as string' => ['database', 'port', '3306'];
        yield 'host with DSN separator' => ['database', 'host', 'localhost;unix_socket=/tmp/x'];
        yield 'database with DSN separator' => ['database', 'database', 'moodle;host=evil'];
        yield 'database not a string' => ['database', 'database', 123];
        yield 'empty username' => ['database', 'username', ''];
        yield 'timeout zero' => ['audit', 'timeout', 0];
        yield 'timeout too high' => ['audit', 'timeout', 301];
        yield 'timeout as float' => ['audit', 'timeout', 1.5];
        yield 'top_tables zero' => ['audit', 'top_tables', 0];
        yield 'unknown profile' => ['audit', 'profile', 'pro'];
        yield 'unknown format' => ['report', 'format', 'docx'];
        yield 'blank output' => ['report', 'output', ' '];
        yield 'prefix with SQL' => ['database', 'prefix', 'mdl_; DROP TABLE x'];
        yield 'prefix with quote' => ['database', 'prefix', 'mdl`'];
        yield 'prefix with trailing newline' => ['database', 'prefix', "mdl_\n"];
        yield 'prefix starting with digit' => ['database', 'prefix', '1mdl_'];
        yield 'prefix in uppercase' => ['database', 'prefix', 'MDL_'];
        yield 'prefix too long' => ['database', 'prefix', str_repeat('a', 33)];
    }

    #[DataProvider('invalidValues')]
    public function testRejectsInvalidValue(string $section, string $key, mixed $value): void
    {
        $data = ConfigurationFixture::data();
        $data[$section][$key] = $value;

        $error = $this->errorFor($data);

        self::assertStringContainsString("\"$section.$key\"", $error);
        self::assertSame(1, substr_count($error, "\n  - "), 'Exactly one problem should be reported.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validPrefixes(): iterable
    {
        yield 'default' => ['mdl_'];
        yield 'with digits' => ['m2_'];
        yield 'empty' => [''];
        yield 'longest' => [str_repeat('a', 32)];
    }

    #[DataProvider('validPrefixes')]
    public function testAcceptsValidPrefix(string $prefix): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['prefix'] = $prefix;

        self::assertSame($prefix, $this->validate($data)->database->prefix);
    }

    public function testTlsIsOptional(): void
    {
        self::assertNull($this->validate(ConfigurationFixture::data())->database->tls);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, TlsConfiguration}>
     */
    public static function validTls(): iterable
    {
        $file = self::readableFile();

        yield 'verification is the default' => [
            'mysql',
            ['ca' => $file],
            new TlsConfiguration(TlsMode::VerifyFull, $file),
        ];
        yield 'client certificate' => [
            'pgsql',
            ['mode' => 'verify-full', 'ca' => $file, 'cert' => $file, 'key' => $file],
            new TlsConfiguration(TlsMode::VerifyFull, $file, $file, $file),
        ];
        yield 'verify-ca' => [
            'pgsql',
            ['mode' => 'verify-ca', 'ca' => $file],
            new TlsConfiguration(TlsMode::VerifyCa, $file),
        ];
        yield 'require' => ['mysql', ['mode' => 'require'], new TlsConfiguration(TlsMode::Require)];
    }

    /**
     * @param array<string, string> $tls
     */
    #[DataProvider('validTls')]
    public function testAcceptsValidTls(string $driver, array $tls, TlsConfiguration $expected): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['driver'] = $driver;
        $data['database']['tls'] = $tls;

        self::assertEquals($expected, $this->validate($data)->database->tls);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidTls(): iterable
    {
        $file = self::readableFile();

        yield 'null' => [null, '"database.tls" must contain'];
        yield 'empty' => [[], '"database.tls" must contain'];
        yield 'boolean' => [true, '"database.tls" must contain'];
        yield 'unknown key' => [['ca' => $file, 'verify' => false], 'contains an unknown key'];
        yield 'unknown mode' => [['mode' => 'prefer', 'ca' => $file], '"database.tls.mode" is not supported'];
        yield 'mode of wrong type' => [['mode' => false, 'ca' => $file], '"database.tls.mode" must be a string'];
        yield 'verify-ca with mysql' => [['mode' => 'verify-ca', 'ca' => $file], 'cannot be verify-ca'];
        yield 'default mode without ca' => [['cert' => $file, 'key' => $file], '"database.tls.ca" is required'];
        yield 'ca without effect' => [['mode' => 'require', 'ca' => $file], 'has no effect'];
        yield 'cert without key' => [['ca' => $file, 'cert' => $file], 'must be set together'];
        yield 'key without cert' => [['ca' => $file, 'key' => $file], 'must be set together'];
        yield 'missing file' => [['ca' => '/secret-dir/ca.pem'], 'does not point to a readable file'];
        yield 'directory' => [['ca' => '/'], 'does not point to a readable file'];
        yield 'injection' => [['ca' => '/secret-dir/ca.pem;sslmode=disable'], 'must be a file path without'];
        yield 'null path' => [['ca' => null], '"database.tls.ca" is required'];
    }

    #[DataProvider('invalidTls')]
    public function testRejectsInvalidTlsWithoutRevealingPaths(mixed $tls, string $expected): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['tls'] = $tls;

        $error = $this->errorFor($data);

        self::assertStringContainsString($expected, $error);
        self::assertSame(1, substr_count($error, "\n  - "), 'Exactly one problem should be reported.');
        self::assertStringNotContainsString('secret-dir', $error);
    }

    private static function readableFile(): string
    {
        return (string) realpath(__DIR__ . '/../../../composer.json');
    }

    public function testReportsAllProblemsTogether(): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['driver'] = 'oracle';
        $data['database']['port'] = -1;
        $data['audit']['timeout'] = 0;

        $error = $this->errorFor($data);

        self::assertStringContainsString('Allowed: mysql, pgsql', $error);
        self::assertStringContainsString('"database.port" must be an integer between 1 and 65535', $error);
        self::assertStringContainsString('"audit.timeout" must be an integer between 1 and 300', $error);
    }

    public function testRejectsUnknownKeys(): void
    {
        $data = ConfigurationFixture::data();
        $data['audit']['tiemout'] = 5;
        $data['extra'] = [];

        $error = $this->errorFor($data);

        self::assertStringContainsString('Section "audit" contains an unknown key', $error);
        self::assertStringContainsString('Unknown top-level key', $error);
    }

    public function testRejectsUnsetPasswordVariable(): void
    {
        $error = $this->errorFor(ConfigurationFixture::data(), []);

        self::assertStringContainsString('Environment variable "MOODLE_DB_PASSWORD"', $error);
    }

    public function testRejectsEmptyPasswordVariable(): void
    {
        $error = $this->errorFor(ConfigurationFixture::data(), ['MOODLE_DB_PASSWORD' => '']);

        self::assertStringContainsString('is not set or is empty', $error);
    }

    public function testRejectsInlinePasswordWithoutRevealingIt(): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['password'] = ConfigurationFixture::PASSWORD;

        $error = $this->errorFor($data);

        self::assertStringContainsString('"database.password" is not allowed', $error);
        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $error);
    }

    public function testDoesNotRevealPasswordMistakenlyUsedAsVariableName(): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['password_env'] = ConfigurationFixture::PASSWORD;

        $error = $this->errorFor($data);

        self::assertStringContainsString('"database.password_env" must be the name', $error);
        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $error);
    }

    public function testDoesNotRevealThePasswordWhenAnotherFieldIsInvalid(): void
    {
        $data = ConfigurationFixture::data();
        $data['database']['port'] = 0;

        self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $this->errorFor($data));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $environment
     */
    private function validate(array $data, array $environment = self::ENVIRONMENT): Configuration
    {
        return (new ConfigurationValidator())->validate($data, $environment);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $environment
     */
    private function errorFor(array $data, array $environment = self::ENVIRONMENT): string
    {
        try {
            $this->validate($data, $environment);
        } catch (ConfigurationException $exception) {
            return $exception->getMessage();
        }

        self::fail('The configuration should have been rejected.');
    }
}
