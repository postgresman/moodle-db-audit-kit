<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use MoodleDbAuditKit\Contracts\DatabaseAdapterInterface;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\DatabaseSize;
use MoodleDbAuditKit\DTO\IndexInfo;
use MoodleDbAuditKit\DTO\IndexInventory;
use MoodleDbAuditKit\DTO\LargestTables;
use MoodleDbAuditKit\DTO\SchemaRecognition;
use MoodleDbAuditKit\DTO\ServerInfo;
use MoodleDbAuditKit\DTO\StatisticsReport;
use MoodleDbAuditKit\DTO\StorageReport;
use MoodleDbAuditKit\DTO\TablePresence;
use MoodleDbAuditKit\DTO\TableSize;
use MoodleDbAuditKit\DTO\TableStatistics;
use MoodleDbAuditKit\DTO\TableStorage;

final class MySqlAdapter implements DatabaseAdapterInterface
{
    private const SERVER_SQL = 'SELECT VERSION() AS version, @@version_comment AS version_comment';

    private const SIZE_SQL = <<<'SQL'
        SELECT
            SUM(data_length + index_length) AS total_bytes,
            SUM(data_length) AS data_bytes,
            SUM(index_length) AS index_bytes
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
        SQL;

    // MySQL 8 returns information_schema column names in uppercase unless aliased.
    private const LARGEST_TABLES_SQL = <<<'SQL'
        SELECT
            table_schema AS schema_name,
            table_name AS relation_name,
            table_rows AS estimated_rows,
            data_length AS data_bytes,
            index_length AS index_bytes,
            data_length + index_length AS total_bytes
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
            AND table_type = 'BASE TABLE'
        ORDER BY total_bytes DESC, relation_name
        LIMIT :row_limit
        SQL;

    private const STORAGE_SQL = <<<'SQL'
        SELECT
            table_schema AS schema_name,
            table_name AS relation_name,
            engine AS storage_engine,
            data_length AS data_bytes,
            index_length AS index_bytes,
            data_length + index_length AS total_bytes,
            data_free AS free_bytes
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
            AND table_type = 'BASE TABLE'
        ORDER BY total_bytes DESC, relation_name
        LIMIT :row_limit
        SQL;

    // A selected table without indexes has one row without an index name.
    private const INDEXES_SQL = <<<'SQL'
        SELECT
            t.schema_name AS schema_name,
            t.relation_name AS relation_name,
            s.index_name AS index_name,
            s.non_unique AS non_unique,
            s.index_type AS index_type,
            s.seq_in_index AS ordinal,
            s.column_name AS column_name,
            s.expression AS expression,
            s.sub_part AS prefix_length,
            s.collation AS sort_order,
            s.cardinality AS estimated_cardinality,
            s.is_visible AS is_visible
        FROM (
            SELECT table_schema AS schema_name, table_name AS relation_name
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
                AND table_type = 'BASE TABLE'
            ORDER BY data_length + index_length DESC, table_name
            LIMIT :row_limit
        ) t
        LEFT JOIN information_schema.statistics s
            ON s.table_schema = t.schema_name AND s.table_name = t.relation_name
        ORDER BY schema_name, relation_name, index_name, ordinal
        SQL;

    private const STATISTICS_SQL = <<<'SQL'
        SELECT
            table_schema AS schema_name,
            table_name AS relation_name,
            engine AS storage_engine,
            table_rows AS estimated_rows,
            avg_row_length AS average_row_bytes
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
            AND table_type = 'BASE TABLE'
        ORDER BY data_length + index_length DESC, relation_name
        LIMIT :row_limit
        SQL;

    private const STATISTICS_SETTINGS_SQL = <<<'SQL'
        SELECT
            @@global.innodb_stats_persistent AS stats_persistent,
            @@global.innodb_stats_auto_recalc AS stats_auto_recalc,
            @@session.information_schema_stats_expiry AS stats_expiry
        SQL;

    private const DATABASE_SQL
        = 'SELECT DATABASE() AS schema_name, @@global.lower_case_table_names AS name_case';

    private const TABLE_NAMES_SQL = <<<'SQL'
        SELECT table_name AS relation_name
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
            AND table_type = 'BASE TABLE'
            AND table_name IN (%s)
        SQL;

    private const GRANTS_SQL = 'SHOW GRANTS';

    private const FLAGS_SQL = <<<'SQL'
        SELECT
            @@global.read_only AS server_read_only,
            @@global.super_read_only AS server_super_read_only,
            @@session.transaction_read_only AS session_transaction_read_only
        SQL;

