<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use MoodleDbAuditKit\Database\ConnectionException;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\DTO\TlsConfiguration;
use MoodleDbAuditKit\DTO\TlsMode;
use MoodleDbAuditKit\Tests\Fixtures\ConfigurationFixture;
use MoodleDbAuditKit\Tests\Fixtures\RecordingConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class ConnectionFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function drivers(): iterable
    {
        yield 'mysql' => ['mysql', 3306, 'mysql:host=127.0.0.1;port=3306;dbname=moodle;charset=utf8mb4'];
        yield 'pgsql' => ['pgsql', 5432, 'pgsql:host=127.0.0.1;port=5432;dbname=moodle'];
    }

    #[DataProvider('drivers')]
    public function testConnectsWithExpectedDsnAndOptions(string $driver, int $port, string $expectedDsn): void
    {
        $pdo = $this->createStub(PDO::class);
        $received = [];
        $factory = new ConnectionFactory(
            ['mysql', 'pgsql'],
            function (string $dsn, string $username, string $password, array $options) use ($pdo, &$received): PDO {
                $received = [$dsn, $username, $password, $options];

                return $pdo;
            },
        );

        $connection = $factory->create(ConfigurationFixture::database(driver: $driver, port: $port), 7);

        self::assertSame($pdo, $connection);
        self::assertSame([
            $expectedDsn,
            'moodle_audit',
            ConfigurationFixture::PASSWORD,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 7,
            ],
        ], $received);
    }

    public function testRejectsUnsupportedDriverBeforeConnecting(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Unsupported database driver "sqlite". Supported drivers: mysql, pgsql.');

        $this->factoryThatMustNotConnect(['sqlite', 'mysql', 'pgsql'])
            ->create(ConfigurationFixture::database(driver: 'sqlite'), 5);
    }

    public function testReportsMissingPdoDriverBeforeConnecting(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('"pdo_pgsql" is not installed or enabled');

        $this->factoryThatMustNotConnect(['mysql'])
            ->create(ConfigurationFixture::database(driver: 'pgsql'), 5);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dsnInjections(): iterable
    {
        yield 'host' => ['localhost;unix_socket=/tmp/x', 'moodle'];
        yield 'database' => ['localhost', 'moodle host=evil'];
    }

    #[DataProvider('dsnInjections')]
    public function testRejectsDsnInjectionBeforeConnecting(string $host, string $database): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('not allowed in a DSN');

        $this->factoryThatMustNotConnect(['mysql'])
            ->create(ConfigurationFixture::database(host: $host, database: $database), 5);
    }

    public function testConnectionFailureDoesNotRevealThePassword(): void
    {
        $factory = new ConnectionFactory(
            ['mysql'],
            static fn (string $dsn, string $username, string $password): PDO => throw new PDOException(
                "Access denied using $password",
            ),
        );

        try {
            $factory->create(ConfigurationFixture::database(), 5);
            self::fail('The connection should have failed.');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Access denied using ********', $exception->getMessage());
            self::assertStringContainsString('"moodle" at 127.0.0.1:3306', $exception->getMessage());
            self::assertStringNotContainsString(ConfigurationFixture::PASSWORD, $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public function testPostgreSqlTlsBecomesDsnParameters(): void
    {
        $dsn = null;
        $factory = new ConnectionFactory(['pgsql'], function (string $received) use (&$dsn): PDO {
            $dsn = $received;

            return $this->createStub(PDO::class);
        });

        $factory->create(ConfigurationFixture::database(
            driver: 'pgsql',
            port: 5432,
            tls: new TlsConfiguration(TlsMode::VerifyFull, '/ca.pem', '/cert.pem', '/key.pem'),
        ), 5);

        self::assertSame(
            'pgsql:host=127.0.0.1;port=5432;dbname=moodle;sslmode=verify-full;gssencmode=disable'
            . ';sslrootcert=/ca.pem;sslcert=/cert.pem;sslkey=/key.pem',
            $dsn,
        );
    }

    /**
     * @return iterable<string, array{TlsConfiguration, list<mixed>}>
     */
    public static function mySqlTls(): iterable
    {
        yield 'verify-full' => [new TlsConfiguration(TlsMode::VerifyFull, '/ca.pem'), [true, '/ca.pem']];
        yield 'client certificate' => [
            new TlsConfiguration(TlsMode::VerifyFull, '/ca.pem', '/cert.pem', '/key.pem'),
            [true, '/ca.pem', '/cert.pem', '/key.pem'],
        ];
        // Without a second option the driver would silently not use TLS.
        yield 'require' => [new TlsConfiguration(TlsMode::Require), [false, 'DEFAULT']];
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('mySqlTls')]
    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlTlsBecomesDriverOptions(TlsConfiguration $tls, array $expected): void
    {
        $received = [];
        $connection = new RecordingConnection(['Ssl_cipher' => [['Value' => 'TLS_AES_256_GCM_SHA384']]]);
        $factory = new ConnectionFactory(
            ['mysql'],
            static function (string $dsn, string $user, string $password, array $options) use (
                $connection,
                &$received,
            ): PDO {
                $received = $options;

                return $connection;
            },
        );

        self::assertSame($connection, $factory->create(ConfigurationFixture::database(tls: $tls), 5));
        self::assertSame($expected, array_slice($received, 4));
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testRejectsUnencryptedMySqlSessionWhenTlsWasRequested(): void
    {
        $connection = new RecordingConnection(['Ssl_cipher' => [['Value' => '']]]);
        $factory = new ConnectionFactory(['mysql'], static fn (): PDO => $connection);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('did not confirm that the connection is encrypted');

        $factory->create(ConfigurationFixture::database(tls: new TlsConfiguration(TlsMode::Require)), 5);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testRejectsTlsModesThatMySqlCannotHonor(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('does not support the TLS mode "verify-ca"');

        $this->factoryThatMustNotConnect(['mysql'])->create(
            ConfigurationFixture::database(tls: new TlsConfiguration(TlsMode::VerifyCa, '/ca.pem')),
            5,
        );
    }

    public function testTlsFailureDoesNotRevealPaths(): void
    {
        $factory = new ConnectionFactory(['pgsql'], static fn (): PDO => throw new PDOException(
            'could not load private key file "/secret-dir/key.pem"',
        ));

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('using TLS: could not load private key file "[path hidden]"');

        $factory->create(ConfigurationFixture::database(driver: 'pgsql', tls: new TlsConfiguration(
            TlsMode::VerifyFull,
            '/secret-dir/ca.pem',
            '/secret-dir/cert.pem',
            '/secret-dir/key.pem',
        )), 5);
    }

    /**
     * @param list<string> $availableDrivers
     */
    private function factoryThatMustNotConnect(array $availableDrivers): ConnectionFactory
    {
        return new ConnectionFactory(
            $availableDrivers,
            static fn (): PDO => self::fail('No connection should be attempted.'),
        );
    }
}
