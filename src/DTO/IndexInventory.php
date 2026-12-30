<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class IndexInventory
{
    /**
     * @param list<IndexInfo> $indexes ordered by schema, table and index name
     * @param list<string> $notes scope and limitations of the metadata
     * @param list<string> $tablesWithoutIndexes selected tables for which the server lists no index
     */
    public function __construct(
        public array $indexes,
        public array $notes,
        public array $tablesWithoutIndexes = [],
    ) {
    }
}
