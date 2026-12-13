<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Grammar\Lalr;

use Doctrine\DBAL\Grammar\GrammarException;
use Doctrine\DBAL\Grammar\Lalr\ErrorAction;
use Doctrine\DBAL\Grammar\Lalr\ParseTables;
use Doctrine\DBAL\Grammar\Lalr\ReduceAction;
use Doctrine\DBAL\Grammar\Lalr\ShiftAction;
use Doctrine\DBAL\Grammar\Lalr\TableBuilder;
use Doctrine\DBAL\Grammar\Lemon\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_flip;
use function array_map;
use function array_search;
use function implode;
use function in_array;
use function rtrim;

final class TableBuilderTest extends TestCase
{
    private const OPERATORS = <<<'LEMON'
        %nonassoc EQ.
        %left PLUS.
        %left STAR.
        %right POW.
        start ::= e.
        e ::= e EQ e.
        e ::= e PLUS e.
        e ::= e STAR e.
        e ::= e POW e.
        e ::= MINUS e. [STAR]
        e ::= NUM.
        LEMON;

    /** @param list<string> $path */
    #[DataProvider('actionProvider')]
    public function testAction(string $grammar, array $path, string $lookahead, string $expected): void
    {
        $tables = $this->build($grammar);

        self::assertSame($expected, $this->action($tables, $this->stateAfter($tables, $path), $lookahead));
    }

    /** @return iterable<string, array{string, list<string>, string, string}> */
    public static function actionProvider(): iterable
    {
        yield 'higher precedence shifts' => [self::OPERATORS, ['e', 'PLUS', 'e'], 'STAR', 'shift'];
        yield 'lower precedence reduces' => [self::OPERATORS, ['e', 'STAR', 'e'], 'PLUS', 'reduce e ::= e STAR e'];
        yield 'left associativity reduces' => [self::OPERATORS, ['e', 'PLUS', 'e'], 'PLUS', 'reduce e ::= e PLUS e'];
        yield 'right associativity shifts' => [self::OPERATORS, ['e', 'POW', 'e'], 'POW', 'shift'];
        yield 'non-associativity is an error' => [self::OPERATORS, ['e', 'EQ', 'e'], 'EQ', 'error'];
        yield 'non-associativity keeps the reduction' => [
            self::OPERATORS,
            ['e', 'EQ', 'e'],
            '$',
            'reduce e ::= e EQ e',
        ];

        yield 'explicit rule precedence' => [self::OPERATORS, ['MINUS', 'e'], 'PLUS', 'reduce e ::= MINUS e'];

        yield 'reduce-reduce conflict resolved by precedence' => [
            <<<'LEMON'
                %left X.
                %left Y.
                start ::= a B.
                start ::= b B.
                start ::= b C.
                a ::= C. [Y]
                b ::= C. [X]
                LEMON,
            ['C'],
            'B',
            'reduce a ::= C',
        ];

        $defaults = <<<'LEMON'
            start ::= A x.
            start ::= A y B.
            start ::= A y C.
            x ::= D.
            y ::= D.
            LEMON;

        yield 'the most frequent reduction is the default' => [$defaults, ['A', 'D'], 'A', 'reduce y ::= D'];
        yield 'other reductions stay explicit' => [$defaults, ['A', 'D'], '$', 'reduce x ::= D'];

        yield 'a tie goes to the reduction on the lowest terminal' => [
            <<<'LEMON'
                start ::= A x.
                start ::= A y B.
                x ::= D.
                y ::= D.
                LEMON,
            ['A', 'D'],
            'A',
            'reduce x ::= D',
        ];

        yield 'a state that always reduces ignores non-associativity' => [
            <<<'LEMON'
                %nonassoc EQ.
                start ::= e.
                e ::= e EQ e.
                e ::= NUM.
                LEMON,
            ['e', 'EQ', 'e'],
            'EQ',
            'reduce e ::= e EQ e',
        ];

        yield 'a token class is the same symbol as its multi-terminal' => [
            <<<'LEMON'
                %token_class ids ID|STRING.
                start ::= ids X.
                start ::= ID|STRING Y.
                LEMON,
            ['ID'],
            'Y',
            'shift',
        ];

        yield 'non-associativity overrides a reduction on the same terminal' => [
            <<<'LEMON'
                %nonassoc EQ.
                %left HIGH.
                start ::= e.
                start ::= f A.
                start ::= f B.
                start ::= f C.
                e ::= e EQ e.
                e ::= NUM.
                f ::= e EQ e. [HIGH]
                LEMON,
            ['e', 'EQ', 'e'],
            'EQ',
            'error',
        ];

        yield 'the start rule is never the default' => [
            <<<'LEMON'
                start ::= list.
                list ::= list COMMA A.
                list ::= A.
                LEMON,
            ['list'],
            'A',
            'error',
        ];
    }

    #[DataProvider('unresolvedConflictProvider')]
    public function testUnresolvedConflict(string $grammar): void
    {
        $this->expectException(GrammarException::class);
        $this->expectExceptionMessage('Unresolved conflict');

        $this->build($grammar);
    }

