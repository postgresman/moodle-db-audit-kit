<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

use MoodleDbAuditKit\Contracts\DatabaseAdapterInterface;
use MoodleDbAuditKit\DTO\AccessInspection;
use MoodleDbAuditKit\DTO\DatabaseSize;
use MoodleDbAuditKit\DTO\LargestTables;
use MoodleDbAuditKit\DTO\ServerInfo;
use MoodleDbAuditKit\DTO\TableSize;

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

    private const GRANTS_SQL = 'SHOW GRANTS';

    private const FLAGS_SQL = <<<'SQL'
        SELECT
            @@global.read_only AS server_read_only,
            @@global.super_read_only AS server_super_read_only,
            @@session.transaction_read_only AS session_transaction_read_only
        SQL;

    private const MEASUREMENT = 'Data and index pages from information_schema.tables. InnoDB values are '
        . 'approximate and may be cached for up to information_schema_stats_expiry seconds.';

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
     * Replaces quoted names, which may contain any text, and drops column lists.
     */
    private function simplifyGrant(string $grant): string
    {
        $unquoted = preg_replace('/`(?:[^`]|``)*`|"(?:[^"]|"")*"|\'(?:[^\'\\\\]|\\\\.|\'\')*\'/s', '?', $grant);

        return preg_replace('/\s*\([^)]*\)/', '', $unquoted ?? '') ?? '';
    }
}
