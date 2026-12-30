<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use LogicException;
use MoodleDbAuditKit\Application;
use MoodleDbAuditKit\Check\DatabaseStatisticsCheck;
use MoodleDbAuditKit\Check\IndexInventoryCheck;
use MoodleDbAuditKit\Check\LargestTablesCheck;
use MoodleDbAuditKit\Check\TableStorageCheck;
use MoodleDbAuditKit\Command\AuditCommand;
use MoodleDbAuditKit\Command\ExitCode;
use MoodleDbAuditKit\Command\FindingRenderer;
use MoodleDbAuditKit\Configuration\ConfigurationLoader;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Database\ConnectionLostException;
use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\Database\MetadataReader;
use MoodleDbAuditKit\Database\MetadataUnavailableException;
use MoodleDbAuditKit\Database\PostgreSqlAdapter;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TablePresence;
use MoodleDbAuditKit\DTO\TableSize;
use MoodleDbAuditKit\Tests\Fixtures\LockTimeoutObserver;
use MoodleDbAuditKit\Tests\Fixtures\TerminatedConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

final class PostgreSqlMetadataTest extends MetadataTestCase
{
    public static function setUpBeforeClass(): void
    {
        $admin = self::admin('postgres');
        self::dropFixtures($admin);
        $admin->exec('CREATE DATABASE audit_kit_test');
        $admin->exec("CREATE ROLE audit_kit_reader LOGIN PASSWORD 'dev-only-fixture-password'");
        $admin->exec("CREATE ROLE audit_kit_restricted LOGIN PASSWORD 'dev-only-fixture-password'");

        $fixture = self::admin(self::DATABASE);
        $fixture->exec(<<<'SQL'
            CREATE TABLE akt_user (
                id BIGINT PRIMARY KEY,
                username VARCHAR(100) NOT NULL,
                email VARCHAR(100) NOT NULL,
                city VARCHAR(100) NOT NULL,
                deleted SMALLINT NOT NULL DEFAULT 0
            );
            CREATE UNIQUE INDEX user_name_ix ON akt_user (username);
            CREATE INDEX user_composite_ix ON akt_user (city, email DESC, id);
            CREATE INDEX user_include_ix ON akt_user (email) INCLUDE (city, username);
            CREATE INDEX user_partial_ix ON akt_user (city) WHERE deleted = 0;
            CREATE INDEX user_expression_ix ON akt_user (lower(email), city, (id + 1));
            CREATE INDEX user_hash_ix ON akt_user USING hash (city);
            INSERT INTO akt_user VALUES (1, 'a', 'a', 'same'), (2, 'b', 'b', 'same');
            CREATE VIEW akt_user_view AS SELECT id FROM akt_user;
            CREATE TABLE akt_course (id BIGINT PRIMARY KEY);
            CREATE TABLE akt_context (id BIGINT PRIMARY KEY);
            CREATE TABLE akt_config (id BIGINT PRIMARY KEY);
            CREATE TABLE akt_course_modules (id BIGINT PRIMARY KEY);
            CREATE TABLE akt_task_scheduled (id BIGINT PRIMARY KEY);
            CREATE TABLE akt_logstore_standard_log (id BIGINT PRIMARY KEY, other TEXT);
            INSERT INTO akt_logstore_standard_log SELECT i, repeat(md5(i::text), 20) FROM generate_series(1, 900) i;
            ANALYZE akt_logstore_standard_log;
            CREATE TABLE akt_noindex (id BIGINT, other TEXT);
            INSERT INTO akt_noindex SELECT id, other FROM akt_logstore_standard_log WHERE id <= 300;
            CREATE TABLE akt_part (id BIGINT, t INT) PARTITION BY RANGE (t);
            CREATE TABLE akt_part_1 PARTITION OF akt_part FOR VALUES FROM (0) TO (1000);
            INSERT INTO akt_part SELECT i, i FROM generate_series(1, 900) i;
            CREATE TABLE akt_expr (id INT, "Two  Words" TEXT, j JSONB);
            CREATE INDEX expr_case_ix ON akt_expr ((CASE WHEN id > 1 THEN 'a  b' ELSE "Two  Words" END));
            CREATE INDEX expr_nulls_ix ON akt_expr (id DESC NULLS LAST, "Two  Words" NULLS FIRST, j DESC);
            CREATE INDEX expr_question_ix ON akt_expr (id)
                WHERE CASE WHEN j ? 'k  k' THEN true ELSE "Two  Words" = E'line\nbreak' END;
            CREATE INDEX expr_notready_ix ON akt_expr (id);
            -- An interrupted build leaves an index that is also invalid. The flag is tested separately here.
            UPDATE pg_index SET indisready = false WHERE indexrelid = 'expr_notready_ix'::regclass;
            -- Not a system schema, although "_" is a wildcard for LIKE.
            CREATE SCHEMA pgx;
            CREATE TABLE pgx.akt_tie (id BIGINT);
            CREATE TABLE akt_tie_c (id BIGINT);
            CREATE TABLE akt_tie_a (id BIGINT);
            CREATE TABLE akt_tie_b (id BIGINT);
            CREATE SCHEMA elsewhere;
            CREATE TABLE elsewhere.akt_tie_a (id BIGINT);
            CREATE TABLE elsewhere.akt_user (id BIGINT PRIMARY KEY);
            CREATE TABLE elsewhere.akt_only_elsewhere (id BIGINT PRIMARY KEY);
            CREATE SCHEMA hidden;
            CREATE TABLE hidden.akt_only_hidden (id BIGINT PRIMARY KEY);
            GRANT USAGE ON SCHEMA elsewhere TO audit_kit_reader;
            REVOKE USAGE ON SCHEMA public FROM PUBLIC;
            GRANT USAGE ON SCHEMA public TO audit_kit_reader;
            GRANT SELECT ON akt_config TO audit_kit_reader;
            SQL);

        try {
            // Fails because of the duplicates and leaves an invalid index behind.
            $fixture->exec('CREATE UNIQUE INDEX CONCURRENTLY user_invalid_ix ON akt_user (city)');
            self::fail('The index should not have been built.');
        } catch (PDOException) {
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::dropFixtures(self::admin('postgres'));
    }

    public function testIndexInventory(): void
    {
        $indexes = array_filter(
            $this->indexesOf('akt_user'),
            static fn (string $name): bool => str_starts_with($name, 'user_') || $name === 'akt_user_pkey',
            ARRAY_FILTER_USE_KEY,
        );

        self::assertCount(8, $indexes);
        self::assertTrue($indexes['akt_user_pkey']->primary);
        self::assertTrue($indexes['user_name_ix']->unique);
        self::assertFalse($indexes['user_name_ix']->primary);
        self::assertSame(['city', 'email DESC', 'id'], $indexes['user_composite_ix']->keyColumns);
        self::assertSame([], $indexes['user_composite_ix']->engineDetails['included_columns']);
        self::assertSame('', $indexes['user_composite_ix']->engineDetails['partial_predicate']);
        self::assertSame(['email'], $indexes['user_include_ix']->keyColumns);
        self::assertSame(['city', 'username'], $indexes['user_include_ix']->engineDetails['included_columns']);
        self::assertSame(['city'], $indexes['user_partial_ix']->keyColumns);
        self::assertSame('(deleted = 0)', $indexes['user_partial_ix']->engineDetails['partial_predicate']);
        self::assertCount(3, $indexes['user_expression_ix']->keyColumns);
        self::assertStringStartsWith('(lower(', $indexes['user_expression_ix']->keyColumns[0]);
        self::assertSame(['city', '(id + 1)'], array_slice($indexes['user_expression_ix']->keyColumns, 1));
        self::assertSame('hash', $indexes['user_hash_ix']->type);
        self::assertTrue($indexes['user_hash_ix']->usable);
        self::assertFalse($indexes['user_invalid_ix']->usable);
        self::assertFalse($indexes['user_invalid_ix']->engineDetails['valid']);
    }

    public function testExpressionsAreReadable(): void
    {
        $indexes = $this->indexesOf('akt_expr');

        self::assertSame(
            ["(CASE WHEN id > 1 THEN 'a  b'::text ELSE \"Two  Words\" END)"],
            $indexes['expr_case_ix']->keyColumns,
        );
        self::assertSame(
            ['id DESC NULLS LAST', '"Two  Words" NULLS FIRST', 'j DESC'],
            $indexes['expr_nulls_ix']->keyColumns,
        );
        self::assertSame(
            "CASE WHEN (j ? 'k  k'::text) THEN true ELSE (\"Two  Words\" = 'line\nbreak'::text) END",
            $indexes['expr_question_ix']->engineDetails['partial_predicate'],
        );
    }

    public function testPartitionedTableIsNotPresentedAsEmpty(): void
    {
        $report = $this->context()->adapter->getTableStorage(1000);
        $partitioned = [];

        foreach ($report->tables as $table) {
            $partitioned[$table->table] = $table->engineDetails['partitioned'];
        }

        self::assertTrue($partitioned['akt_part']);
        self::assertFalse($partitioned['akt_part_1']);
        self::assertFalse($partitioned['akt_tie_a']);
        self::assertStringContainsString('do not mean that it is empty', implode(' ', $report->notes));
    }

    public function testTemporaryTablesOfOtherSessionsAreNotSelected(): void
    {
        $adapter = $this->context()->adapter;
        $before = $adapter->getLargestTables(1000);
        $session = self::admin(self::DATABASE);
        $session->exec(<<<'SQL'
            CREATE TEMP TABLE akt_temporary (id BIGINT PRIMARY KEY, other TEXT);
            INSERT INTO akt_temporary SELECT i, repeat(md5(i::text), 20) FROM generate_series(1, 3000) i;
            SQL);
        $size = $session->query("SELECT pg_total_relation_size('akt_temporary')");
        self::assertNotFalse($size);
        self::assertGreaterThan($before->tables[0]->totalBytes, $size->fetchColumn());

        self::assertEquals($before, $adapter->getLargestTables(1000));
        $this->testAllChecksSelectTheSameTables();
        self::assertContains('pgx', array_map(
            static fn (TableSize $table): string => $table->schema,
            $before->tables,
        ));
    }

    public function testLockedTableDoesNotBlockTheAudit(): void
    {
        $context = $this->context();
        $session = $this->lock('akt_logstore_standard_log', '15s');

        try {
            foreach (self::lockSensitiveChecks() as $check) {
                $start = microtime(true);
                $finding = $check->run($context)[0];

                self::assertLessThan(4.0, microtime(true) - $start);
                self::assertSame(Severity::Unknown, $finding->severity);
                self::assertStringContainsString('locked by another session', $finding->description);
                self::assertFalse($context->connection->inTransaction());
            }
        } finally {
            // Closes the connection, which also ends the transaction.
            $session = null;
        }

        self::assertSame(Severity::Info, (new TableStorageCheck())->run($context)[0]->severity);
        self::assertSame('0', $this->value($context->connection, 'SHOW lock_timeout'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lockTimeouts(): iterable
    {
        yield 'unlimited' => ['0', '2000'];
        yield 'stricter, milliseconds' => ['200ms', '200'];
        yield 'stricter, seconds' => ['1s', '1000'];
        yield 'equal' => ['2s', '2000'];
        yield 'longer' => ['5s', '2000'];
        yield 'longer, minutes' => ['1min', '2000'];
    }

    #[DataProvider('lockTimeouts')]
    public function testLockTimeoutIsLimitedButNeverLoosenedAndRestored(string $configured, string $expected): void
    {
        $connection = new LockTimeoutObserver(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                self::environment('HOST'),
                self::environment('PORT'),
                self::DATABASE,
            ),
            self::READER,
            self::PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $connection->exec("SET lock_timeout = '$configured'");
        $original = $connection->lockTimeout();
        $reader = new MetadataReader($connection);
        $adapter = new PostgreSqlAdapter($reader);

        foreach (['getLargestTables', 'getTableStorage', 'getIndexes', 'getStatistics'] as $method) {
            $connection->observed = [];
            $adapter->$method(5);

            self::assertSame([$expected], array_values(array_unique($connection->observed)), $method);
            self::assertSame($original, $connection->lockTimeout());
        }

        // Fails while the query runs, so the transaction is rolled back.
        try {
            $reader->withLockTimeout("SELECT set_config('lock_timeout', '7s', true)")->rows('SELECT 1 / 0');
            self::fail('The query should have failed.');
        } catch (MetadataUnavailableException $exception) {
            self::assertStringContainsString('22012', $exception->getMessage());
        }

        self::assertFalse($connection->inTransaction());
        self::assertSame($original, $connection->lockTimeout());
    }

    public function testLostConnectionIsReportedAsSuch(): void
    {
        $context = $this->context();
        $backend = $this->value($context->connection, 'SELECT pg_backend_pid()');
        $admin = self::admin(self::DATABASE);
        $reader = (new MetadataReader($context->connection))->withLockTimeout(
            "SELECT set_config('lock_timeout', '2s', true)",
        );

        // The connection ends itself, so it is lost while the query runs.
        $admin->exec('GRANT pg_signal_backend TO ' . self::READER);

        try {
            $reader->rows('SELECT pg_terminate_backend(pg_backend_pid())');
            self::fail('The connection should have been lost.');
        } catch (ConnectionLostException $exception) {
            self::assertStringContainsString('SQLSTATE', $exception->getMessage());
        } finally {
            $admin->exec('REVOKE pg_signal_backend FROM ' . self::READER);
        }

        self::assertSame('0', $this->value(
            $admin,
            "SELECT count(*) FROM pg_stat_activity WHERE pid = $backend",
        ));

        // PDO claims that the lost connection is in a transaction.
        self::assertTrue($context->connection->inTransaction());

        $this->expectException(ConnectionLostException::class);
        $reader->rows('SELECT 1');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function optionalQueries(): iterable
    {
        yield 'last query of the audit' => ['pg_is_in_recovery()', 'ACC-001'];
        yield 'settings of the statistics' => ["current_setting('track_counts')", 'DB-007'];
    }

    #[DataProvider('optionalQueries')]
    public function testAuditFailsWhenTheConnectionIsLostDuringAnOptionalQuery(string $fragment, string $code): void
    {
        $connection = null;
        $connector = function (
            string $dsn,
            string $username,
            string $password,
            array $options,
        ) use (&$connection, $fragment): PDO {
            $connection = new TerminatedConnection($dsn, $username, $password, $options);
            $connection->fragment = $fragment;
            $connection->terminate = function (string $backend): void {
                $this->value(self::admin(self::DATABASE), "SELECT pg_terminate_backend($backend, 5000)");
            };

            return $connection;
        };
        $tester = new CommandTester(new AuditCommand(
            new ConfigurationLoader(),
            new AuditContextFactory(new ConnectionFactory(connector: $connector)),
            Application::checks(),
            new FindingRenderer(),
        ));

        $exitCode = $this->withConfigurationFile(
            static fn (string $file): int => $tester->execute(['--config' => $file]),
        );
        $text = $tester->getDisplay(true);
        preg_match_all('/^\[([A-Z]+)\] ([A-Z]+-\d{3}) /m', $text, $matches);

        self::assertSame(ExitCode::CONNECTION_FAILED, $exitCode);
        self::assertSame($code, $matches[2][array_key_last($matches[2])] ?? null);
        self::assertSame('UNKNOWN', $matches[1][array_key_last($matches[1])] ?? null);
        self::assertStringEndsWith("The database connection was lost. The audit was not completed.\n", $text);

        foreach ([self::PASSWORD, self::READER, self::environment('HOST') . ';', 'pgsql:'] as $detail) {
            self::assertStringNotContainsString($detail, $text);
        }

        // Nothing is sent after the query that failed.
        self::assertInstanceOf(TerminatedConnection::class, $connection);
        self::assertSame(['query'], $connection->sent);
    }

    public function testChecksAfterALostConnectionAreUnknown(): void
    {
        $context = $this->context();
        $backend = $this->value($context->connection, 'SELECT pg_backend_pid()');
        $this->value(self::admin(self::DATABASE), "SELECT pg_terminate_backend($backend, 5000)");

        foreach (self::lockSensitiveChecks() as $check) {
            $finding = $check->run($context)[0];
            self::assertSame(Severity::Unknown, $finding->severity);
            self::assertStringContainsString('The database connection was lost.', $finding->description);
        }
    }

    public function testDoesNotEndATransactionOfTheCaller(): void
    {
        $context = $this->context();
        $context->connection->beginTransaction();
        $before = $this->value($context->connection, 'SELECT pg_current_xact_id()');

        try {
            (new PostgreSqlAdapter(new MetadataReader($context->connection)))->getTableStorage(5);
            self::fail('The transaction should have been noticed.');
        } catch (LogicException) {
        }

        self::assertTrue($context->connection->inTransaction());
        self::assertSame($before, $this->value($context->connection, 'SELECT pg_current_xact_id()'));
        self::assertSame('0', $this->value($context->connection, 'SHOW lock_timeout'));
        $context->connection->rollBack();
    }

    public function testAuditThroughATransactionPoolerLeavesNothingBehind(): void
    {
        $context = $this->context(server: 'POOLER_');
        $other = $this->pooledClient();
        $backend = $this->value($context->connection, 'SELECT pg_backend_pid()');

        foreach (Application::checks()->all() as $check) {
            foreach ($check->run($context) as $finding) {
                self::assertNotSame(Severity::Critical, $finding->severity);
                self::assertStringNotContainsString('did not answer', $finding->description, $finding->code);
            }

            $this->assertUntouched($other, $backend);
        }

        // The other client may wait longer than the audit does.
        $session = $this->lock('akt_config', '3s');
        $start = microtime(true);
        self::assertSame('no rows', $this->value($other, "SELECT coalesce(max(id)::text, 'no rows') FROM akt_config"));
        self::assertGreaterThan(2.3, microtime(true) - $start);
        unset($session);
    }

    public function testLockTimeoutThroughATransactionPoolerLeavesNothingBehind(): void
    {
        $context = $this->context(server: 'POOLER_');
        $other = $this->pooledClient();
        $backend = $this->value($context->connection, 'SELECT pg_backend_pid()');
        $session = $this->lock('akt_logstore_standard_log', '10s');

        $finding = (new TableStorageCheck())->run($context)[0];
        self::assertSame(Severity::Unknown, $finding->severity);
        self::assertStringContainsString('locked by another session', $finding->description);
        $this->assertUntouched($other, $backend);

        unset($session);
        self::assertSame(Severity::Info, (new TableStorageCheck())->run($context)[0]->severity);
        $this->assertUntouched($other, $backend);
    }

    public function testUnusableIndexesAreReportedEvenOutsideTheLimit(): void
    {
        $unusable = [];

        foreach ($this->context()->adapter->getIndexes(1)->indexes as $index) {
            if (!$index->usable) {
                $unusable[] = "$index->table.$index->name";
            }
        }

        self::assertSame(['akt_expr.expr_notready_ix', 'akt_user.user_invalid_ix'], $unusable);

        $finding = $this->check(new IndexInventoryCheck());
        self::assertSame(Severity::Warning, $finding->severity);
        self::assertSame(
            ['expr_notready_ix on public.akt_expr', 'user_invalid_ix on public.akt_user'],
            $finding->evidence['invalid_or_not_ready'],
        );
    }

    public function testStorageDistinguishesSchemasAndToast(): void
    {
        $schemas = [];

        foreach ($this->context()->adapter->getTableStorage(1000)->tables as $table) {
            self::assertIsInt($table->engineDetails['toast_bytes']);

            if ($table->table === 'akt_user') {
                $schemas[] = $table->schema;
            }
        }

        sort($schemas);
        self::assertSame(['elsewhere', 'public'], $schemas);
    }

    public function testStatisticsReportMaintenance(): void
    {
        $finding = $this->check(new DatabaseStatisticsCheck());

        self::assertSame(Severity::Info, $finding->severity);

        $table = $this->context()->adapter->getStatistics(1)->tables[0];
        self::assertSame('akt_logstore_standard_log', $table->table);
        self::assertIsInt($table->values['estimated_live_rows']);
        self::assertIsInt($table->values['estimated_dead_rows']);
        self::assertIsString($table->values['last_analyze']);
        self::assertMatchesRegularExpression(
            '/\A(not recorded|\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC)\z/',
            $table->values['last_analyze'],
        );
        self::assertSame('not recorded', $table->values['last_vacuum']);
    }

    public function testOnlyTheSearchPathCountsAsPresent(): void
    {
        $recognition = $this->context()->adapter->recognizeTables([
            'akt_user',
            'akt_only_elsewhere',
            'akt_only_hidden',
            'akt_user_view',
            'akt_absent',
        ]);

        self::assertSame(['public'], $recognition->inspectedSchemas);
        self::assertSame([
            'akt_user' => TablePresence::Present,
            'akt_only_elsewhere' => TablePresence::Missing,
            'akt_only_hidden' => TablePresence::Unknown,
            'akt_user_view' => TablePresence::Missing,
            'akt_absent' => TablePresence::Missing,
        ], $recognition->tables);
        self::assertSame([
            'akt_only_elsewhere' => ['elsewhere'],
            'akt_only_hidden' => ['hidden'],
            'akt_user' => ['elsewhere'],
        ], $recognition->otherSchemas);
    }

    /**
     * @return list<AuditCheckInterface>
     */
    private static function lockSensitiveChecks(): array
    {
        return [
            new LargestTablesCheck(),
            new TableStorageCheck(),
            new IndexInventoryCheck(),
            new DatabaseStatisticsCheck(),
        ];
    }

    /**
     * The server ends the transaction after the given time, so that a missing limit fails a test
     * instead of blocking it.
     */
    private function lock(string $table, string $duration): PDO
    {
        $session = self::admin(self::DATABASE);
        $session->exec("SET idle_in_transaction_session_timeout = '$duration'");
        $session->beginTransaction();
        $session->exec("LOCK TABLE $table IN ACCESS EXCLUSIVE MODE");

        return $session;
    }

    /**
     * Another client of the pooler, like Moodle. The pooler decides about the account.
     */
    private function pooledClient(): PDO
    {
        return new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                self::environment('POOLER_HOST'),
                self::environment('POOLER_PORT'),
                self::DATABASE,
            ),
            'another_client',
            '',
            // Emulation keeps this client from preparing statements itself.
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true],
        );
    }

    private function assertUntouched(PDO $client, string $backend): void
    {
        self::assertSame($backend, $this->value($client, 'SELECT pg_backend_pid()'), 'Not the same server connection.');
        self::assertSame('0', $this->value($client, 'SHOW lock_timeout'));
        self::assertSame('0', $this->value($client, 'SELECT count(*) FROM pg_prepared_statements'));
    }

    private function value(PDO $connection, string $sql): string
    {
        $result = $connection->query($sql);
        self::assertNotFalse($result);
        $value = $result->fetchColumn();

        return is_scalar($value) ? (string) $value : '';
    }

    protected static function driver(): DatabaseDriver
    {
        return DatabaseDriver::PostgreSql;
    }

    protected static function environmentPrefix(): string
    {
        return 'PGSQL';
    }

    private static function dropFixtures(PDO $admin): void
    {
        $admin->exec('DROP DATABASE IF EXISTS audit_kit_test WITH (FORCE)');
        $admin->exec('DROP ROLE IF EXISTS audit_kit_reader');
        $admin->exec('DROP ROLE IF EXISTS audit_kit_restricted');
    }
}
