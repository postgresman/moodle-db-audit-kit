<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class IndexInfo
{
    /**
     * @param list<string> $keyColumns columns and expressions in index order; expressions are in parentheses
     * @param bool $usable false when the server marks the index as invalid or not ready
     * @param array<string, bool|int|string|list<string>|null> $engineDetails values that only this engine
     *     reports; null means unknown
     * @param bool $hasExpressions whether it shows expressions or a predicate, which can contain literal values
     */
    public function __construct(
        public string $schema,
        public string $table,
        public string $name,
        public bool $primary,
        public bool $unique,
        public string $type,
        public array $keyColumns,
        public bool $usable,
        public array $engineDetails,
        public bool $hasExpressions = false,
    ) {
    }
}
