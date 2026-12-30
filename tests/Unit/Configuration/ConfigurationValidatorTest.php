<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Configuration;

use MoodleDbAuditKit\Configuration\ConfigurationException;
use MoodleDbAuditKit\Configuration\ConfigurationValidator;
use MoodleDbAuditKit\DTO\Configuration;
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
