<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Support;

use LogicException;
use SensitiveParameter;

/**
 * Holds a secret so that it does not leak through dumps, string conversion or
 * serialization of the objects that contain it.
 */
final readonly class Secret
{
    private const MASK = '********';

    public function __construct(#[SensitiveParameter] private string $value)
    {
    }

    public function reveal(): string
    {
        return $this->value;
    }

    /**
     * Masks every occurrence of the secret in the given text.
     */
    public function redactFrom(string $text): string
    {
        return $this->value === '' ? $text : str_replace($this->value, self::MASK, $text);
    }

    /**
     * @return array{value: string}
     */
    public function __debugInfo(): array
    {
        return ['value' => self::MASK];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('Secrets must not be serialized.');
    }
}
