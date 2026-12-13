<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Grammar;

use Doctrine\DBAL\Grammar\GrammarException;
use Doctrine\DBAL\Grammar\KeywordTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeywordTableTest extends TestCase
{
    private const SOURCE = <<<'C'
        #ifdef SQLITE_OMIT_CAST
        #  define CAST 0
        #else
        #  define CAST 0x00000001
        #endif
        #if defined(SQLITE_OMIT_VIEW) && \
            defined(SQLITE_OMIT_TRIGGER)
        #  define VIEW 0x00000002
        #else
        #  define VIEW 0
        #endif
        #ifndef SQLITE_ENABLE_ORDERED_SET_AGGREGATES
        #  define ORDERSET 0
        #else
        #  define ORDERSET 0x00000004
        #endif
        #define ALWAYS 1
        static Keyword aKeywordTable[] = {
          { "CAST",   "TK_CAST",   CAST,        0 },
          { "VIEW",   "TK_VIEW",   VIEW,        0 },
          { "TABLE",  "TK_TABLE",  ALWAYS,      0 },
          { "INDEX",  "TK_INDEX",  CAST|VIEW,   0 },
          { "WITHIN", "TK_WITHIN", ORDERSET,    0 },
        };
        C;

    public function testRead(): void
    {
        self::assertSame(
            ['CAST' => 'CAST', 'TABLE' => 'TABLE', 'INDEX' => 'INDEX'],
            KeywordTable::read(self::SOURCE, 'TK_'),
        );
    }

    #[DataProvider('invalidSourceProvider')]
    public function testInvalidSource(string $source): void
    {
        $this->expectException(GrammarException::class);
        KeywordTable::read($source, 'TK_');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSourceProvider(): iterable
    {
        yield 'no keyword table' => ['#define ALWAYS 1'];
        yield 'unterminated keyword table' => ["#define ALWAYS 1\nstatic Keyword aKeywordTable[] = {"];
        yield 'token without the prefix' => [<<<'C'
            #define ALWAYS 1
            static Keyword aKeywordTable[] = {
              { "TABLE", "TABLE", ALWAYS, 0 },
            };
            C,
        ];

        yield 'undefined mask' => [<<<'C'
            static Keyword aKeywordTable[] = {
              { "TABLE", "TK_TABLE", ALWAYS, 0 },
            };
            C,
        ];

        yield 'unmatched #else' => ["#else\nstatic Keyword aKeywordTable[] = {\n};"];
        yield 'unmatched #endif' => ["#endif\nstatic Keyword aKeywordTable[] = {\n};"];
        yield 'unterminated #ifdef' => ["#ifdef X\nstatic Keyword aKeywordTable[] = {\n};"];
    }
}
