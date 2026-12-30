<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class ServerInfo
{
    /**
     * @param string|null $engine product name, null when the server did not identify itself as a known engine
     * @param string $reportedVersion version text exactly as returned by the server
     */
    public function __construct(
        public ?string $engine,
        public string $reportedVersion,
    ) {
    }

    /**
     * Leading numeric part of the reported version, or null when there is none.
     */
    public function numericVersion(): ?string
    {
        return preg_match('/\A\d+(?:\.\d+)+/', $this->reportedVersion, $matches) === 1 ? $matches[0] : null;
    }
}
