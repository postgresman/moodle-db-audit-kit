<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Support;

use InvalidArgumentException;
use MoodleDbAuditKit\Contracts\AuditCheckInterface;
use MoodleDbAuditKit\Support\CheckRegistry;
use PHPUnit\Framework\TestCase;

final class CheckRegistryTest extends TestCase
{
    public function testStartsEmpty(): void
    {
        self::assertSame([], (new CheckRegistry())->all());
    }

    public function testRegistersAndRetrievesChecksInOrder(): void
    {
        $second = $this->check('second');
        $first = $this->check('first');
        $registry = new CheckRegistry();
        $registry->register($second);
        $registry->register($first);

        self::assertSame([$second, $first], $registry->all());
        self::assertSame($first, $registry->find('first'));
        self::assertNull($registry->find('other'));
    }

    public function testRejectsDuplicateNameAndKeepsTheOriginal(): void
    {
        $original = $this->check('same');
        $registry = new CheckRegistry();
        $registry->register($original);

        try {
            $registry->register($this->check('same'));
            self::fail('The duplicate should have been rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Audit check "same" is already registered.', $exception->getMessage());
        }

        self::assertSame([$original], $registry->all());
    }

    public function testRejectsBlankName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CheckRegistry())->register($this->check(' '));
    }

    public function testDoesNotExecuteChecks(): void
    {
        $check = $this->createMock(AuditCheckInterface::class);
        $check->method('getName')->willReturn('check');
        $check->expects(self::never())->method('supports');
        $check->expects(self::never())->method('run');

        $registry = new CheckRegistry();
        $registry->register($check);

        self::assertSame($check, $registry->find('check'));
        self::assertSame([$check], $registry->all());
    }

    private function check(string $name): AuditCheckInterface
    {
        $check = $this->createStub(AuditCheckInterface::class);
        $check->method('getName')->willReturn($name);

        return $check;
    }
}
