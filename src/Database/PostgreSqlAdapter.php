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

final class PostgreSqlAdapter implements DatabaseAdapterInterface
{
    private const SERVER_SQL
        = "SELECT version() AS description, current_setting('server_version') AS server_version";

    private const SIZE_SQL = 'SELECT pg_database_size(current_database()) AS total_bytes';

    // The size functions wait for as long as another session has exclusive access to a table, for
    // example during VACUUM FULL. This limits the wait to 2 seconds until the end of the transaction,
    // or less if the server or account is configured so. pg_settings has the value in milliseconds,
    // and 0 means no limit.
    private const LOCK_TIMEOUT_SQL = <<<'SQL'
        SELECT set_config(
            'lock_timeout',
            CAST(LEAST(NULLIF(CAST(setting AS integer), 0), 2000) AS text),
            true
        ) AS lock_timeout
        FROM pg_settings
        WHERE name = 'lock_timeout'
        SQL;

    // DB-004 to DB-007 must select the same tables: the same source, exclusions, order and limit.
    // The view includes the temporary tables of all sessions, in schemas such as pg_temp_3. Only the
    // server can create schemas that start with "pg_".
    private const LARGEST_TABLES_SQL = <<<'SQL'
        SELECT
            s.schemaname AS schema_name,
            s.relname AS relation_name,
            s.n_live_tup AS estimated_rows,
            pg_total_relation_size(s.relid) AS total_bytes,
            pg_relation_size(s.relid) AS data_bytes,
            pg_indexes_size(s.relid) AS index_bytes,
            c.relkind = 'p' AS is_partitioned
        FROM pg_stat_user_tables s
        JOIN pg_catalog.pg_class c ON c.oid = s.relid
        WHERE left(s.schemaname, 3) <> 'pg_'
        ORDER BY total_bytes DESC NULLS LAST, schema_name, relation_name
        LIMIT :row_limit
        SQL;

    private const STORAGE_SQL = <<<'SQL'
        SELECT
            s.schemaname AS schema_name,
            s.relname AS relation_name,
            pg_relation_size(s.relid) AS data_bytes,
            pg_indexes_size(s.relid) AS index_bytes,
            CASE
                WHEN c.reltoastrelid = 0 THEN 0
                ELSE pg_total_relation_size(c.reltoastrelid)
            END AS toast_bytes,
            pg_total_relation_size(s.relid) AS total_bytes,
            c.relkind = 'p' AS is_partitioned
        FROM pg_stat_user_tables s
        JOIN pg_catalog.pg_class c ON c.oid = s.relid
        WHERE left(s.schemaname, 3) <> 'pg_'
        ORDER BY total_bytes DESC NULLS LAST, schema_name, relation_name
        LIMIT :row_limit
        SQL;

    // One row per index column. pg_get_indexdef() with a position returns that column or expression.
    // A selected table without indexes has one row without an index name. The bits of indoption are
    // 1 for descending and 2 for nulls first, which is the default for descending columns only.
    // Unusable indexes are listed for all tables, not only for the largest.
    private const INDEXES_SQL = <<<'SQL'
        SELECT
            n.nspname AS schema_name,
            t.relname AS relation_name,
            i.relname AS index_name,
            a.amname AS access_method,
            x.indisprimary AS is_primary,
            x.indisunique AS is_unique,
            x.indisvalid AS is_valid,
            x.indisready AS is_ready,
            x.indpred IS NOT NULL AS is_partial,
            pg_get_expr(x.indpred, x.indrelid) AS predicate,
            k.ordinal AS ordinal,
            k.ordinal <= x.indnkeyatts AS is_key,
            x.indkey[k.ordinal - 1] = 0 AS is_expression,
            pg_get_indexdef(x.indexrelid, k.ordinal, true) AS definition,
            k.ordinal <= x.indnkeyatts AND (x.indoption[k.ordinal - 1] & 1) = 1 AS is_descending,
            k.ordinal <= x.indnkeyatts AND (x.indoption[k.ordinal - 1] & 2) = 2 AS is_nulls_first
        FROM pg_catalog.pg_class t
        JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
        LEFT JOIN (
            SELECT s.relid
            FROM pg_stat_user_tables s
            WHERE left(s.schemaname, 3) <> 'pg_'
            ORDER BY pg_total_relation_size(s.relid) DESC NULLS LAST, s.schemaname, s.relname
            LIMIT :row_limit
        ) l ON l.relid = t.oid
        LEFT JOIN pg_catalog.pg_index x ON x.indrelid = t.oid
        LEFT JOIN pg_catalog.pg_class i ON i.oid = x.indexrelid
        LEFT JOIN pg_catalog.pg_am a ON a.oid = i.relam
        LEFT JOIN LATERAL generate_series(1, CAST(x.indnatts AS integer)) AS k(ordinal) ON true
        WHERE left(n.nspname, 3) <> 'pg_'
            AND n.nspname <> 'information_schema'
            AND (
                l.relid IS NOT NULL
                OR NOT x.indisvalid
                OR NOT x.indisready
            )
        ORDER BY schema_name, relation_name, index_name, ordinal
        SQL;

