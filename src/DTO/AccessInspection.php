<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\DTO;

/**
 * What metadata says about the write access of the connected account.
 */
final readonly class AccessInspection
{
    /**
     * @param list<string> $writePrivileges privileges that definitely allow changes
     * @param list<string> $uncertainties reasons why the absence of write privileges cannot be concluded
     * @param array<string, bool|null> $readOnlyFlags server and session flags, null when not reported;
     *     they say nothing about privileges
     * @param list<string> $notInspected known gaps of the inspection
     */
    public function __construct(
        public array $writePrivileges,
        public array $uncertainties,
        public array $readOnlyFlags,
        public array $notInspected,
    ) {
    }
}
