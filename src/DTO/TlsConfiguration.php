<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

final readonly class TlsConfiguration
{
    /**
     * @param string|null $ca path to the CA certificate; required by the verifying modes
     * @param string|null $cert path to the client certificate
     * @param string|null $key path to the client private key
     */
    public function __construct(
        public TlsMode $mode,
        public ?string $ca = null,
        public ?string $cert = null,
        public ?string $key = null,
    ) {
    }

    /**
     * Removes the configured file paths from the given text.
     */
    public function redactFrom(string $text): string
    {
        return str_replace(array_filter([$this->ca, $this->cert, $this->key]), '[path hidden]', $text);
    }
}