    private const MEASUREMENT = 'Data and index pages from information_schema.tables. InnoDB values are '
        . 'approximate and may be cached for up to information_schema_stats_expiry seconds.';

    private const VISIBILITY = 'Only tables visible to the account are listed. MySQL hides tables on which the '
        . 'account has no privilege, so they cannot be told apart from tables that do not exist.';

    private const READ_PRIVILEGES = [
        'USAGE', 'SELECT', 'SHOW VIEW', 'SHOW DATABASES', 'SHOW_ROUTINE', 'PROCESS', 'REPLICATION CLIENT',
    ];

    private const WRITE_PRIVILEGES = [
        'ALL PRIVILEGES', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'INDEX', 'TRIGGER', 'EVENT',
        'CREATE VIEW', 'CREATE ROUTINE', 'ALTER ROUTINE', 'CREATE USER', 'CREATE ROLE', 'DROP ROLE',
        'CREATE TABLESPACE',
    ];

    public function __construct(private readonly MetadataReader $reader)
    {
    }

    public function ping(): void
    {
        $this->reader->row('SELECT 1 AS alive');
    }

    public function getServerInfo(): ServerInfo
    {
        $row = $this->reader->row(self::SERVER_SQL);
        $version = MetadataReader::toString($row['version'] ?? null);
        $comment = MetadataReader::toString($row['version_comment'] ?? null);

        if ($version === '') {
            throw new MetadataUnavailableException('The server did not report a version.');
        }

        // MariaDB speaks the MySQL protocol, so the driver alone does not tell them apart.
        $engine = stripos($version . ' ' . $comment, 'mariadb') !== false ? 'MariaDB' : 'MySQL';

        return new ServerInfo($engine, $version);
    }

    public function getDatabaseSize(): DatabaseSize
    {
        $row = $this->reader->row(self::SIZE_SQL);
        $total = MetadataReader::toInt($row['total_bytes'] ?? null);

        if ($total === null) {
            throw new MetadataUnavailableException(
                'The server reported no table sizes. The database is empty, or the account cannot see its tables.',
            );
        }

        return new DatabaseSize(
            $total,
            MetadataReader::toInt($row['data_bytes'] ?? null),
            MetadataReader::toInt($row['index_bytes'] ?? null),
            self::MEASUREMENT . ' Only tables visible to the account are included.',
        );
    }

    public function getLargestTables(int $limit): LargestTables
    {
        $tables = [];

        foreach ($this->reader->rows(self::LARGEST_TABLES_SQL, $limit) as $row) {
            $tables[] = new TableSize(
                MetadataReader::toString($row['schema_name'] ?? null),
                MetadataReader::toString($row['relation_name'] ?? null),
                MetadataReader::toInt($row['estimated_rows'] ?? null),
                MetadataReader::toInt($row['total_bytes'] ?? null),
                MetadataReader::toInt($row['data_bytes'] ?? null),
                MetadataReader::toInt($row['index_bytes'] ?? null),
            );
        }

        return new LargestTables(
            $tables,
            'information_schema.tables.table_rows (an estimate for InnoDB tables, not an exact count)',
            self::MEASUREMENT,
        );
    }

    public function getTableStorage(int $limit): StorageReport
    {
        $tables = [];

        foreach ($this->reader->rows(self::STORAGE_SQL, $limit) as $row) {
            $tables[] = new TableStorage(
                MetadataReader::toString($row['schema_name'] ?? null),
                MetadataReader::toString($row['relation_name'] ?? null),
                MetadataReader::toInt($row['data_bytes'] ?? null),
                MetadataReader::toInt($row['index_bytes'] ?? null),
                MetadataReader::toInt($row['total_bytes'] ?? null),
                [
                    'free_bytes' => MetadataReader::toInt($row['free_bytes'] ?? null),
                    'storage_engine' => MetadataReader::toNullableString($row['storage_engine'] ?? null),
                ],
            );
        }

        return new StorageReport($tables, [
            self::VISIBILITY,
            self::MEASUREMENT,
            'For InnoDB the data size is the clustered index, which contains the table rows. The index size '
            . 'covers secondary indexes only.',
            'The free size is allocated but unused space. It is not guaranteed to be reclaimable, and for tables '
            . 'in a shared tablespace it is the free space of the whole tablespace.',
        ]);
    }

