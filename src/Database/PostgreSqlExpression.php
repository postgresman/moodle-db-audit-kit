<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Database;

/**
 * Handles the text of expressions that PostgreSQL has reconstructed from its catalogs.
 */
final class PostgreSqlExpression
{
    // The first four alternatives are quoted text, which must stay as it is. "e", "E" and "$" only
    // start one when they are not the end of a name. Unterminated quotes extend to the end. The
    // server never returns comments, because it does not store them.
    private const TOKENS = <<<'REGEX'
        ~
            (?<![\w$\x80-\xFF]) [eE]' (?: [^'\\]++ | \\. | '' )*+ (?: ' | \z )
            | ' (?: [^']++ | '' )*+ (?: ' | \z )
            | " (?: [^"]++ | "" )*+ (?: " | \z )
            | (?<![\w$\x80-\xFF]) (?<tag> \$ (?: [A-Za-z_\x80-\xFF] [\w\x80-\xFF]*+ )? \$ ) .*? (?: \k<tag> | \z )
            | (?<bracket> \( )? (?<space> [\x09-\x0D\x20]++ )
        ~xs
        REGEX;

    /**
     * Puts an expression on one line by reducing the whitespace between its tokens. The content of
     * string literals and quoted names is not changed, even if it contains line breaks.
     */
    public static function toSingleLine(string $expression): string
    {
        $result = preg_replace_callback(
            self::TOKENS,
            static fn (array $match): string => match (true) {
                ($match['space'] ?? '') === '' => $match[0],
                ($match['bracket'] ?? '') !== '' => '(',
                default => ' ',
            },
            $expression,
        );

        return trim($result ?? $expression, ' ');
    }
}
