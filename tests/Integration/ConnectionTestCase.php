<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Check\AccountPrivilegesCheck;
use MoodleDbAuditKit\Check\ConnectionCheck;
use MoodleDbAuditKit\Check\DatabaseSizeCheck;
use MoodleDbAuditKit\Check\LargestTablesCheck;
use MoodleDbAuditKit\Check\ServerVersionCheck;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionException;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\DTO\TlsMode;
use MoodleDbAuditKit\Support\Secret;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Connects to a real database described by AUDIT_TEST_<PREFIX>_HOST, _PORT,
 * _DATABASE, _USERNAME and _PASSWORD. Skipped when any of them is missing.
 * The Docker Compose "php" service sets them all, and the scripts in docker/
 * create the sample tables, the read-only account and the certificates.
 */
abstract class ConnectionTestCase extends TestCase
{
    abstract protected function driver(): DatabaseDriver;

    abstract protected function environmentPrefix(): string;

    abstract protected function minimumServerVersion(): string;

    public function testConnectsToSupportedServer(): void
    {
        $connection = (new ConnectionFactory())->create(
            $this->configuration($this->environment('PASSWORD')),
            5,
        );
        $version = $connection->getAttribute(PDO::ATTR_SERVER_VERSION);

        self::assertSame($this->driver()->value, $connection->getAttribute(PDO::ATTR_DRIVER_NAME));
        self::assertIsString($version);
        self::assertTrue(
            version_compare($version, $this->minimumServerVersion(), '>='),
            "Unsupported server version: $version",
        );
    }

    public function testWrongPasswordFailsWithoutRevealingIt(): void
    {
        $wrongPassword = 'wrong-S3cr3t-do-not-leak';

        try {
            (new ConnectionFactory())->create($this->configuration($wrongPassword), 5);
            self::fail('The connection should have been refused.');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Could not connect', $exception->getMessage());
            self::assertStringNotContainsString($wrongPassword, (string) $exception);
        }
    }

    public function testConnectionAndVersionChecksPass(): void
    {
        self::assertSame(Severity::Pass, $this->check(new ConnectionCheck())->severity);

        $version = $this->check(new ServerVersionCheck());
        self::assertSame(Severity::Pass, $version->severity);
        self::assertSame($this->driver()->engineName(), $version->evidence['engine']);
    }

    public function testDatabaseSizeIsReported(): void
    {
        $finding = $this->check(new DatabaseSizeCheck());

        self::assertSame(Severity::Info, $finding->severity);
        self::assertIsInt($finding->evidence['total_bytes']);
        self::assertGreaterThan(1024 * 1024, $finding->evidence['total_bytes']);
    }

    public function testLargestTablesAreOrderedAndLimited(): void
    {
        $adapter = $this->context()->adapter;
        $all = $adapter->getLargestTables(1000)->tables;
        $first = $adapter->getLargestTables(1)->tables;

        // The sample view must not be listed.
        self::assertSame(['mdl_logstore_standard_log', 'mdl_config'], array_column($all, 'table'));
        self::assertGreaterThan($all[1]->totalBytes, $all[0]->totalBytes);
        self::assertGreaterThan(0, $all[0]->dataBytes);
        self::assertGreaterThan(0, $all[0]->indexBytes);
        self::assertGreaterThan(0, $all[0]->estimatedRows);
        self::assertSame(['mdl_logstore_standard_log'], array_column($first, 'table'));
        self::assertSame(Severity::Info, $this->check(new LargestTablesCheck())->severity);
    }

    public function testReadOnlyAccountHasNoWritePrivileges(): void
    {
        $finding = $this->check(new AccountPrivilegesCheck());

        self::assertSame(Severity::Info, $finding->severity);
        self::assertArrayNotHasKey('write_privileges', $finding->evidence);
        self::assertArrayNotHasKey('uncertainties', $finding->evidence);
    }

    public function testWriteCapableAccountIsReported(): void
    {
        $finding = $this->check(new AccountPrivilegesCheck(), $this->environment('USERNAME'));

        self::assertSame(Severity::Warning, $finding->severity);
        self::assertNotEmpty($finding->evidence['write_privileges']);
    }

