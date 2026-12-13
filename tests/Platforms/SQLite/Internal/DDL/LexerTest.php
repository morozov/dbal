<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Lexer;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Token;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TokenType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LexerTest extends TestCase
{
    /** @param list<Token> $expected */
    #[DataProvider('tokenProvider')]
    public function testTokenize(string $sql, array $expected): void
    {
        self::assertEquals($expected, (new Lexer())->tokenize($sql));
    }

    /** @return iterable<string, array{string, list<Token>}> */
    public static function tokenProvider(): iterable
    {
        yield 'whitespace' => [" \t\n\f\r\x0B", [new Token(TokenType::SPACE, " \t\n\f\r\x0B", 0)]];
        yield 'byte order mark' => [
            "\xEF\xBB\xBFa",
            [
                new Token(TokenType::SPACE, "\xEF\xBB\xBF", 0),
                new Token(TokenType::ID, 'a', 3),
            ],
        ];

        yield 'line comment' => [
            "-- x\na",
            [
                new Token(TokenType::COMMENT, '-- x', 0),
                new Token(TokenType::SPACE, "\n", 4),
                new Token(TokenType::ID, 'a', 5),
            ],
        ];

        yield 'block comment' => [
            '/* x */a',
            [
                new Token(TokenType::COMMENT, '/* x */', 0),
                new Token(TokenType::ID, 'a', 7),
            ],
        ];

        yield 'empty block comment' => [
            '/**/a',
            [
                new Token(TokenType::COMMENT, '/**/', 0),
                new Token(TokenType::ID, 'a', 4),
            ],
        ];

        yield 'unterminated block comment' => [
            'a /*/ x',
            [
                new Token(TokenType::ID, 'a', 0),
                new Token(TokenType::SPACE, ' ', 1),
                new Token(TokenType::COMMENT, '/*/ x', 2),
            ],
        ];

        yield 'block comment opening at the end' => ['a /*', [
            new Token(TokenType::ID, 'a', 0),
            new Token(TokenType::SPACE, ' ', 1),
            new Token(TokenType::SLASH, '/', 2),
            new Token(TokenType::STAR, '*', 3),
        ],
        ];

        yield 'operators' => ['-> ->> - ( ) ; + * / % = == <= <> << < >= >> > != || | , & ~ .', [
            new Token(TokenType::PTR, '->', 0),
            new Token(TokenType::SPACE, ' ', 2),
            new Token(TokenType::PTR, '->>', 3),
            new Token(TokenType::SPACE, ' ', 6),
            new Token(TokenType::MINUS, '-', 7),
            new Token(TokenType::SPACE, ' ', 8),
            new Token(TokenType::LP, '(', 9),
            new Token(TokenType::SPACE, ' ', 10),
            new Token(TokenType::RP, ')', 11),
            new Token(TokenType::SPACE, ' ', 12),
            new Token(TokenType::SEMI, ';', 13),
            new Token(TokenType::SPACE, ' ', 14),
            new Token(TokenType::PLUS, '+', 15),
            new Token(TokenType::SPACE, ' ', 16),
            new Token(TokenType::STAR, '*', 17),
            new Token(TokenType::SPACE, ' ', 18),
            new Token(TokenType::SLASH, '/', 19),
            new Token(TokenType::SPACE, ' ', 20),
            new Token(TokenType::REM, '%', 21),
            new Token(TokenType::SPACE, ' ', 22),
            new Token(TokenType::EQ, '=', 23),
            new Token(TokenType::SPACE, ' ', 24),
            new Token(TokenType::EQ, '==', 25),
            new Token(TokenType::SPACE, ' ', 27),
            new Token(TokenType::LE, '<=', 28),
            new Token(TokenType::SPACE, ' ', 30),
            new Token(TokenType::NE, '<>', 31),
            new Token(TokenType::SPACE, ' ', 33),
            new Token(TokenType::LSHIFT, '<<', 34),
            new Token(TokenType::SPACE, ' ', 36),
            new Token(TokenType::LT, '<', 37),
            new Token(TokenType::SPACE, ' ', 38),
            new Token(TokenType::GE, '>=', 39),
            new Token(TokenType::SPACE, ' ', 41),
            new Token(TokenType::RSHIFT, '>>', 42),
            new Token(TokenType::SPACE, ' ', 44),
            new Token(TokenType::GT, '>', 45),
            new Token(TokenType::SPACE, ' ', 46),
            new Token(TokenType::NE, '!=', 47),
            new Token(TokenType::SPACE, ' ', 49),
            new Token(TokenType::CONCAT, '||', 50),
            new Token(TokenType::SPACE, ' ', 52),
            new Token(TokenType::BITOR, '|', 53),
            new Token(TokenType::SPACE, ' ', 54),
            new Token(TokenType::COMMA, ',', 55),
            new Token(TokenType::SPACE, ' ', 56),
            new Token(TokenType::BITAND, '&', 57),
            new Token(TokenType::SPACE, ' ', 58),
            new Token(TokenType::BITNOT, '~', 59),
            new Token(TokenType::SPACE, ' ', 60),
            new Token(TokenType::DOT, '.', 61),
        ],
        ];

        yield 'string' => ["'it''s'", [new Token(TokenType::STRING, "'it''s'", 0)]];
        yield 'double-quoted identifier' => ['"a""b"', [new Token(TokenType::ID, '"a""b"', 0)]];
        yield 'identifier in backticks' => ['`a``b`', [new Token(TokenType::ID, '`a``b`', 0)]];
        yield 'bracketed identifier' => ['[a b]', [new Token(TokenType::ID, '[a b]', 0)]];

        yield 'integer' => ['12', [new Token(TokenType::INTEGER, '12', 0)]];
        yield 'hexadecimal integer' => ['0x1F', [new Token(TokenType::INTEGER, '0x1F', 0)]];
        yield 'hexadecimal integer with an exponent letter' => ['0x1E', [new Token(TokenType::INTEGER, '0x1E', 0)]];
        yield 'real' => ['1.5', [new Token(TokenType::FLOAT, '1.5', 0)]];
        yield 'real ending with a point' => ['1.', [new Token(TokenType::FLOAT, '1.', 0)]];
        yield 'real starting with a point' => ['.5', [new Token(TokenType::FLOAT, '.5', 0)]];
        yield 'real with an exponent' => ['1e10', [new Token(TokenType::FLOAT, '1e10', 0)]];
        yield 'real with a signed exponent' => ['1E-5', [new Token(TokenType::FLOAT, '1E-5', 0)]];
        yield 'number with a digit separator' => ['1_000', [new Token(TokenType::QNUMBER, '1_000', 0)]];
        yield 'integer before a point and a word' => [
            '0x1.a',
            [
                new Token(TokenType::INTEGER, '0x1', 0),
                new Token(TokenType::DOT, '.', 3),
                new Token(TokenType::ID, 'a', 4),
            ],
        ];

        yield 'numbered parameter' => ['?1', [new Token(TokenType::VARIABLE, '?1', 0)]];
        yield 'anonymous parameter' => ['?', [new Token(TokenType::VARIABLE, '?', 0)]];
        yield 'named parameters' => [':a @a $a #a', [
            new Token(TokenType::VARIABLE, ':a', 0),
            new Token(TokenType::SPACE, ' ', 2),
            new Token(TokenType::VARIABLE, '@a', 3),
            new Token(TokenType::SPACE, ' ', 5),
            new Token(TokenType::VARIABLE, '$a', 6),
            new Token(TokenType::SPACE, ' ', 8),
            new Token(TokenType::VARIABLE, '#a', 9),
        ],
        ];

        yield 'parameter with a namespace' => [
            '$a::b:c',
            [
                new Token(TokenType::VARIABLE, '$a::b', 0),
                new Token(TokenType::VARIABLE, ':c', 5),
            ],
        ];

        yield 'parameter with a suffix' => ['$a(b)', [new Token(TokenType::VARIABLE, '$a(b)', 0)]];
        yield 'blob' => ["x'0A1b'", [new Token(TokenType::BLOB, "x'0A1b'", 0)]];

        yield 'keyword in any case' => ['Create', [new Token(TokenType::CREATE, 'Create', 0)]];
        yield 'keyword of a terminal with several keywords' => ['cross', [new Token(TokenType::JOIN_KW, 'cross', 0)]];
        yield 'word with a digit' => ['key1', [new Token(TokenType::ID, 'key1', 0)]];
        yield 'word with a dollar sign' => ['key$', [new Token(TokenType::ID, 'key$', 0)]];
        yield 'word with a non-ASCII character' => ["k\xC3\xA9y", [new Token(TokenType::ID, "k\xC3\xA9y", 0)]];
        yield 'word starting with x' => ['x', [new Token(TokenType::ID, 'x', 0)]];
        yield 'quoted keyword' => ['"KEY"', [new Token(TokenType::ID, '"KEY"', 0)]];

        yield 'WINDOW before a name and AS' => ['WINDOW w AS', [
            new Token(TokenType::WINDOW, 'WINDOW', 0),
            new Token(TokenType::SPACE, ' ', 6),
            new Token(TokenType::ID, 'w', 7),
            new Token(TokenType::SPACE, ' ', 8),
            new Token(TokenType::AS, 'AS', 9),
        ],
        ];

        yield 'WINDOW before a keyword that falls back to an identifier' => ['WINDOW key AS', [
            new Token(TokenType::WINDOW, 'WINDOW', 0),
            new Token(TokenType::SPACE, ' ', 6),
            new Token(TokenType::KEY, 'key', 7),
            new Token(TokenType::SPACE, ' ', 10),
            new Token(TokenType::AS, 'AS', 11),
        ],
        ];

        yield 'WINDOW before a string' => ["WINDOW 'w' AS", [
            new Token(TokenType::WINDOW, 'WINDOW', 0),
            new Token(TokenType::SPACE, ' ', 6),
            new Token(TokenType::STRING, "'w'", 7),
            new Token(TokenType::SPACE, ' ', 10),
            new Token(TokenType::AS, 'AS', 11),
        ],
        ];

        yield 'WINDOW as an identifier' => [
            'WINDOW w',
            [
                new Token(TokenType::ID, 'WINDOW', 0),
                new Token(TokenType::SPACE, ' ', 6),
                new Token(TokenType::ID, 'w', 7),
            ],
        ];

        yield 'OVER after a parenthesis' => [') OVER (', [
            new Token(TokenType::RP, ')', 0),
            new Token(TokenType::SPACE, ' ', 1),
            new Token(TokenType::OVER, 'OVER', 2),
            new Token(TokenType::SPACE, ' ', 6),
            new Token(TokenType::LP, '(', 7),
        ],
        ];

        yield 'OVER after a parenthesis before a name' => [') /* x */ OVER w', [
            new Token(TokenType::RP, ')', 0),
            new Token(TokenType::SPACE, ' ', 1),
            new Token(TokenType::COMMENT, '/* x */', 2),
            new Token(TokenType::SPACE, ' ', 9),
            new Token(TokenType::OVER, 'OVER', 10),
            new Token(TokenType::SPACE, ' ', 14),
            new Token(TokenType::ID, 'w', 15),
        ],
        ];

        yield 'OVER as an identifier' => ['a OVER (', [
            new Token(TokenType::ID, 'a', 0),
            new Token(TokenType::SPACE, ' ', 1),
            new Token(TokenType::ID, 'OVER', 2),
            new Token(TokenType::SPACE, ' ', 6),
            new Token(TokenType::LP, '(', 7),
        ],
        ];

        yield 'FILTER after a parenthesis' => [') FILTER (', [
            new Token(TokenType::RP, ')', 0),
            new Token(TokenType::SPACE, ' ', 1),
            new Token(TokenType::FILTER, 'FILTER', 2),
            new Token(TokenType::SPACE, ' ', 8),
            new Token(TokenType::LP, '(', 9),
        ],
        ];

        yield 'FILTER not after a parenthesis' => ['a FILTER (', [
            new Token(TokenType::ID, 'a', 0),
            new Token(TokenType::SPACE, ' ', 1),
            new Token(TokenType::ID, 'FILTER', 2),
            new Token(TokenType::SPACE, ' ', 8),
            new Token(TokenType::LP, '(', 9),
        ],
        ];

        yield 'FILTER as an identifier' => [
            ') FILTER',
            [
                new Token(TokenType::RP, ')', 0),
                new Token(TokenType::SPACE, ' ', 1),
                new Token(TokenType::ID, 'FILTER', 2),
            ],
        ];
    }

    #[DataProvider('unrecognizedTokenProvider')]
    public function testUnrecognizedToken(string $sql, string $message): void
    {
        $this->expectException(ParseError::class);
        $this->expectExceptionMessage($message);

        (new Lexer())->tokenize($sql);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unrecognizedTokenProvider(): iterable
    {
        yield 'unterminated string' => [
            "a 'b''",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 3:

                  1 | a 'b''
                    |   ^

                Unrecognized token "'b''".
                MESSAGE,
        ];

        yield 'unterminated quoted identifier' => [
            'a "b',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 3:

                  1 | a "b
                    |   ^

                Unrecognized token ""b".
                MESSAGE,
        ];

        yield 'unterminated bracketed identifier' => [
            'a [b',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 3:

                  1 | a [b
                    |   ^

                Unrecognized token "[b".
                MESSAGE,
        ];

        yield 'blob with an odd number of digits' => [
            "x'ABC' d",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | x'ABC' d
                    | ^

                Unrecognized token "x'ABC'".
                MESSAGE,
        ];

        yield 'blob with a non-hexadecimal digit' => [
            "x'AG'",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | x'AG'
                    | ^

                Unrecognized token "x'AG'".
                MESSAGE,
        ];

        yield 'unterminated blob' => [
            "x'AB",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | x'AB
                    | ^

                Unrecognized token "x'AB".
                MESSAGE,
        ];

        yield 'number followed by a word' => [
            '1x',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | 1x
                    | ^

                Unrecognized token "1x".
                MESSAGE,
        ];

        yield 'hexadecimal prefix without digits' => [
            '0x',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | 0x
                    | ^

                Unrecognized token "0x".
                MESSAGE,
        ];

        yield 'exclamation mark' => [
            'a !b',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 3:

                  1 | a !b
                    |   ^

                Unrecognized token "!".
                MESSAGE,
        ];

        yield 'parameter without a name' => [
            '$ a',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | $ a
                    | ^

                Unrecognized token "$".
                MESSAGE,
        ];

        yield 'parameter with an unterminated suffix' => [
            '$a(b c)',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | $a(b c)
                    | ^

                Unrecognized token "$a(b".
                MESSAGE,
        ];

        yield 'backslash' => [
            'a\\',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 2:

                  1 | a\
                    |  ^

                Unrecognized token "\".
                MESSAGE,
        ];

        yield 'vertical tab' => [
            "\x0Ba",
            "Unable to parse SQL at line 1, column 1:\n\n  1 | \x0Ba\n    | ^\n\nUnrecognized token \"\x0B\".",
        ];
    }
}
