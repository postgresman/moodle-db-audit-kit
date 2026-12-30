<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\DTO;

use MoodleDbAuditKit\DTO\Severity;
use PHPUnit\Framework\TestCase;

final class SeverityTest extends TestCase
{
    public function testDefinesExactlyTheSupportedValues(): void
    {
        self::assertSame(
            ['critical', 'warning', 'info', 'pass', 'unknown'],
            array_column(Severity::cases(), 'value'),
        );
    }
}