    private const STATISTICS_SQL = <<<'SQL'
        SELECT
            s.schemaname AS schema_name,
            s.relname AS relation_name,
            s.n_live_tup AS estimated_live_rows,
            s.n_dead_tup AS estimated_dead_rows,
            s.n_mod_since_analyze AS estimated_changes_since_analyze,
            to_char(last_analyze AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS "UTC"') AS last_analyze,
            to_char(last_autoanalyze AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS "UTC"') AS last_autoanalyze,
            to_char(last_vacuum AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS "UTC"') AS last_vacuum,
            to_char(last_autovacuum AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS "UTC"') AS last_autovacuum,
            c.relkind = 'p' AS is_partitioned
        FROM pg_stat_user_tables s
        JOIN pg_catalog.pg_class c ON c.oid = s.relid
        WHERE left(s.schemaname, 3) <> 'pg_'
        ORDER BY pg_total_relation_size(s.relid) DESC NULLS LAST, schema_name, relation_name
        LIMIT :row_limit
        SQL;

    private const STATISTICS_SETTINGS_SQL = <<<'SQL'
        SELECT
            current_setting('track_counts') = 'on' AS track_counts,
            current_setting('autovacuum') = 'on' AS autovacuum,
            to_char(stats_reset AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS "UTC"') AS stats_reset
        FROM pg_stat_database
        WHERE datname = current_database()
        SQL;

    // Schemas in which unqualified table names are looked up, without those the account cannot use.
    private const SEARCH_PATH_SQL = <<<'SQL'
        SELECT s.schema_name
        FROM unnest(current_schemas(false)) WITH ORDINALITY AS s(schema_name, ordinal)
        ORDER BY s.ordinal
        SQL;

    private const TABLE_NAMES_SQL = <<<'SQL'
        SELECT
            c.relname AS relation_name,
            n.nspname AS schema_name,
            has_schema_privilege(n.oid, 'USAGE') AS is_usable
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE c.relkind IN ('r', 'p')
            AND left(n.nspname, 3) <> 'pg_'
            AND n.nspname <> 'information_schema'
            AND c.relname IN (%s)
        ORDER BY relation_name, schema_name
        SQL;

    // The has_*_privilege() functions evaluate inherited and PUBLIC grants without using them.
    private const ROLE_SQL = <<<'SQL'
        SELECT
            r.rolsuper AS superuser,
            r.rolcreaterole AS create_role,
            r.rolcreatedb AS create_database,
            has_database_privilege(current_database(), 'CREATE') AS create_schema,
            EXISTS (
                SELECT 1 FROM pg_catalog.pg_database d
                WHERE d.datname = current_database() AND pg_has_role(d.datdba, 'USAGE')
            ) AS owns_database,
            current_user <> session_user AS role_switched,
            EXISTS (
                SELECT 1 FROM pg_catalog.pg_roles m
                WHERE pg_has_role(m.oid, 'MEMBER') AND NOT pg_has_role(m.oid, 'USAGE')
            ) AS has_uninherited_roles,
            EXISTS (
                SELECT 1 FROM pg_catalog.pg_roles m
                WHERE m.rolname IN ('pg_write_all_data', 'pg_write_server_files', 'pg_execute_server_program')
                    AND pg_has_role(m.oid, 'USAGE')
            ) AS has_predefined_write_role
        FROM pg_catalog.pg_roles r
        WHERE r.rolname = current_user
        SQL;

    private const RELATIONS_SQL = <<<'SQL'
        SELECT
            bool_or(s.usable AND has_any_column_privilege(c.oid, 'INSERT')) AS can_insert,
            bool_or(s.usable AND has_any_column_privilege(c.oid, 'UPDATE')) AS can_update,
            bool_or(s.usable AND has_table_privilege(c.oid, 'DELETE')) AS can_delete,
            bool_or(s.usable AND has_table_privilege(c.oid, 'TRUNCATE')) AS can_truncate,
            bool_or(s.usable AND has_table_privilege(c.oid, 'TRIGGER')) AS can_create_trigger,
            bool_or(has_any_column_privilege(c.oid, 'REFERENCES')) AS can_reference,
            bool_or(NOT s.usable AND (
                has_table_privilege(c.oid, 'DELETE, TRUNCATE, TRIGGER')
                OR has_any_column_privilege(c.oid, 'INSERT, UPDATE')
            )) AS has_unusable_write_grants,
            bool_or(pg_has_role(c.relowner, 'USAGE')) AS owns_relation
        FROM pg_catalog.pg_class c
        JOIN (
            SELECT n.oid, has_schema_privilege(n.oid, 'USAGE') AS usable
            FROM pg_catalog.pg_namespace n
            WHERE left(n.nspname, 3) <> 'pg_'
                AND n.nspname <> 'information_schema'
        ) s ON s.oid = c.relnamespace
        WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f')
        SQL;

    private const SEQUENCES_SQL = <<<'SQL'
        SELECT bool_or(has_sequence_privilege(c.oid, 'USAGE, UPDATE')) AS can_advance_sequence
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE c.relkind = 'S'
            AND left(n.nspname, 3) <> 'pg_'
            AND n.nspname <> 'information_schema'
            AND has_schema_privilege(n.oid, 'USAGE')
        SQL;

    private const SCHEMAS_SQL = <<<'SQL'
        SELECT
            bool_or(has_schema_privilege(n.oid, 'CREATE')) AS can_create_in_schema,
            bool_or(pg_has_role(n.nspowner, 'USAGE')) AS owns_schema
        FROM pg_catalog.pg_namespace n
        WHERE left(n.nspname, 3) <> 'pg_'
            AND n.nspname <> 'information_schema'
        SQL;

    private const FUNCTIONS_SQL = <<<'SQL'
        SELECT
            COALESCE(bool_or(p.prosecdef AND has_function_privilege(p.oid, 'EXECUTE')), false)
                AS has_definer_functions,
            COALESCE(bool_or(pg_has_role(p.proowner, 'USAGE')), false) AS owns_function
        FROM pg_catalog.pg_proc p
        JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
        WHERE left(n.nspname, 3) <> 'pg_'
            AND n.nspname <> 'information_schema'
        SQL;

    private const FLAGS_SQL = <<<'SQL'
        SELECT
            current_setting('default_transaction_read_only') = 'on' AS session_default_transaction_read_only,
            current_setting('transaction_read_only') = 'on' AS session_transaction_read_only,
            pg_is_in_recovery() AS server_in_recovery
        SQL;

    private const WRITE_PRIVILEGES = [
        'superuser' => 'SUPERUSER',
        'create_role' => 'CREATEROLE',
        'create_database' => 'CREATEDB',
        'create_schema' => 'CREATE on the database',
        'owns_database' => 'ownership of the database',
        'has_predefined_write_role' => 'a predefined PostgreSQL role that allows writing',
        'can_insert' => 'INSERT on at least one table',
        'can_update' => 'UPDATE on at least one table',
        'can_delete' => 'DELETE on at least one table',
        'can_truncate' => 'TRUNCATE on at least one table',
        'can_create_trigger' => 'TRIGGER on at least one table',
        'owns_relation' => 'ownership of at least one table or view',
        'can_advance_sequence' => 'USAGE or UPDATE on at least one sequence',
        'can_create_in_schema' => 'CREATE on at least one schema',
        'owns_schema' => 'ownership of at least one schema',
        'owns_function' => 'ownership of at least one function or procedure',
    ];

    private const UNCERTAINTIES = [
        'has_uninherited_roles' => 'The account is a member of roles whose privileges it does not inherit '
            . 'but may be able to activate. They are not inspected.',
        'role_switched' => 'The session runs as a different role than the one that logged in, '
            . 'whose privileges are not inspected.',
        'has_definer_functions' => 'The account can execute SECURITY DEFINER functions, which run with the '
            . 'privileges of their owner.',
        'has_unusable_write_grants' => 'The account holds write privileges on tables in schemas it cannot '
            . 'currently use.',
        'can_reference' => 'The account holds REFERENCES, which allows changes only in combination with other '
            . 'privileges.',
    ];

    private readonly MetadataReader $reader;

    public function __construct(MetadataReader $reader)
    {
        $this->reader = $reader->withLockTimeout(self::LOCK_TIMEOUT_SQL);
    }

    public function ping(): void
    {
        $this->reader->row('SELECT 1 AS alive');
    }

    public function getServerInfo(): ServerInfo
    {
        $row = $this->reader->row(self::SERVER_SQL);
        $description = MetadataReader::toString($row['description'] ?? null);
        $version = MetadataReader::toString($row['server_version'] ?? null);

        if ($version === '') {
            throw new MetadataUnavailableException('The server did not report a version.');
        }

        // Other products speak the PostgreSQL protocol, but start this text with their own name.
        return new ServerInfo(str_starts_with($description, 'PostgreSQL ') ? 'PostgreSQL' : null, $version);
    }

    public function getDatabaseSize(): DatabaseSize
    {
        $total = MetadataReader::toInt($this->reader->row(self::SIZE_SQL)['total_bytes'] ?? null);

        if ($total === null) {
            throw new MetadataUnavailableException('The server did not report the database size.');
        }

        return new DatabaseSize(
            $total,
            null,
            null,
            'Disk space of the whole database from pg_database_size(), including system catalogs. '
            . 'It is not split into data and indexes.',
        );
    }

    public function getLargestTables(int $limit): LargestTables
    {
        $tables = [];
        $rows = $this->reader->rows(self::LARGEST_TABLES_SQL, $limit);

        foreach ($rows as $row) {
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
            'pg_stat_user_tables.n_live_tup (an estimate from the statistics collector, not an exact count)',
            implode(' ', [
                'The total also includes TOAST data and auxiliary files, so it can exceed data plus indexes.',
                ...$this->partitionNotes($rows, ' DB-005 shows which tables are partitioned.'),
            ]),
        );
    }

    public function getTableStorage(int $limit): StorageReport
    {
        $tables = [];
        $rows = $this->reader->rows(self::STORAGE_SQL, $limit);

        foreach ($rows as $row) {
            $tables[] = new TableStorage(
                MetadataReader::toString($row['schema_name'] ?? null),
                MetadataReader::toString($row['relation_name'] ?? null),
                MetadataReader::toInt($row['data_bytes'] ?? null),
                MetadataReader::toInt($row['index_bytes'] ?? null),
                MetadataReader::toInt($row['total_bytes'] ?? null),
                [
                    'toast_bytes' => MetadataReader::toInt($row['toast_bytes'] ?? null),
                    'partitioned' => MetadataReader::toNullableBool($row['is_partitioned'] ?? null),
                ],
            );
        }

        return new StorageReport($tables, [
            'The data size is the main table file and includes space that could be reused, such as dead rows.',
            'The TOAST size covers large values stored outside the main file, with their index.',
            'The total also includes small auxiliary files, so it can exceed the sum of the other sizes.',
            ...$this->partitionNotes($rows),
        ]);
    }

    public function getIndexes(int $limit): IndexInventory
    {
        $groups = [];
        $tablesWithoutIndexes = [];

        foreach ($this->reader->rows(self::INDEXES_SQL, $limit) as $row) {
            if (MetadataReader::toNullableString($row['index_name'] ?? null) === null) {
                $tablesWithoutIndexes[] = MetadataReader::toString($row['schema_name'] ?? null)
                    . '.' . MetadataReader::toString($row['relation_name'] ?? null);

                continue;
            }

            $key = MetadataReader::groupKey($row, 'schema_name', 'relation_name', 'index_name');
            $groups[$key][MetadataReader::toInt($row['ordinal'] ?? null) ?? 0] = $row;
        }

        return new IndexInventory(array_values(array_map($this->toIndex(...), $groups)), [
            'Only indexes of the largest tables are listed, plus all invalid or not ready indexes. The number of '
            . 'tables is limited by audit.top_tables.',
            'PostgreSQL has no invisible indexes and no cardinality estimate per index.',
        ], $tablesWithoutIndexes);
    }

    public function getStatistics(int $limit): StatisticsReport
    {
        $tables = [];
        $rows = $this->reader->rows(self::STATISTICS_SQL, $limit);

        foreach ($rows as $row) {
            $values = [];

            foreach (['live_rows', 'dead_rows', 'changes_since_analyze'] as $name) {
                $values["estimated_$name"] = MetadataReader::toInt($row["estimated_$name"] ?? null);
            }

            foreach (['last_analyze', 'last_autoanalyze', 'last_vacuum', 'last_autovacuum'] as $name) {
                $values[$name] = MetadataReader::toNullableString($row[$name] ?? null) ?? 'not recorded';
            }

            $tables[] = new TableStatistics(
                MetadataReader::toString($row['schema_name'] ?? null),
                MetadataReader::toString($row['relation_name'] ?? null),
                $values,
            );
        }

        $settings = $this->reader->optionalRow(self::STATISTICS_SETTINGS_SQL);
        $isTracked = MetadataReader::toNullableBool($settings['track_counts'] ?? null);

        return new StatisticsReport(
            $tables,
            [
                'track_counts' => $isTracked,
                'autovacuum' => MetadataReader::toNullableBool($settings['autovacuum'] ?? null),
                'statistics_reset' => $settings === []
                    ? null
                    : MetadataReader::toNullableString($settings['stats_reset'] ?? null) ?? 'not recorded',
            ],
            $isTracked === true,
            [
                'Row numbers are estimates, not exact counts.',
                '"Not recorded" means that no such run is known since the statistics were last reset, for '
                . 'example by an administrator, a crash or a server upgrade. It does not prove a problem.',
                'A recent run does not prove that the statistics are accurate for every query.',
                ...$this->partitionNotes($rows, ' DB-005 shows which tables are partitioned.'),
            ],
        );
    }

    public function recognizeTables(array $tableNames): SchemaRecognition
    {
        $searchPath = array_map(
            static fn (array $row): string => MetadataReader::toString($row['schema_name'] ?? null),
            $this->reader->rows(self::SEARCH_PATH_SQL),
        );
        $placeholders = MetadataReader::placeholders($tableNames);
        $rows = $this->reader->rows(
            sprintf(self::TABLE_NAMES_SQL, ':' . implode(', :', array_keys($placeholders))),
            values: $placeholders,
        );
        // Without any schema to look in, nothing can be said about absent tables.
        $tables = array_fill_keys($tableNames, $searchPath === [] ? TablePresence::Unknown : TablePresence::Missing);
        $otherSchemas = [];

        foreach ($rows as $row) {
            $name = MetadataReader::toString($row['relation_name'] ?? null);
            $schema = MetadataReader::toString($row['schema_name'] ?? null);

            if (!isset($tables[$name])) {
                continue;
            }

            if (in_array($schema, $searchPath, true)) {
                $tables[$name] = TablePresence::Present;

                continue;
            }

            $otherSchemas[$name][] = $schema;

            // It may be the expected table, in a schema that the account cannot use.
            if ($tables[$name] === TablePresence::Missing && !MetadataReader::toBool($row['is_usable'] ?? null)) {
                $tables[$name] = TablePresence::Unknown;
            }
        }

        return new SchemaRecognition($searchPath, $tables, $otherSchemas);
    }

    public function inspectAccess(): AccessInspection
    {
        // These columns are never null, unlike aggregates over a database without objects.
        $complete = [
            ...$this->reader->row(self::ROLE_SQL),
            ...$this->reader->row(self::FUNCTIONS_SQL),
        ];
        $privileges = [
            ...$complete,
            ...$this->reader->row(self::RELATIONS_SQL),
            ...$this->reader->row(self::SEQUENCES_SQL),
            ...$this->reader->row(self::SCHEMAS_SQL),
        ];
        $isSet = static fn (string $column): bool => MetadataReader::toBool($privileges[$column] ?? null);

        $uncertainties = array_values(array_filter(
            self::UNCERTAINTIES,
            $isSet,
            ARRAY_FILTER_USE_KEY,
        ));

        if (in_array(null, $complete, true)) {
            $uncertainties[] = 'The server returned incomplete information about the account.';
        }

        return new AccessInspection(
            array_values(array_filter(self::WRITE_PRIVILEGES, $isSet, ARRAY_FILTER_USE_KEY)),
            $uncertainties,
            $this->reader->optionalFlags(self::FLAGS_SQL, [
                'session_default_transaction_read_only',
                'session_transaction_read_only',
                'server_in_recovery',
            ]),
            [
                'temporary tables and large objects, which PostgreSQL lets most accounts create by default',
                'other databases on the same server',
                'views that use the privileges of another account',
                'extensions and foreign servers that can reach other systems',
            ],
        );
    }

    /**
     * @param list<array<array-key, mixed>> $rows metadata rows of tables
     *
     * @return list<string> empty when no table is partitioned
     */
    private function partitionNotes(array $rows, string $hint = ''): array
    {
        foreach ($rows as $row) {
            if (MetadataReader::toBool($row['is_partitioned'] ?? null)) {
                return [
                    'A partitioned table stores nothing itself. Its rows are in its partitions, which count as '
                    . 'separate tables, so 0 bytes or 0 rows do not mean that it is empty.' . $hint,
                ];
            }
        }

        return [];
    }

    /**
     * @param non-empty-array<int, array<array-key, mixed>> $columns metadata rows of one index, keyed by position
     */
    private function toIndex(array $columns): IndexInfo
    {
        ksort($columns);
        $first = $columns[array_key_first($columns)];
        $keyColumns = [];
        $includedColumns = [];
        $hasExpressions = MetadataReader::toBool($first['is_partial'] ?? null);

        foreach ($columns as $column) {
            $definition = $this->toSingleLine($column['definition'] ?? null) ?? 'unknown';

            if (!MetadataReader::toBool($column['is_key'] ?? null)) {
                $includedColumns[] = $definition;

                continue;
            }

            if (MetadataReader::toBool($column['is_expression'] ?? null)) {
                $hasExpressions = true;
                // The server already adds parentheses to some expressions, but not to function calls.
                $definition = str_starts_with($definition, '(') ? $definition : "($definition)";
            }

            $isDescending = MetadataReader::toBool($column['is_descending'] ?? null);
            $isNullsFirst = MetadataReader::toNullableBool($column['is_nulls_first'] ?? null) ?? $isDescending;
            $keyColumns[] = $definition
                . ($isDescending ? ' DESC' : '')
                . ($isNullsFirst === $isDescending ? '' : ($isNullsFirst ? ' NULLS FIRST' : ' NULLS LAST'));
        }

        $isValid = MetadataReader::toBool($first['is_valid'] ?? null);
        $isReady = MetadataReader::toBool($first['is_ready'] ?? null);

        return new IndexInfo(
            schema: MetadataReader::toString($first['schema_name'] ?? null),
            table: MetadataReader::toString($first['relation_name'] ?? null),
            name: MetadataReader::toString($first['index_name'] ?? null),
            primary: MetadataReader::toBool($first['is_primary'] ?? null),
            unique: MetadataReader::toBool($first['is_unique'] ?? null),
            type: MetadataReader::toString($first['access_method'] ?? null),
            keyColumns: $keyColumns,
            usable: $isValid && $isReady,
            engineDetails: [
                'included_columns' => $includedColumns,
                'partial_predicate' => MetadataReader::toBool($first['is_partial'] ?? null)
                    ? $this->toSingleLine($first['predicate'] ?? null)
                    : '',
                'valid' => $isValid,
                'ready' => $isReady,
            ],
            hasExpressions: $hasExpressions,
        );
    }

    private function toSingleLine(mixed $expression): ?string
    {
        $text = MetadataReader::toNullableString($expression);

        return $text === null ? null : PostgreSqlExpression::toSingleLine($text);
    }
}
