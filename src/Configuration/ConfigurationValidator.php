<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Configuration;

use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\Support\Secret;

/**
 * Turns raw configuration data into a typed configuration.
 *
 * All problems are collected and reported together. The read*() helpers return
 * a placeholder after recording an error; it never leaves validate(), which
 * throws when any error was recorded.
 */
final class ConfigurationValidator
{
    private const KEYS = [
        'database' => ['driver', 'host', 'port', 'database', 'username', 'password_env', 'prefix'],
        'audit' => ['profile', 'timeout', 'top_tables'],
        'report' => ['format', 'output'],
    ];

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, string> $environment
     *
     * @throws ConfigurationException
     */
    public function validate(array $data, array $environment): Configuration
    {
        $errors = [];

        if (array_diff(array_keys($data), array_keys(self::KEYS)) !== []) {
            $errors[] = 'Unknown top-level key found. Allowed sections: database, audit, report.';
        }

        $database = $this->readSection($data, 'database', $errors);
        $audit = $this->readSection($data, 'audit', $errors);
        $report = $this->readSection($data, 'report', $errors);

        $configuration = new Configuration(
            new DatabaseConfiguration(
                driver: $this->readChoice($database, 'database', 'driver', DatabaseDriver::names(), $errors),
                host: $this->readString(
                    $database,
                    'database',
                    'host',
                    '/\A[A-Za-z0-9._:-]+\z/',
                    'must be a host name or IP address',
                    $errors,
                ),
                port: $this->readInteger($database, 'database', 'port', 1, 65535, $errors),
                database: $this->readString(
                    $database,
                    'database',
                    'database',
                    '/\A[A-Za-z0-9_$.-]+\z/',
                    'may only contain letters, digits, "_", "$", "." and "-"',
                    $errors,
                ),
                username: $this->readString(
                    $database,
                    'database',
                    'username',
                    '/\A[^\x00-\x1F\x7F]+\z/',
                    'must not be empty or contain control characters',
                    $errors,
                ),
                password: $this->readPassword($database, $environment, $errors),
                prefix: $this->readString(
                    $database,
                    'database',
                    'prefix',
                    '/\A(?:[a-z][a-z0-9_]{0,31})?\z/',
                    'must be empty, or start with a lowercase letter and contain only lowercase letters, '
                    . 'digits and underscores (32 characters at most)',
                    $errors,
                ),
            ),
            new AuditConfiguration(
                profile: $this->readChoice($audit, 'audit', 'profile', ['free'], $errors),
                timeout: $this->readInteger($audit, 'audit', 'timeout', 1, 300, $errors),
                topTables: $this->readInteger($audit, 'audit', 'top_tables', 1, 1000, $errors),
            ),
            new ReportConfiguration(
                format: $this->readChoice($report, 'report', 'format', ['html'], $errors),
                output: $this->readString(
                    $report,
                    'report',
                    'output',
                    '/\A(?=.*\S)[^\x00-\x1F\x7F]+\z/',
                    'must be a file path',
                    $errors,
                ),
            ),
        );

        if ($errors !== []) {
            throw ConfigurationException::fromErrors($errors);
        }

        return $configuration;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param key-of<self::KEYS> $name
     * @param list<string> $errors
     *
     * @return array<array-key, mixed>|null null when the section itself is unusable
     */
    private function readSection(array $data, string $name, array &$errors): ?array
    {
        $section = $data[$name] ?? null;

        if (!is_array($section)) {
            $errors[] = sprintf(
                'Section "%s" is required and must contain: %s.',
                $name,
                implode(', ', self::KEYS[$name]),
            );

            return null;
        }

        if ($name === 'database' && array_key_exists('password', $section)) {
            $errors[] = '"database.password" is not allowed. Remove it, and set "database.password_env" '
                . 'to the name of an environment variable that holds the password.';
            unset($section['password']);
        }

        if (array_diff(array_keys($section), self::KEYS[$name]) !== []) {
            $errors[] = sprintf(
                'Section "%s" contains an unknown key. Allowed keys: %s.',
                $name,
                implode(', ', self::KEYS[$name]),
            );
        }

        return $section;
    }

    /**
     * @param array<array-key, mixed>|null $section
     * @param list<string> $errors
     */
    private function readString(
        ?array $section,
        string $sectionName,
        string $key,
        string $pattern,
        string $requirement,
        array &$errors,
    ): string {
        if ($section === null) {
            return '';
        }

        $value = $section[$key] ?? null;

        if ($value === null) {
            $errors[] = sprintf('"%s.%s" is required.', $sectionName, $key);

            return '';
        }

        if (!is_string($value)) {
            $errors[] = sprintf(
                '"%s.%s" must be a string, %s given. Quote the value if needed.',
                $sectionName,
                $key,
                get_debug_type($value),
            );

            return '';
        }

        if (preg_match($pattern, $value) !== 1) {
            $errors[] = sprintf('"%s.%s" %s.', $sectionName, $key, $requirement);

            return '';
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>|null $section
     * @param non-empty-list<string> $choices
     * @param list<string> $errors
     */
    private function readChoice(
        ?array $section,
        string $sectionName,
        string $key,
        array $choices,
        array &$errors,
    ): string {
        $pattern = '/\A(?:' . implode('|', array_map(preg_quote(...), $choices)) . ')\z/';

        return $this->readString(
            $section,
            $sectionName,
            $key,
            $pattern,
            'is not supported. Allowed: ' . implode(', ', $choices),
            $errors,
        );
    }

    /**
     * @param array<array-key, mixed>|null $section
     * @param list<string> $errors
     */
    private function readInteger(
        ?array $section,
        string $sectionName,
        string $key,
        int $min,
        int $max,
        array &$errors,
    ): int {
        if ($section === null) {
            return $min;
        }

        $value = $section[$key] ?? null;

        if ($value === null) {
            $errors[] = sprintf('"%s.%s" is required.', $sectionName, $key);

            return $min;
        }

        if (!is_int($value) || $value < $min || $value > $max) {
            $errors[] = sprintf('"%s.%s" must be an integer between %d and %d.', $sectionName, $key, $min, $max);

            return $min;
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>|null $section
     * @param array<string, string> $environment
     * @param list<string> $errors
     */
    private function readPassword(?array $section, array $environment, array &$errors): Secret
    {
        $variable = $this->readString(
            $section,
            'database',
            'password_env',
            '/\A[A-Z_][A-Z0-9_]*\z/',
            'must be the name of an environment variable (uppercase letters, digits and underscores), '
            . 'not the password itself',
            $errors,
        );

        $password = $variable === '' ? '' : ($environment[$variable] ?? '');

        if ($variable !== '' && $password === '') {
            $errors[] = sprintf(
                'Environment variable "%s" (named by "database.password_env") is not set or is empty.',
                $variable,
            );
        }

        return new Secret($password);
    }
}
