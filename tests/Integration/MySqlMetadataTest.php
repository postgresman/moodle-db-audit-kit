<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use MoodleDbAuditKit\Check\DatabaseStatisticsCheck;
use MoodleDbAuditKit\Check\IndexInventoryCheck;
use MoodleDbAuditKit\Check\TableStorageCheck;
use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\Severity;

final class MySqlMetadataTest extends MetadataTestCase
{
    public static function setUpBeforeClass(): void
    {
        $admin = self::admin('mysql');
        self::dropFixtures($admin);

        foreach (
            [
                'CREATE DATABASE audit_kit_test',
                'USE audit_kit_test',
                <<<'SQL'
                CREATE TABLE akt_user (
                    id BIGINT PRIMARY KEY,
                    username VARCHAR(100) NOT NULL,
                    email VARCHAR(100) NOT NULL,
                    city VARCHAR(100) NOT NULL,
                    description TEXT,
                    UNIQUE KEY user_name_ix (username),
                    KEY user_composite_ix (city, email DESC, id),
                    KEY user_prefix_ix (description(20)),
                    KEY user_expression_ix ((lower(email)), city),
                    KEY user_invisible_ix (email) INVISIBLE
                )
                SQL,
                'CREATE VIEW akt_user_view AS SELECT id FROM akt_user',
                'CREATE TABLE akt_course (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_context (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_config (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_course_modules (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_task_scheduled (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_logstore_standard_log (id BIGINT PRIMARY KEY, other TEXT, KEY o_ix (other(100)))',
                'INSERT INTO akt_logstore_standard_log WITH RECURSIVE n (i) AS '
                    . '(SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 900) SELECT i, REPEAT(MD5(i), 20) FROM n',
                'CREATE TABLE akt_noindex (id BIGINT, other TEXT)',
                'INSERT INTO akt_noindex SELECT id, other FROM akt_logstore_standard_log WHERE id <= 300',
                'CREATE TABLE akt_tie_b (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_tie_a (id BIGINT PRIMARY KEY)',
                'CREATE TABLE akt_shape (id BIGINT PRIMARY KEY, g POINT NOT NULL SRID 0, SPATIAL KEY shape_ix (g))',
                'ANALYZE TABLE akt_logstore_standard_log, akt_noindex',
                "CREATE USER audit_kit_reader IDENTIFIED BY 'dev-only-fixture-password'",
                'GRANT SELECT ON audit_kit_test.* TO audit_kit_reader',
                "CREATE USER audit_kit_restricted IDENTIFIED BY 'dev-only-fixture-password'",
                // Allows connecting to the database without showing its tables.
                'GRANT EXECUTE ON audit_kit_test.* TO audit_kit_restricted',
            ] as $statement
        ) {
            $result = $admin->query($statement);
            self::assertNotFalse($result);
            $result->closeCursor();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::dropFixtures(self::admin('mysql'));
    }

    public function testIndexInventory(): void
    {
        $indexes = $this->indexesOf('akt_user');

        self::assertCount(6, $indexes);
        self::assertTrue($indexes['PRIMARY']->primary);
        self::assertTrue($indexes['PRIMARY']->unique);
        self::assertTrue($indexes['user_name_ix']->unique);
        self::assertFalse($indexes['user_name_ix']->primary);
        self::assertFalse($indexes['user_composite_ix']->unique);
        self::assertSame('BTREE', $indexes['user_composite_ix']->type);
        self::assertSame(['city', 'email DESC', 'id'], $indexes['user_composite_ix']->keyColumns);
        self::assertSame(['description(20)'], $indexes['user_prefix_ix']->keyColumns);
        self::assertSame(['(lower(`email`))', 'city'], $indexes['user_expression_ix']->keyColumns);
        self::assertFalse($indexes['user_invisible_ix']->engineDetails['visible']);
        self::assertTrue($indexes['user_name_ix']->engineDetails['visible']);
        self::assertSame(Severity::Info, $this->check(new IndexInventoryCheck())->severity);
    }

    public function testSpatialIndexHasNoPrefixLength(): void
    {
        $index = $this->indexesOf('akt_shape')['shape_ix'];

        self::assertSame('SPATIAL', $index->type);
        self::assertSame(['g'], $index->keyColumns);
    }

    public function testStorageDetails(): void
    {
        $details = $this->context()->adapter->getTableStorage(1)->tables[0]->engineDetails;

        self::assertSame('InnoDB', $details['storage_engine']);
        self::assertIsInt($details['free_bytes']);
    }

    public function testStatisticsDoNotClaimFreshness(): void
    {
        $finding = $this->check(new DatabaseStatisticsCheck());

        self::assertSame(Severity::Info, $finding->severity);
        self::assertSame('not available', $finding->evidence['maintenance_history']);
        self::assertIsArray($finding->evidence['tables']);
        self::assertIsArray($finding->evidence['tables'][0]);
        self::assertIsInt($finding->evidence['tables'][0]['estimated_rows']);
        self::assertGreaterThan(0, $finding->evidence['tables'][0]['estimated_rows']);
        self::assertIsArray($finding->evidence['settings']);
        self::assertIsBool($finding->evidence['settings']['innodb_stats_persistent']);
        self::assertIsInt($finding->evidence['settings']['information_schema_stats_expiry_seconds']);
    }

    public function testHiddenTablesAreUnknown(): void
    {
        foreach ([new TableStorageCheck(), new IndexInventoryCheck(), new DatabaseStatisticsCheck()] as $check) {
            $finding = $this->check($check, self::RESTRICTED);

            self::assertSame(Severity::Unknown, $finding->severity, $finding->code);
            self::assertSame([], $finding->evidence);
        }
    }

    protected static function driver(): DatabaseDriver
    {
        return DatabaseDriver::MySql;
    }

    protected static function environmentPrefix(): string
    {
        return 'MYSQL';
    }

    private static function dropFixtures(\PDO $admin): void
    {
        $admin->exec('DROP DATABASE IF EXISTS audit_kit_test');
        $admin->exec('DROP USER IF EXISTS audit_kit_reader, audit_kit_restricted');
    }
}
