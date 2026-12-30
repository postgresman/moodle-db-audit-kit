<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Support;

use InvalidArgumentException;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;

/**
 * Holds the available checks in registration order. It does not execute them.
 */
final class CheckRegistry
{
    /** @var array<string, AuditCheckInterface> */
    private array $checks = [];

    /**
     * @throws InvalidArgumentException when the name is blank or already registered
     */
    public function register(AuditCheckInterface $check): void
    {
        $name = $check->getName();

        if (trim($name) === '') {
            throw new InvalidArgumentException('An audit check must have a non-empty name.');
        }

        if (isset($this->checks[$name])) {
            throw new InvalidArgumentException(sprintf('Audit check "%s" is already registered.', $name));
        }

        $this->checks[$name] = $check;
    }

    public function find(string $name): ?AuditCheckInterface
    {
        return $this->checks[$name] ?? null;
    }

    /**
     * @return list<AuditCheckInterface>
     */
    public function all(): array
    {
        return array_values($this->checks);
    }
}
