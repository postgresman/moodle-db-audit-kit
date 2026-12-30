<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Integration;

use Closure;
use MoodleDbAuditKit\Application;
use MoodleDbAuditKit\Check\SchemaRecognitionCheck;
use MoodleDbAuditKit\Check\TableStorageCheck;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Database\AuditContextFactory;
use MoodleDbAuditKit\Database\ConnectionFactory;
use MoodleDbAuditKit\Database\DatabaseDriver;
use MoodleDbAuditKit\DTO\AuditConfiguration;
use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Configuration;
use MoodleDbAuditKit\DTO\DatabaseConfiguration;
use MoodleDbAuditKit\DTO\IndexInfo;
use MoodleDbAuditKit\DTO\ReportConfiguration;
use MoodleDbAuditKit\DTO\Severity;
use MoodleDbAuditKit\DTO\TableSize;
use MoodleDbAuditKit\DTO\TableStatistics;
use MoodleDbAuditKit\DTO\TableStorage;
use MoodleDbAuditKit\Support\Secret;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Creates its own database and accounts with the AUDIT_TEST_<PREFIX>_ADMIN_* account, and drops them
 * afterwards. The application code never runs with that account.
 */
abstract class MetadataTestCase extends TestCase
{
    protected const DATABASE = 'audit_kit_test';
    protected const READER = 'audit_kit_reader';
    protected const RESTRICTED = 'audit_kit_restricted';
    protected const PASSWORD = 'dev-only-fixture-password';

    /** Not the default prefix. */
    protected const PREFIX = 'akt_';

    abstract protected static function driver(): DatabaseDriver;

    abstract protected static function environmentPrefix(): string;

    public function testTableStorageOfKnownTables(): void
    {
        $tables = $this->context()->adapter->getTableStorage(1000)->tables;
        $names = array_map(static fn (TableStorage $table): string => $table->table, $tables);

        self::assertSame('akt_logstore_standard_log', $names[0]);
        self::assertContains('akt_user', $names);
        self::assertNotContains('akt_user_view', $names);
        self::assertGreaterThan(100 * 1024, $tables[0]->dataBytes);
        self::assertGreaterThan(0, $tables[0]->indexBytes);
        self::assertGreaterThanOrEqual($tables[0]->dataBytes + $tables[0]->indexBytes, $tables[0]->totalBytes);
        self::assertGreaterThan(0, $this->context()->adapter->getLargestTables(1)->tables[0]->estimatedRows);

        $totals = array_map(static fn (TableStorage $table): ?int => $table->totalBytes, $tables);
        $sorted = $totals;
        rsort($sorted);
        self::assertSame($sorted, $totals);
        self::assertSame(Severity::Info, $this->check(new TableStorageCheck())->severity);
    }

    public function testLimitAppliesToTables(): void
    {
        $adapter = $this->context()->adapter;

        self::assertCount(1, $adapter->getTableStorage(1)->tables);
        self::assertCount(1, $adapter->getStatistics(1)->tables);
        self::assertNotContains(
            'akt_user',
            array_map(static fn (IndexInfo $index): string => $index->table, $this->usableIndexes(1)),
        );
    }

    public function testAuditCommandRunsAllChecks(): void
    {
        $application = Application::create();
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $exitCode = $this->withConfigurationFile(
            static fn (string $file): int => $tester->run(['command' => 'audit', '--config' => $file]),
        );

        $text = $tester->getDisplay();
        preg_match_all('/^\[[A-Z]+\] ([A-Z]+-\d{3}) /m', $text, $matches);

        self::assertSame(0, $exitCode);
        self::assertSame([
            'DB-001', 'DB-002', 'DB-003', 'DB-004', 'DB-005', 'DB-006', 'DB-007', 'DB-008', 'ACC-001',
        ], $matches[1]);
        self::assertSame(1, substr_count($text, 'can contain sensitive or personal values'));
        self::assertStringNotContainsString(self::PASSWORD, $text);
    }

    public function testAllChecksSelectTheSameTables(): void
    {
        $adapter = $this->context()->adapter;
        $everything = $this->names($adapter->getLargestTables(1000)->tables);

        self::assertGreaterThan(8, count($everything));
        self::assertNotSame($this->sorted($everything), $everything, 'Size and name order must differ.');

        foreach ([1, 2, 3, 5, 1000] as $limit) {
            $expected = array_slice($everything, 0, $limit);

            self::assertSame($expected, $this->names($adapter->getLargestTables($limit)->tables));
            self::assertSame($expected, $this->names($adapter->getTableStorage($limit)->tables));
            self::assertSame($expected, $this->names($adapter->getStatistics($limit)->tables));
            // The inventory is ordered by name.
            self::assertSame($this->sorted($expected), $this->sorted(array_values(array_unique([
                ...$this->names($this->usableIndexes($limit)),
                ...$adapter->getIndexes($limit)->tablesWithoutIndexes,
            ]))));
        }
    }

