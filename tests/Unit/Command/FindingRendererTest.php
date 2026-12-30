<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Command;

use MoodleDbAuditKit\Command\FindingRenderer;
use MoodleDbAuditKit\DTO\AuditFinding;
use MoodleDbAuditKit\DTO\Severity;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class FindingRendererTest extends TestCase
{
    public function testRendersAllPartsOfAFinding(): void
    {
        $text = $this->render(new AuditFinding('T-1', Severity::Warning, 'Title', 'Description', [
            'total_bytes' => 1536,
            'data_bytes' => 512,
            'flag' => false,
            'reasons' => ['one', 'two'],
            'tables' => [['table' => 'mdl_log', 'estimated_rows' => 1234567, 'index_bytes' => null, 'columns' => ['a', 'b']]],
        ], 'Do something'));

        self::assertStringContainsString('[WARNING] T-1 Title', $text);
        self::assertStringContainsString('Description', $text);
        self::assertStringContainsString('total size: 1.5 KiB', $text);
        self::assertStringContainsString('data size: 512 B', $text);
        self::assertStringContainsString('flag: no', $text);
        self::assertStringContainsString('* two', $text);
        self::assertMatchesRegularExpression('/mdl_log\s+\| ~1,234,567\s+\| unknown\s+\| a, b\s+\|/', $text);
        self::assertStringContainsString('Recommendation: Do something', $text);
    }

    public function testNeutralizesControlCharactersAndMarkupFromTheServer(): void
    {
        $text = $this->render(new AuditFinding('T-1', Severity::Info, 'Title', 'Description', [
            'tables' => [['table' => "evil\e[2J<error>x</error>"]],
        ]));

        self::assertStringContainsString('evil?[2J<error>x</error>', $text);
        self::assertStringNotContainsString("\e", $text);
    }

    public function testShowsLineBreaksAndInvalidEncodingSafely(): void
    {
        $text = $this->render(new AuditFinding('T-1', Severity::Info, 'Title', 'Description', [
            'tables' => [['a' => "x\ny\tz", 'b' => "j ? 'é'", 'c' => "bad\xE9\x9B", 'd' => "c1\u{9B}"]],
        ]));

        self::assertStringContainsString('x\ny\tz', $text);
        self::assertStringContainsString("j ? 'é'", $text);
        self::assertStringContainsString('bad??', $text);
        self::assertStringContainsString('c1?', $text);
        self::assertStringNotContainsString("\x9B", $text);
    }

    private function render(AuditFinding $finding): string
    {
        $output = new BufferedOutput();
        (new FindingRenderer())->render($finding, $output);

        return $output->fetch();
    }
}
