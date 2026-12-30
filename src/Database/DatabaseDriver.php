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
     * @return non-empty-list<string>
     */
    public static function names(): array
    {
        return array_column(self::cases(), 'value');
    }
}
