<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use function array_merge;
use function array_pop;
use function count;
use function implode;

/**
 * Describes token types in error messages.
 *
 * @internal
 */
final class TokenDescriptions
{
    /** The number of keywords above which a phrase names them as "a keyword". */
    private const MAXIMUM_LISTED_KEYWORDS = 5;

    /**
     * Describes the token types as a phrase, such as 'an identifier or a string'.
     *
     * @param list<TokenType> $types
     */
    public static function phrase(array $types): string
    {
        $phrases  = [];
        $keywords = [];

        foreach ($types as $type) {
            $phrase = self::describe($type);

            if ($phrase !== null) {
                $phrases[] = $phrase;
            } else {
                $keywords = array_merge($keywords, self::keywords($type));
            }
        }

        if (count($keywords) > self::MAXIMUM_LISTED_KEYWORDS) {
            $phrases[] = 'a keyword';
        } else {
            $phrases = array_merge($phrases, $keywords);
        }

        if (count($phrases) < 2) {
            return implode('', $phrases);
        }

        $last = array_pop($phrases);

        return implode(', ', $phrases) . ' or ' . $last;
    }

    /** Describes a token type that isn't a keyword, or returns null for a keyword. */
    private static function describe(TokenType $type): ?string
    {
        return match ($type) {
            TokenType::EOF => 'the end of input',
            TokenType::ID => 'an identifier',
            TokenType::STRING => 'a string',
            TokenType::INTEGER => 'an integer',
            TokenType::FLOAT => 'a floating-point number',
            TokenType::BLOB => 'a blob',
            TokenType::VARIABLE => 'a parameter',
            TokenType::QNUMBER => 'a number',
            TokenType::ANY => 'any token',
            TokenType::SEMI => '";"',
            TokenType::LP => '"("',
            TokenType::RP => '")"',
            TokenType::COMMA => '","',
            TokenType::DOT => '"."',
            TokenType::EQ => '"="',
            TokenType::NE => '"<>"',
            TokenType::LT => '"<"',
            TokenType::LE => '"<="',
            TokenType::GT => '">"',
            TokenType::GE => '">="',
            TokenType::LSHIFT => '"<<"',
            TokenType::RSHIFT => '">>"',
            TokenType::PLUS => '"+"',
            TokenType::MINUS => '"-"',
            TokenType::STAR => '"*"',
            TokenType::SLASH => '"/"',
            TokenType::REM => '"%"',
            TokenType::CONCAT => '"||"',
            TokenType::BITAND => '"&"',
            TokenType::BITOR => '"|"',
            TokenType::BITNOT => '"~"',
            TokenType::PTR => '"->"',
            default => null,
        };
    }

    /** @return list<string> */
    private static function keywords(TokenType $type): array
    {
        $keywords = [];

        foreach (Keywords::TOKEN_TYPES as $keyword => $keywordType) {
            if ($keywordType !== $type) {
                continue;
            }

            $keywords[] = $keyword;
        }

        return $keywords;
    }
}
