<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

/**
 * The LALR(1) tables Lemon builds for a grammar.
 *
 * Terminal 0 is the end of input. A parser looks up a lookahead in the explicit actions of a state first. If none
 * matches, it tries the fallback of the lookahead, then the wildcard, then the default of the state.
 */
final readonly class ParseTables
{
    /**
     * @param list<string>             $terminals    Terminal names by number.
     * @param list<string>             $nonterminals Nonterminal names by number.
     * @param list<ParseRule>          $rules        By number, in the order of the grammar.
     * @param list<array<int, Action>> $actions      The explicit actions of each state, keyed by terminal.
     * @param list<?int>               $defaults     The rule each state reduces by default, if any.
     * @param list<array<int, int>>    $gotos        The state each state goes to after a reduction, keyed by
     *                                               nonterminal.
     * @param array<int, int>          $fallbacks    The terminal each terminal falls back to.
     */
    public function __construct(
        public array $terminals,
        public array $nonterminals,
        public array $rules,
        public array $actions,
        public array $defaults,
        public array $gotos,
        public array $fallbacks,
        public ?int $wildcard,
    ) {
    }
}
