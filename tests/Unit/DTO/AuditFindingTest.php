<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\DTO;

use InvalidArgumentException;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditFindingTest extends TestCase
{
    public function testStoresItsData(): void
    {
        $finding = new AuditFinding(
            code: 'TEST-001',
            severity: Severity::Warning,
            title: 'Title',
            description: 'Description',
            evidence: ['rows' => 42],
            recommendation: 'Do something',
        );

        self::assertSame('TEST-001', $finding->code);
        self::assertSame(Severity::Warning, $finding->severity);
        self::assertSame('Title', $finding->title);
        self::assertSame('Description', $finding->description);
        self::assertSame(['rows' => 42], $finding->evidence);
        self::assertSame('Do something', $finding->recommendation);
    }

    public function testRecommendationIsOptional(): void
    {
        $finding = new AuditFinding('TEST-001', Severity::Pass, 'Title', 'Description');

        self::assertSame([], $finding->evidence);
        self::assertNull($finding->recommendation);
    }

    /**
     * @return iterable<string, array{string, string, string, string|null}>
     */
    public static function blankValues(): iterable
    {
        yield 'code' => ['', 'Title', 'Description', null];
        yield 'title' => ['TEST-001', ' ', 'Description', null];
        yield 'description' => ['TEST-001', 'Title', '', null];
        yield 'recommendation' => ['TEST-001', 'Title', 'Description', ''];
    }

    #[DataProvider('blankValues')]
    public function testRejectsBlankValues(
        string $code,
        string $title,
        string $description,
        ?string $recommendation,
    ): void {
        $this->expectException(InvalidArgumentException::class);

        new AuditFinding($code, Severity::Info, $title, $description, [], $recommendation);
    }
}
