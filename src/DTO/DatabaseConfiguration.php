<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

use MoodleDbAuditKit\Support\Secret;

final readonly class DatabaseConfiguration
{
    public function __construct(
        public string $driver,
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public Secret $password,
        public string $prefix,
        public ?TlsConfiguration $tls = null,
    ) {
    }
}
