<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Tests\Unit\Database;

use MoodleDbAuditKit\Database\PostgreSqlExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgreSqlExpressionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function expressions(): iterable
    {
        yield 'multiline case' => [
            "(\nCASE\n    WHEN c > 1 THEN 'a'::text\n    ELSE 'b'::text\nEND)",
            "(CASE WHEN c > 1 THEN 'a'::text ELSE 'b'::text END)",
        ];
        yield 'surrounding whitespace' => ["\n  a\r\n\t+ b ", 'a + b'];
        yield 'single line' => ["(deleted = 0) AND (city = 'x'::text)", "(deleted = 0) AND (city = 'x'::text)"];
        yield 'literal' => ["a  =  'two  spaces\nand a line'  OR  b", "a = 'two  spaces\nand a line' OR b"];
        yield 'doubled quote' => ["'it''s  (  x'  ||  y", "'it''s  (  x' || y"];
        yield 'escape string' => ["E'a\\\\  \\'  b'  ||  c", "E'a\\\\  \\'  b' || c"];
        yield 'backslash in a standard string' => ["'a\\'  ||  'b  c'", "'a\\' || 'b  c'"];
        yield 'name that ends in e' => ["date'x\\'  ||  'b  c'", "date'x\\' || 'b  c'"];
        yield 'quoted name' => ["\"Two  \"\"Spaces\n'\"  +  1", "\"Two  \"\"Spaces\n'\" + 1"];
        yield 'dollar quotes' => ['$$a  \'  b$$  ||  $x$c  $$  d$x$  ||  e', '$$a  \'  b$$ || $x$c  $$  d$x$ || e'];
        yield 'dollar in a name' => ['a$b$  +  c$b$  +  d', 'a$b$ + c$b$ + d'];
        yield 'question mark operators' => ["(j ? 'a  b'::text)\n AND (j ?| k)", "(j ? 'a  b'::text) AND (j ?| k)"];
        yield 'invalid encoding' => ["\xE9  =  '\xE9  \xE9'", "\xE9 = '\xE9  \xE9'"];
        yield 'unterminated literal' => ["a  =  'b  c", "a = 'b  c"];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('expressions')]
    public function testReducesWhitespaceOnlyBetweenTokens(string $expression, string $expected): void
    {
        self::assertSame($expected, PostgreSqlExpression::toSingleLine($expression));
    }

    public function testKeepsVeryLongLiterals(): void
    {
        $literal = "'" . str_repeat("it''s  ", 100_000) . "'";

        self::assertSame("a = $literal", PostgreSqlExpression::toSingleLine("a\n=\n$literal"));
    }
}
