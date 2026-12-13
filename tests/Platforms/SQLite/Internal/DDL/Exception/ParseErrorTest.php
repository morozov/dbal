<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Platforms\SQLite\Internal\DDL\Exception;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Lexer;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ParserEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParseErrorTest extends TestCase
{
    #[DataProvider('errorProvider')]
    public function testError(string $sql, string $message): void
    {
        self::assertSame($message, $this->parse($sql)->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function errorProvider(): iterable
    {
        yield 'truncated statement' => [
            'CREATE TABLE t (a',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 18:

                  1 | CREATE TABLE t (a
                    |                  ^

                Expected ")", ",", an identifier, a string or a keyword, found the end of input.
                MESSAGE,
        ];

        yield 'one expected terminal' => [
            'CREATE VIRTUAL',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 15:

                  1 | CREATE VIRTUAL
                    |               ^

                Expected TABLE, found the end of input.
                MESSAGE,
        ];

        yield 'the wildcard does not match the end of input' => [
            'CREATE VIRTUAL TABLE t USING m(a',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 33:

                  1 | CREATE VIRTUAL TABLE t USING m(a
                    |                                 ^

                Expected "(", ")", "," or any token, found the end of input.
                MESSAGE,
        ];

        yield 'unknown constraint keyword' => [
            'CREATE TABLE t (a, CONSTRAINT c FOO (a))',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 33:

                  1 | CREATE TABLE t (a, CONSTRAINT c FOO (a))
                    |                                 ^

                Expected ")", ",", CONSTRAINT, PRIMARY, UNIQUE, CHECK or FOREIGN, found "FOO".
                MESSAGE,
        ];

        yield 'trailing input after a complete statement' => [
            'CREATE TABLE t (a))',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 19:

                  1 | CREATE TABLE t (a))
                    |                   ^

                Expected ";", ",", an identifier, a string or a keyword, found ")".
                MESSAGE,
        ];

        yield 'unterminated string literal on an indented line' => [
            "CREATE TABLE t (\n\ta DEFAULT 'x\n)",
            <<<MESSAGE
                Unable to parse SQL at line 2, column 12:

                  2 | \ta DEFAULT 'x
                    | \t          ^

                Unrecognized token "'x\n)".
                MESSAGE,
        ];

        yield 'unexpected token on a later line' => [
            "CREATE TABLE t (a INTEGER,\r\n  b VARCHAR(10) COLLATE,\r\n  c)",
            <<<'MESSAGE'
                Unable to parse SQL at line 2, column 24:

                  2 |   b VARCHAR(10) COLLATE,
                    |                        ^

                Expected an identifier or a string, found ",".
                MESSAGE,
        ];
    }

    private function parse(string $sql): ParseError
    {
        try {
            (new ParserEngine())->parse($sql, (new Lexer())->tokenize($sql));
        } catch (ParseError $error) {
            return $error;
        }

        self::fail('The statement has no error.');
    }
}
