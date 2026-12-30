<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

use InvalidArgumentException;

final readonly class AuditFinding
{
    /**
     * @param array<array-key, mixed> $evidence
     *
     * @throws InvalidArgumentException when a required text value is blank
     */
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $title,
        public string $description,
        public array $evidence = [],
        public ?string $recommendation = null,
    ) {
        foreach (['code' => $code, 'title' => $title, 'description' => $description] as $field => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException(sprintf('Audit finding "%s" must not be empty.', $field));
            }
        }

        if ($recommendation !== null && trim($recommendation) === '') {
            throw new InvalidArgumentException('Audit finding "recommendation" must be null or a non-empty string.');
        }
    }
}
