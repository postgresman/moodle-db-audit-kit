<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use MoodleDbAuditKit\Contracts\DatabaseAdapterInterface;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\DatabaseSize;
use MoodleDbAuditKit\DTO\LargestTables;
use MoodleDbAuditKit\DTO\ServerInfo;
use MoodleDbAuditKit\DTO\TableSize;

final class PostgreSqlAdapter implements DatabaseAdapterInterface
{
    private const SERVER_SQL
        = "SELECT version() AS description, current_setting('server_version') AS server_version";

    private const SIZE_SQL = 'SELECT pg_database_size(current_database()) AS total_bytes';

    private const LARGEST_TABLES_SQL = <<<'SQL'
        SELECT
            schemaname AS schema_name,
            relname AS relation_name,
            n_live_tup AS estimated_rows,
            pg_total_relation_size(relid) AS total_bytes,
            pg_relation_size(relid) AS data_bytes,
            pg_indexes_size(relid) AS index_bytes
        FROM pg_stat_user_tables
        ORDER BY total_bytes DESC NULLS LAST, schema_name, relation_name
        LIMIT :row_limit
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
            'pg_stat_user_tables.n_live_tup (an estimate from the statistics collector, not an exact count)',
            'The total also includes TOAST data and auxiliary files, so it can exceed data plus indexes.',
        );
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
}