    public function testTablesOfEqualSizeAreOrderedByName(): void
    {
        $adapter = $this->context()->adapter;

        foreach ([$adapter->getLargestTables(1000), $adapter->getTableStorage(1000)] as $result) {
            $bySize = [];

            foreach ($result->tables as $table) {
                $bySize[$table->totalBytes ?? -1][] = "$table->schema.$table->table";
            }

            self::assertGreaterThan(4, max(0, ...array_map(count(...), $bySize)));

            foreach ($bySize as $names) {
                self::assertSame($this->sorted($names), $names);
            }
        }
    }

    public function testTableWithoutIndexesIsListed(): void
    {
        $tables = $this->context()->adapter->getIndexes(2)->tablesWithoutIndexes;

        self::assertCount(1, $tables);
        self::assertStringEndsWith('.akt_noindex', $tables[0]);
    }

    public function testRecognizesTablesWithConfiguredPrefix(): void
    {
        $finding = $this->check(new SchemaRecognitionCheck());

        self::assertSame(Severity::Pass, $finding->severity);
        self::assertSame('7 of 7 selected tables', $finding->evidence['matched']);
    }

    public function testDoesNotRecognizeTablesWithAnotherPrefix(): void
    {
        $finding = $this->check(new SchemaRecognitionCheck(), prefix: 'mdl_');

        self::assertNotSame(Severity::Pass, $finding->severity);
        self::assertSame('0 of 7 selected tables', $finding->evidence['matched']);
    }

    public function testRestrictedAccountDoesNotTurnIntoMissingTables(): void
    {
        $finding = $this->check(new SchemaRecognitionCheck(), self::RESTRICTED);

        self::assertSame(Severity::Unknown, $finding->severity);
        self::assertIsArray($finding->evidence['tables']);
        self::assertSame(
            array_fill(0, 7, 'not visible'),
            array_column($finding->evidence['tables'], 'status'),
        );
    }

    /**
     * @param Closure(string): int $run receives the path of a configuration for the test database
     */
    protected function withConfigurationFile(Closure $run): int
    {
        $file = tempnam(sys_get_temp_dir(), 'audit');
        self::assertNotFalse($file);
        file_put_contents($file, Yaml::dump([
            'database' => [
                'driver' => static::driver()->value,
                'host' => self::environment('HOST'),
                'port' => (int) self::environment('PORT'),
                'database' => self::DATABASE,
                'username' => self::READER,
                'password_env' => 'AUDIT_TEST_FIXTURE_PASSWORD',
                'prefix' => self::PREFIX,
            ],
            'audit' => ['profile' => 'free', 'timeout' => 5, 'top_tables' => 20],
            'report' => ['format' => 'html', 'output' => 'unused.html'],
        ]));
        putenv('AUDIT_TEST_FIXTURE_PASSWORD=' . self::PASSWORD);

        try {
            return $run($file);
        } finally {
            putenv('AUDIT_TEST_FIXTURE_PASSWORD');
            unlink($file);
        }
    }

    protected function check(
        AuditCheckInterface $check,
        string $username = self::READER,
        string $prefix = self::PREFIX,
    ): AuditFinding {
        $findings = $check->run($this->context($username, $prefix));
        self::assertCount(1, $findings);

        return $findings[0];
    }

    /**
     * @param string $server "" for the database server, or "POOLER_"
     */
    protected function context(
        string $username = self::READER,
        string $prefix = self::PREFIX,
        string $server = '',
    ): AuditContext {
        return (new AuditContextFactory(new ConnectionFactory()))->create(new Configuration(
            new DatabaseConfiguration(
                driver: static::driver()->value,
                host: self::environment($server . 'HOST'),
                port: (int) self::environment($server . 'PORT'),
                database: self::DATABASE,
                username: $username,
                password: new Secret(self::PASSWORD),
                prefix: $prefix,
            ),
            new AuditConfiguration('free', 5, 20),
            new ReportConfiguration('html', 'unused.html'),
        ));
    }

    /**
     * @return array<string, IndexInfo> keyed by index name
     */
    protected function indexesOf(string $table): array
    {
        $indexes = [];

        foreach ($this->context()->adapter->getIndexes(1000)->indexes as $index) {
            if ($index->table === $table) {
                $indexes[$index->name] = $index;
            }
        }

        return $indexes;
    }

    protected static function admin(string $database): PDO
    {
        return new PDO(
            sprintf(
                '%s:host=%s;port=%s;dbname=%s',
                static::driver()->value,
                self::environment('HOST'),
                self::environment('PORT'),
                $database,
            ),
            self::environment('ADMIN_USERNAME'),
            self::environment('ADMIN_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    protected static function environment(string $name): string
    {
        $variable = sprintf('AUDIT_TEST_%s_%s', static::environmentPrefix(), $name);
        $value = getenv($variable);

        if ($value === false || $value === '') {
            self::markTestSkipped(sprintf('Environment variable %s is not set.', $variable));
        }

        return $value;
    }

    /**
     * @param list<TableSize|TableStorage|TableStatistics|IndexInfo> $items
     *
     * @return list<string>
     */
    private function names(array $items): array
    {
        return array_map(static fn (object $item): string => "$item->schema.$item->table", $items);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @return list<IndexInfo>
     */
    private function usableIndexes(int $limit): array
    {
        return array_values(array_filter(
            $this->context()->adapter->getIndexes($limit)->indexes,
            static fn (IndexInfo $index): bool => $index->usable,
        ));
    }
}
