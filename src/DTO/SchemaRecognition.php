<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class SchemaRecognition
{
    /**
     * @param list<string> $inspectedSchemas schemas in which a table counts as present
     * @param array<string, TablePresence> $tables keyed by table name
     * @param array<string, list<string>> $otherSchemas schemas that were not inspected but contain a table of
     *     that name, keyed by table name
     */
    public function __construct(
        public array $inspectedSchemas,
        public array $tables,
        public array $otherSchemas = [],
    ) {
    }
}
