<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Configuration;

use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\DTO\TlsMode;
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
        'database' => ['driver', 'host', 'port', 'database', 'username', 'password_env', 'prefix', 'tls'],
        'audit' => ['profile', 'timeout', 'top_tables'],
        'report' => ['format', 'output'],
    ];

    private const TLS_KEYS = ['mode', 'ca', 'cert', 'key'];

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
                tls: $this->readTls($database, $errors),
            ),
            new AuditConfiguration(
                profile: $this->readChoice($audit, 'audit', 'profile', ['free'], $errors),
                timeout: $this->readInteger($audit, 'audit', 'timeout', 1, 300, $errors),
                topTables: $this->readInteger($audit, 'audit', 'top_tables', 1, AuditConfiguration::MAX_TOP_TABLES, $errors),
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
     * The section is optional. Leaving it out keeps the driver's default behavior.
     *
     * @param array<array-key, mixed>|null $database
     * @param list<string> $errors
     */
    private function readTls(?array $database, array &$errors): ?TlsConfiguration
    {
        if ($database === null || !array_key_exists('tls', $database)) {
            return null;
        }

        $tls = $database['tls'];

        if (!is_array($tls) || $tls === []) {
            $errors[] = '"database.tls" must contain at least one of: ' . implode(', ', self::TLS_KEYS)
                . '. Remove it to connect without TLS settings.';

            return null;
        }

        if (array_diff(array_keys($tls), self::TLS_KEYS) !== []) {
            $errors[] = sprintf(
                'Section "database.tls" contains an unknown key. Allowed keys: %s.',
                implode(', ', self::TLS_KEYS),
            );
        }

        $mode = TlsMode::VerifyFull;

        if (array_key_exists('mode', $tls)) {
            $modes = array_column(TlsMode::cases(), 'value');
            $mode = TlsMode::tryFrom($this->readChoice($tls, 'database.tls', 'mode', $modes, $errors));

            if ($mode === null) {
                return null;
            }
        }

        if ($mode === TlsMode::VerifyCa && ($database['driver'] ?? null) === DatabaseDriver::MySql->value) {
            $errors[] = '"database.tls.mode" cannot be verify-ca with the mysql driver, because the PHP MySQL '
                . 'driver does not support it. Use verify-full.';
        }

        $ca = $this->readTlsFile($tls, 'ca', $errors);
        $cert = $this->readTlsFile($tls, 'cert', $errors);
        $key = $this->readTlsFile($tls, 'key', $errors);

        if ($mode === TlsMode::Require && array_key_exists('ca', $tls)) {
            $errors[] = '"database.tls.ca" has no effect when "database.tls.mode" is require, because the server '
                . 'certificate is not verified. Use verify-full, or remove "ca".';
        }

        if ($mode !== TlsMode::Require && !array_key_exists('ca', $tls)) {
            $errors[] = '"database.tls.ca" is required to verify the server certificate.';
        }

        if (array_key_exists('cert', $tls) !== array_key_exists('key', $tls)) {
            $errors[] = '"database.tls.cert" and "database.tls.key" must be set together.';
        }

        return new TlsConfiguration($mode, $ca, $cert, $key);
    }

    /**
     * @param array<array-key, mixed> $tls
     * @param list<string> $errors
     */
    private function readTlsFile(array $tls, string $key, array &$errors): ?string
    {
        if (!array_key_exists($key, $tls)) {
            return null;
        }

        // Paths become part of a PostgreSQL DSN, which has no escaping.
        $path = $this->readString(
            $tls,
            'database.tls',
            $key,
            '/\A[^\s\x00-\x1F\x7F;=\'"\\\\]+\z/',
            'must be a file path without spaces, quotes, backslashes, ";" or "="',
            $errors,
        );

        if ($path === '') {
            return null;
        }

        if (!is_file($path) || !is_readable($path)) {
            $errors[] = sprintf('"database.tls.%s" does not point to a readable file.', $key);

            return null;
        }

        return $path;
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
