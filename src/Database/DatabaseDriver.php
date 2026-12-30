<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

/**
 * Supported databases. The values are the PDO driver names.
 */
enum DatabaseDriver: string
{
    case MySql = 'mysql';
    case PostgreSql = 'pgsql';

    /**
     * Product name, as used in ServerInfo::$engine.
     */
    public function engineName(): string
    {
        return match ($this) {
            self::MySql => 'MySQL',
            self::PostgreSql => 'PostgreSQL',
        };
    }

    public function minimumVersion(): string
    {
        return match ($this) {
            self::MySql => '8.0',
            self::PostgreSql => '15.0',
        };
    }

    /**
     * @return non-empty-list<string>
     */
    public static function names(): array
    {
        return array_column(self::cases(), 'value');
    }
}