    public function testVerifiedTlsConnectionIsEncrypted(): void
    {
        $connection = $this->connectWithTls(
            new TlsConfiguration(TlsMode::VerifyFull, $this->globalEnvironment('AUDIT_TEST_TLS_CA')),
        );

        self::assertTrue($this->isEncrypted($connection));
    }

    public function testTlsWithoutVerificationIsEncrypted(): void
    {
        self::assertTrue($this->isEncrypted($this->connectWithTls(new TlsConfiguration(TlsMode::Require))));
    }

    public function testTlsRejectsUntrustedCertificate(): void
    {
        $unrelatedCa = $this->globalEnvironment('AUDIT_TEST_TLS_UNRELATED_CA');

        $this->expectException(ConnectionException::class);

        $this->connectWithTls(new TlsConfiguration(TlsMode::VerifyFull, $unrelatedCa));
    }

    public function testTlsRejectsCertificateOfAnotherHost(): void
    {
        $ca = $this->globalEnvironment('AUDIT_TEST_TLS_CA');
        // The certificate is issued for the service name, not for its address.
        $address = gethostbyname($this->environment('HOST'));
        self::assertNotSame($this->environment('HOST'), $address);

        $this->expectException(ConnectionException::class);

        $this->connectWithTls(new TlsConfiguration(TlsMode::VerifyFull, $ca), $address);
    }

    public function testTlsSendsTheClientCertificate(): void
    {
        $ca = $this->globalEnvironment('AUDIT_TEST_TLS_CA');
        $directory = $this->globalEnvironment('AUDIT_TEST_TLS_CLIENT_DIR');

        self::assertTrue($this->isEncrypted($this->connectWithTls(new TlsConfiguration(
            TlsMode::VerifyFull,
            $ca,
            "$directory/client.pem",
            "$directory/client.key",
        ))));

        // The servers only refuse this one if it is really sent and checked.
        $this->expectException(ConnectionException::class);

        $this->connectWithTls(new TlsConfiguration(
            TlsMode::VerifyFull,
            $ca,
            "$directory/untrusted-client.pem",
            "$directory/untrusted-client.key",
        ));
    }

    abstract protected function isEncrypted(PDO $connection): bool;

    protected function connectWithTls(TlsConfiguration $tls, ?string $host = null): PDO
    {
        return (new ConnectionFactory())->create(
            $this->configuration($this->environment('PASSWORD'), tls: $tls, host: $host),
            5,
        );
    }

    private function check(AuditCheckInterface $check, ?string $username = null): AuditFinding
    {
        $findings = $check->run($this->context($username));
        self::assertCount(1, $findings);

        return $findings[0];
    }

    /**
     * Uses the read-only account by default, as recommended to users.
     */
    private function context(?string $username = null): AuditContext
    {
        return (new AuditContextFactory(new ConnectionFactory()))->create(new Configuration(
            $this->configuration(
                $this->environment('PASSWORD'),
                $username ?? $this->globalEnvironment('AUDIT_TEST_READONLY_USERNAME'),
            ),
            new AuditConfiguration('free', 5, 20),
            new ReportConfiguration('html', 'unused.html'),
        ));
    }

    private function configuration(
        string $password,
        ?string $username = null,
        ?TlsConfiguration $tls = null,
        ?string $host = null,
    ): DatabaseConfiguration {
        return new DatabaseConfiguration(
            driver: $this->driver()->value,
            host: $host ?? $this->environment('HOST'),
            port: (int) $this->environment('PORT'),
            database: $this->environment('DATABASE'),
            username: $username ?? $this->environment('USERNAME'),
            password: new Secret($password),
            prefix: 'mdl_',
            tls: $tls,
        );
    }

    private function environment(string $name): string
    {
        return $this->globalEnvironment(sprintf('AUDIT_TEST_%s_%s', $this->environmentPrefix(), $name));
    }

    protected function globalEnvironment(string $variable): string
    {
        $value = getenv($variable);

        if ($value === false || $value === '') {
            self::markTestSkipped(sprintf('Environment variable %s is not set.', $variable));
        }

        return $value;
    }
}
