<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class DatabaseSize
{
    /**
     * @param int|null $dataBytes null when the engine does not report it separately
     * @param int|null $indexBytes null when the engine does not report it separately
     * @param string $measurement what the engine includes in these numbers
     */
    public function __construct(
        public int $totalBytes,
        public ?int $dataBytes,
        public ?int $indexBytes,
        public string $measurement,
    ) {
    }
}