    public function getIndexes(int $limit): IndexInventory
    {
        try {
            $rows = $this->reader->rows(self::INDEXES_SQL, $limit);
        } catch (MetadataUnavailableException) {
            // MySQL before 8.0.13 has neither functional indexes nor the column that describes them.
            // Any other problem makes this query fail as well.
            $rows = $this->reader->rows(str_replace('s.expression', 'NULL', self::INDEXES_SQL), $limit);
        }

        $groups = [];
        $tablesWithoutIndexes = [];

        foreach ($rows as $row) {
            if (MetadataReader::toNullableString($row['index_name'] ?? null) === null) {
                $tablesWithoutIndexes[] = MetadataReader::toString($row['schema_name'] ?? null)
                    . '.' . MetadataReader::toString($row['relation_name'] ?? null);

                continue;
            }

            $key = MetadataReader::groupKey($row, 'schema_name', 'relation_name', 'index_name');
            $groups[$key][MetadataReader::toInt($row['ordinal'] ?? null) ?? 0] = $row;
        }

        return new IndexInventory(array_values(array_map($this->toIndex(...), $groups)), [
            'Only indexes of the largest tables are listed. The number of tables is limited by audit.top_tables.',
            self::VISIBILITY,
            'The cardinality is an estimate of the number of distinct values. It can be outdated.',
            'An invisible index is ignored by the optimizer by default, but it is still maintained and may be '
            . 'needed.',
            'MySQL has no partial indexes and no included columns.',
        ], $tablesWithoutIndexes);
    }

    public function getStatistics(int $limit): StatisticsReport
    {
        $tables = [];

        foreach ($this->reader->rows(self::STATISTICS_SQL, $limit) as $row) {
            $tables[] = new TableStatistics(
                MetadataReader::toString($row['schema_name'] ?? null),
                MetadataReader::toString($row['relation_name'] ?? null),
                [
                    'estimated_rows' => MetadataReader::toInt($row['estimated_rows'] ?? null),
                    'average_row_bytes' => MetadataReader::toInt($row['average_row_bytes'] ?? null),
                    'storage_engine' => MetadataReader::toNullableString($row['storage_engine'] ?? null),
                ],
            );
        }

        $settings = $this->reader->optionalRow(self::STATISTICS_SETTINGS_SQL);

        return new StatisticsReport(
            $tables,
            [
                'innodb_stats_persistent' => MetadataReader::toNullableBool($settings['stats_persistent'] ?? null),
                'innodb_stats_auto_recalc' => MetadataReader::toNullableBool($settings['stats_auto_recalc'] ?? null),
                'information_schema_stats_expiry_seconds'
                    => MetadataReader::toInt($settings['stats_expiry'] ?? null),
            ],
            null,
            [
                self::VISIBILITY,
                'information_schema does not report when statistics were last calculated. UPDATE_TIME is not used, '
                . 'because it can be empty or misleading for InnoDB tables and is not about statistics.',
                'MySQL has no equivalent of the PostgreSQL vacuum and dead row statistics.',
                'Row numbers and row sizes are estimates for InnoDB tables.',
            ],
        );
    }

    public function recognizeTables(array $tableNames): SchemaRecognition
    {
        $database = $this->reader->row(self::DATABASE_SQL);
        $nameCase = MetadataReader::toInt($database['name_case'] ?? null);
        $placeholders = MetadataReader::placeholders($tableNames);
        $rows = $this->reader->rows(
            sprintf(self::TABLE_NAMES_SQL, ':' . implode(', :', array_keys($placeholders))),
            values: $placeholders,
        );
        // Unless lower_case_table_names is 0, the server ignores the case of table names.
        $normalize = static fn (string $name): string => $nameCase === 0 ? $name : strtolower($name);
        $visible = array_map(
            static fn (array $row): string => $normalize(MetadataReader::toString($row['relation_name'] ?? null)),
            $rows,
        );
        $tables = [];

        foreach ($tableNames as $name) {
            // MySQL hides tables without privileges, so an absent table may still exist.
            $tables[$name] = in_array($normalize($name), $visible, true)
                ? TablePresence::Present
                : TablePresence::Unknown;
        }

        return new SchemaRecognition([MetadataReader::toString($database['schema_name'] ?? null)], $tables);
    }