    /** @return iterable<string, array{string}> */
    public static function unresolvedConflictProvider(): iterable
    {
        yield 'shift-reduce without precedence' => [
            <<<'LEMON'
                start ::= e.
                e ::= e PLUS e.
                e ::= NUM.
                LEMON,
        ];

        yield 'shift-reduce with a rule without precedence' => [
            <<<'LEMON'
                %left PLUS.
                start ::= e.
                e ::= e PLUS e.
                e ::= MINUS e.
                e ::= NUM.
                LEMON,
        ];

        yield 'reduce-reduce with equal precedence' => [
            <<<'LEMON'
                %left X.
                start ::= a.
                start ::= b.
                a ::= C. [X]
                b ::= C. [X]
                LEMON,
        ];

        yield 'shift-shift through a token class' => [
            <<<'LEMON'
                %token_class ids ID|STRING.
                start ::= ID X.
                start ::= ids Y.
                LEMON,
        ];
    }

    public function testWildcardShiftPreventsDefault(): void
    {
        $tables = $this->build(<<<'LEMON'
            %wildcard ANY.
            start ::= A x.
            start ::= A ANY ANY.
            x ::= .
            LEMON);

        $state = $this->stateAfter($tables, ['A']);

        self::assertNull($tables->defaults[$state]);
        self::assertSame('reduce x ::=', $this->action($tables, $state, '$'));
    }

    public function testFallbacks(): void
    {
        $tables = $this->build(<<<'LEMON'
            %fallback ID KEY ROWID.
            start ::= ID KEY ROWID.
            LEMON);

        $fallbacks = [];

        foreach ($tables->fallbacks as $terminal => $target) {
            $fallbacks[$tables->terminals[$terminal]] = $tables->terminals[$target];
        }

        self::assertSame(['KEY' => 'ID', 'ROWID' => 'ID'], $fallbacks);
    }

    #[DataProvider('invalidGrammarProvider')]
    public function testInvalidGrammar(string $grammar, string $message): void
    {
        $this->expectException(GrammarException::class);
        $this->expectExceptionMessage($message);

        $this->build($grammar);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidGrammarProvider(): iterable
    {
        yield 'start symbol on a right-hand side' => [
            "e ::= e PLUS NUM.\ne ::= NUM.",
            'The start symbol "e" occurs on the right-hand side of a rule.',
        ];

        yield 'nonterminal without rules' => [
            'start ::= x.',
            'Nonterminal "x" has no rules.',
        ];

        yield 'terminal with two precedences' => [
            "%left A.\n%right A.\nstart ::= A.",
            'Terminal "A" has more than one precedence.',
        ];

        yield 'nonterminal that derives itself' => [
            "start ::= a.\na ::= b.\nb ::= a.\nb ::= X.",
            'Nonterminal "a" derives itself.',
        ];

        yield 'nonterminal that derives itself next to symbols that derive nothing' => [
            "start ::= a.\na ::= c b c.\nb ::= a.\nb ::= X.\nc ::= .",
            'Nonterminal "a" derives itself.',
        ];

        yield 'rule that can not be reduced' => [
            <<<'LEMON'
                %left X.
                %left Y.
                start ::= a.
                start ::= b.
                a ::= C. [X]
                b ::= C. [Y]
                LEMON,
            'Rule "a ::= C." can not be reduced.',
        ];
    }

    private function build(string $grammar): ParseTables
    {
        return (new TableBuilder())->build((new Reader())->read($grammar));
    }

    /**
     * Returns the state the parser is in after it has shifted the terminals and gone to the nonterminals of a path
     * from the start state.
     *
     * @param list<string> $path
     */
    private function stateAfter(ParseTables $tables, array $path): int
    {
        $state = 0;

        foreach ($path as $symbol) {
            if (in_array($symbol, $tables->terminals, true)) {
                $action = $tables->actions[$state][$this->terminal($tables, $symbol)];

                self::assertInstanceOf(ShiftAction::class, $action);

                $state = $action->state;
            } else {
                $state = $tables->gotos[$state][array_flip($tables->nonterminals)[$symbol]];
            }
        }

        return $state;
    }

    /** Returns the explicit action of a state for a terminal, or its default. */
    private function action(ParseTables $tables, int $state, string $terminal): string
    {
        $action = $tables->actions[$state][$this->terminal($tables, $terminal)] ?? null;

        if ($action === null) {
            $rule = $tables->defaults[$state];

            if ($rule === null) {
                return 'error';
            }

            return 'reduce ' . $this->describeRule($tables, $rule);
        }

        return match (true) {
            $action instanceof ShiftAction => 'shift',
            $action instanceof ReduceAction => 'reduce ' . $this->describeRule($tables, $action->rule),
            $action instanceof ErrorAction => 'error',
        };
    }

    private function terminal(ParseTables $tables, string $name): int
    {
        $terminal = array_search($name, $tables->terminals, true);
        self::assertIsInt($terminal);

        return $terminal;
    }

    private function describeRule(ParseTables $tables, int $rule): string
    {
        $symbols = array_map(
            static fn (array $alternatives): string => implode('|', $alternatives),
            $tables->rules[$rule]->rightHandSide,
        );

        return rtrim($tables->nonterminals[$tables->rules[$rule]->leftHandSide] . ' ::= ' . implode(' ', $symbols));
    }
}
