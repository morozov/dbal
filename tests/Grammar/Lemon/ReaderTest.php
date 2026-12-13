<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Grammar\Lemon;

use Doctrine\DBAL\Grammar\GrammarException;
use Doctrine\DBAL\Grammar\Lemon\Associativity;
use Doctrine\DBAL\Grammar\Lemon\PrecedenceLevel;
use Doctrine\DBAL\Grammar\Lemon\Reader;
use Doctrine\DBAL\Grammar\Lemon\Rule;
use Doctrine\DBAL\Grammar\Lemon\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReaderTest extends TestCase
{
    private const GRAMMAR = <<<'GRAMMAR'
        %include {
        /* a brace in a comment: { */
        static const char *z = "}";
        static const char c = '{';
        }
        %token_prefix TK_
        %name parser
        %token_type {Token}
        %type expr {Expr*}
        %destructor expr {free($$);}
        %token SELECT FROM.
        %fallback ID KEY.
        %fallback ID ROWID.
        %wildcard ANY.
        %token_class ids ID|STRING.
        %left PLUS MINUS.
        %right NOT.
        %nonassoc EQ.

        // a comment
        cmd ::= SELECT expr(X) FROM ids. { use(X); }
        expr(A) ::= expr(B) PLUS|MINUS expr(C). { A = op(B, C); }
        expr ::= NOT expr. [NOT]
        expr ::= .
        %ifdef X
        expr ::= EXCLUDED_BY_IFDEF.
        %else
        expr ::= INCLUDED_BY_ELSE.
        %endif
        %ifndef X
        expr ::= INCLUDED_BY_IFNDEF.
        %else
        expr ::= EXCLUDED_BY_ELSE.
        %endif
        %if !X && !Y
        expr ::= INCLUDED_BY_IF.
        %ifdef Y
        expr ::= EXCLUDED_BY_NESTED_IFDEF.
        %endif
        %endif
        %ifdef X
        %ifdef Y
        expr ::= EXCLUDED_BY_BOTH_IFDEFS.
        %else
        expr ::= EXCLUDED_BY_ELSE_IN_OUTER_IFDEF.
        %endif
        %ifndef Y
        expr ::= EXCLUDED_BY_OUTER_IFDEF.
        %endif
        expr ::= EXCLUDED_AFTER_NESTED_ENDIF.
        %endif
        GRAMMAR;

    public function testRead(): void
    {
        $grammar = (new Reader())->read(self::GRAMMAR);

        self::assertSame([
            'SELECT',
            'FROM',
            'ID',
            'KEY',
            'ROWID',
            'ANY',
            'STRING',
            'PLUS',
            'MINUS',
            'NOT',
            'EQ',
            'INCLUDED_BY_ELSE',
            'INCLUDED_BY_IFNDEF',
            'INCLUDED_BY_IF',
        ], $grammar->terminals);

        self::assertEquals([
            new Rule('cmd', [['SELECT'], ['expr'], ['FROM'], ['ids']], null),
            new Rule('expr', [['expr'], ['PLUS', 'MINUS'], ['expr']], null),
            new Rule('expr', [['NOT'], ['expr']], 'NOT'),
            new Rule('expr', [], null),
            new Rule('expr', [['INCLUDED_BY_ELSE']], null),
            new Rule('expr', [['INCLUDED_BY_IFNDEF']], null),
            new Rule('expr', [['INCLUDED_BY_IF']], null),
        ], $grammar->rules);

        self::assertSame(['ID' => ['KEY', 'ROWID']], $grammar->fallbacks);
        self::assertSame('ANY', $grammar->wildcard);
        self::assertSame(['ids' => ['ID', 'STRING']], $grammar->tokenClasses);
        self::assertEquals([
            new PrecedenceLevel(Associativity::LEFT, ['PLUS', 'MINUS']),
            new PrecedenceLevel(Associativity::RIGHT, ['NOT']),
            new PrecedenceLevel(Associativity::NON_ASSOCIATIVE, ['EQ']),
        ], $grammar->precedence);
        self::assertSame('TK_', $grammar->tokenPrefix);
    }

    public function testWrittenGrammarReadsBack(): void
    {
        $reader  = new Reader();
        $grammar = $reader->read(self::GRAMMAR);

        self::assertEquals($grammar, $reader->read((new Writer())->write($grammar, ['A header.'])));
    }

    #[DataProvider('invalidGrammarProvider')]
    public function testInvalidGrammar(string $source): void
    {
        $reader = new Reader();

        $this->expectException(GrammarException::class);
        $reader->read($source);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidGrammarProvider(): iterable
    {
        yield 'unsupported directive' => ['%unknown X.'];
        yield 'unterminated code block' => ['cmd ::= A. { x();'];
        yield 'unterminated comment' => ['cmd ::= A. /* x'];
        yield 'unexpected character' => ['cmd ::= A & B.'];
        yield 'rule without terminator' => ['cmd ::= A'];
        yield 'nonterminal in a precedence directive' => ['%left a.'];
        yield 'unmatched %endif' => ["%endif\ncmd ::= A."];
        yield 'unterminated %if' => ["%ifdef X\ncmd ::= A."];
        yield 'incomplete %fallback' => ['%fallback ID.'];
        yield 'repeated %fallback' => ["%fallback ID KEY.\n%fallback STRING KEY."];
        yield '%start_symbol' => ["%start_symbol b\na ::= B."];
    }
}