    public function inspectAccess(): AccessInspection
    {
        $global = [];
        $scoped = [];
        $unclassified = [];
        $uncertainties = [];
        $revoked = [];
        $grants = $this->reader->rows(self::GRANTS_SQL);

        if ($grants === []) {
            $uncertainties[] = 'The server returned no grants for this account.';
        }

        foreach ($grants as $row) {
            $grant = $this->simplifyGrant(MetadataReader::toString(array_values($row)[0] ?? null));

            if (str_starts_with($grant, 'REVOKE ')) {
                if (preg_match('/\AREVOKE (?<privileges>.+?) ON .+ FROM /', $grant, $match) === 1) {
                    array_push($revoked, ...array_map(trim(...), explode(',', $match['privileges'])));
                } else {
                    $revoked = self::WRITE_PRIVILEGES;
                }

                continue;
            }

            if (preg_match('/\AGRANT (?<privileges>.+?) ON (?<object>.+?) TO (?<rest>.+)\z/', $grant, $match) !== 1) {
                $uncertainties[] = 'The account has roles, whose privileges are not inspected, '
                    . 'or a grant in an unrecognized format.';

                continue;
            }

            $privileges = array_map(trim(...), explode(',', $match['privileges']));

            if (str_contains($match['rest'], 'WITH GRANT OPTION')) {
                $privileges[] = 'GRANT OPTION';
            }

            foreach ($privileges as $privilege) {
                if (in_array($privilege, self::WRITE_PRIVILEGES, true)) {
                    if ($match['object'] === '*.*') {
                        $global[] = $privilege;
                    } else {
                        $scoped[] = $privilege . ' (schema or object)';
                    }
                } elseif (!in_array($privilege, self::READ_PRIVILEGES, true)) {
                    $unclassified[] = $privilege;
                }
            }
        }

        // A partial revoke only limits the privileges it names, and only in some schemas.
        $limited = array_values(array_unique(array_intersect($global, $revoked)));
        $global = array_diff($global, $limited);

        if ($limited !== []) {
            $uncertainties[] = 'Partial revokes limit these global privileges, so their effect is not determined: '
                . implode(', ', $limited) . '.';
        }

        if ($unclassified !== []) {
            $uncertainties[] = 'These privileges may allow changes, depending on how they are used: '
                . implode(', ', array_unique($unclassified)) . '.';
        }

        return new AccessInspection(
            array_values(array_unique([
                ...array_map(static fn (string $privilege): string => $privilege . ' (global)', $global),
                ...$scoped,
            ])),
            array_values(array_unique($uncertainties)),
            $this->reader->optionalFlags(self::FLAGS_SQL, [
                'server_read_only',
                'server_super_read_only',
                'session_transaction_read_only',
            ]),
            ['views and routines that run with the privileges of another account'],
        );
    }

    /**
     * @param non-empty-array<int, array<array-key, mixed>> $columns metadata rows of one index, keyed by position
     */
    private function toIndex(array $columns): IndexInfo
    {
        ksort($columns);
        $first = $columns[array_key_first($columns)];
        $last = $columns[array_key_last($columns)];
        $name = MetadataReader::toString($first['index_name'] ?? null);

        return new IndexInfo(
            schema: MetadataReader::toString($first['schema_name'] ?? null),
            table: MetadataReader::toString($first['relation_name'] ?? null),
            name: $name,
            primary: $name === 'PRIMARY',
            unique: MetadataReader::toInt($first['non_unique'] ?? null) === 0,
            type: MetadataReader::toString($first['index_type'] ?? null),
            keyColumns: array_values(array_map($this->describeKey(...), $columns)),
            usable: true,
            engineDetails: [
                'visible' => match (MetadataReader::toString($first['is_visible'] ?? null)) {
                    'YES' => true,
                    'NO' => false,
                    default => null,
                },
                // Reported per column for the columns up to it, so the last one covers the whole index.
                'estimated_cardinality' => MetadataReader::toInt($last['estimated_cardinality'] ?? null),
            ],
            hasExpressions: array_filter(array_column($columns, 'expression'), is_string(...)) !== [],
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function describeKey(array $row): string
    {
        $column = MetadataReader::toNullableString($row['column_name'] ?? null);
        // For spatial indexes the server reports the size of the indexed value, not of a prefix.
        $prefixLength = ($row['index_type'] ?? null) === 'SPATIAL'
            ? null
            : MetadataReader::toInt($row['prefix_length'] ?? null);

        // The column name is only missing for the parts of functional indexes.
        $key = $column
            ?? '(' . (MetadataReader::toNullableString($row['expression'] ?? null) ?? 'unknown expression') . ')';

        return $key
            . ($prefixLength === null ? '' : "($prefixLength)")
            . (($row['sort_order'] ?? null) === 'D' ? ' DESC' : '');
    }

    /**
     * Replaces quoted names, which may contain any text, and drops column lists.
     */
    private function simplifyGrant(string $grant): string
    {
        $unquoted = preg_replace('/`(?:[^`]|``)*`|"(?:[^"]|"")*"|\'(?:[^\'\\\\]|\\\\.|\'\')*\'/s', '?', $grant);

        return preg_replace('/\s*\([^)]*\)/', '', $unquoted ?? '') ?? '';
    }
}
