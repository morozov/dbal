<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Grammar;

use Doctrine\DBAL\Grammar\GrammarException;
use Doctrine\DBAL\Grammar\Lalr\TableBuilder;
use Doctrine\DBAL\Grammar\Lemon\Reader;
use Doctrine\DBAL\Grammar\ParserWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParserWriterTest extends TestCase
{
    #[DataProvider('invalidGrammarProvider')]
    public function testInvalidGrammar(string $grammar, string $message): void
    {
        $tables = (new TableBuilder())->build((new Reader())->read($grammar));
        $writer = new ParserWriter();

        $this->expectException(GrammarException::class);
        $this->expectExceptionMessage($message);

        $writer->write($tables, [], 'Parser', []);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidGrammarProvider(): iterable
    {
        yield 'two rules with the same case name' => [
            <<<'LEMON'
                start ::= a_b.
                start ::= a b.
                a_b ::= X.
                a ::= X.
                b ::= Y.
                LEMON,
            'Two rules have the case name "start__a_b".',
        ];

        yield 'terminal named as the end of input' => [
            'start ::= EOF.',
            'Terminal "EOF" is reserved.',
        ];
    }
}
