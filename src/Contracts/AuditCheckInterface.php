<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Contracts;

use MoodleDbAuditKit\DTO\AuditContext;
use MoodleDbAuditKit\DTO\AuditFinding;

interface AuditCheckInterface
{
    public function getName(): string;

    public function supports(AuditContext $context): bool;

    /**
     * @return list<AuditFinding>
     */
    public function run(AuditContext $context): array;
}
