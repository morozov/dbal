<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

use Doctrine\DBAL\Grammar\GrammarException;
use Doctrine\DBAL\Grammar\Lemon\Associativity;
use Doctrine\DBAL\Grammar\Lemon\Grammar;

use function array_fill;
use function array_flip;
use function array_keys;
use function array_map;
use function array_pop;
use function count;
use function ctype_upper;
use function implode;
use function in_array;
use function sprintf;
use function usort;

/**
 * Builds the LALR(1) tables that Lemon builds for a grammar.
 */
final class TableBuilder
{
    /** @var list<string> */
    private array $terminals;

    /** @var array<string, int> */
    private array $terminalNumbers;

    /** @var list<string> */
    private array $nonterminals;

    /** @var array<string, int> */
    private array $nonterminalCodes;

    /** @var array<string, list<int>> */
    private array $tokenClasses;

    /**
     * The terminals of each multi-terminal, keyed by its symbol code.
     *
     * @var array<int, list<int>>
     */
    private array $multiTerminals;

    /** @var array<string, int> */
    private array $multiTerminalCodes;

    /** @var array<int, int> */
    private array $precedence;

    /** @var array<int, Associativity> */
    private array $associativity;

    /** @var list<int> */
    private array $ruleLeftHandSides;

    /** @var list<list<int>> */
    private array $ruleRightHandSides;

    /** @var list<?int> */
    private array $rulePrecedence;

    /** @var array<int, list<int>> */
    private array $rulesByLeftHandSide;

    /** @var array<int, bool> */
    private array $nullable;

    /** @var array<int, array<int, true>> */
    private array $first;

    /** @var array<string, int> */
    private array $statesByKernel;

    /**
     * The kernel items of each state, ordered by rule and dot.
     *
     * @var list<list<Item>>
     */
    private array $kernels;

    /**
     * The items of each state's closure, in the order they are added.
     *
     * @var list<list<Item>>
     */
    private array $items;

    /**
     * The items of each state's closure, keyed by rule and dot.
     *
     * @var list<array<string, Item>>
     */
    private array $itemsByKey;

    /** @var list<list<StateAction>> */
    private array $actions;

    public function build(Grammar $grammar): ParseTables
    {
        $this->readSymbols($grammar);
        $this->readRules($grammar);
        $this->findFirstSets();
        $this->rejectSelfDerivations();
        $this->findStates();
        $this->findFollowSets();
        $this->findActions();

        return $this->compressTables($grammar);
    }

    private function readSymbols(Grammar $grammar): void
    {
        $this->terminals       = ['$', ...$grammar->terminals];
        $this->terminalNumbers = array_flip($this->terminals);

        $this->tokenClasses = [];

        foreach ($grammar->tokenClasses as $name => $terminals) {
            $this->tokenClasses[$name] = array_map($this->terminalNumber(...), $terminals);
        }

        $this->precedence    = [];
        $this->associativity = [];

        foreach ($grammar->precedence as $level => $declaration) {
            foreach ($declaration->terminals as $name) {
                $terminal = $this->terminalNumber($name);

                if (isset($this->precedence[$terminal])) {
                    throw new GrammarException(sprintf('Terminal "%s" has more than one precedence.', $name));
                }

                $this->precedence[$terminal]    = $level;
                $this->associativity[$terminal] = $declaration->associativity;
            }
        }

        $this->nonterminals     = [];
        $this->nonterminalCodes = [];

        foreach ($grammar->rules as $rule) {
            if (isset($this->nonterminalCodes[$rule->leftHandSide])) {
                continue;
            }

            $this->nonterminalCodes[$rule->leftHandSide] = count($this->terminals) + count($this->nonterminals);
            $this->nonterminals[]                        = $rule->leftHandSide;
        }

        $this->multiTerminals     = [];
        $this->multiTerminalCodes = [];
    }

    private function readRules(Grammar $grammar): void
    {
        $this->ruleLeftHandSides   = [];
        $this->ruleRightHandSides  = [];
        $this->rulePrecedence      = [];
        $this->rulesByLeftHandSide = [];

        foreach ($grammar->rules as $number => $rule) {
            $leftHandSide  = $this->nonterminalCodes[$rule->leftHandSide];
            $rightHandSide = array_map($this->symbolCode(...), $rule->rightHandSide);

            $this->ruleLeftHandSides[]                  = $leftHandSide;
            $this->ruleRightHandSides[]                 = $rightHandSide;
            $this->rulePrecedence[]                     = $this->findRulePrecedence($rule->precedence, $rightHandSide);
            $this->rulesByLeftHandSide[$leftHandSide][] = $number;
        }

        $start = $this->ruleLeftHandSides[0];

        foreach ($this->ruleRightHandSides as $rightHandSide) {
            if (in_array($start, $rightHandSide, true)) {
                throw new GrammarException(sprintf(
                    'The start symbol "%s" occurs on the right-hand side of a rule.',
                    $this->symbolName($start),
                ));
            }
        }
    }

    private function terminalNumber(string $name): int
    {
        if (! isset($this->terminalNumbers[$name])) {
            throw new GrammarException(sprintf('Unknown terminal "%s".', $name));
        }

        return $this->terminalNumbers[$name];
    }

    /** @param non-empty-list<string> $alternatives */
    private function symbolCode(array $alternatives): int
    {
        if (count($alternatives) > 1) {
            return $this->multiTerminalCode(array_map($this->terminalNumber(...), $alternatives));
        }

        $name = $alternatives[0];

        if (isset($this->tokenClasses[$name])) {
            return $this->multiTerminalCode($this->tokenClasses[$name]);
        }

        if (ctype_upper($name[0])) {
            return $this->terminalNumber($name);
        }

        if (! isset($this->nonterminalCodes[$name])) {
            throw new GrammarException(sprintf('Nonterminal "%s" has no rules.', $name));
        }

        return $this->nonterminalCodes[$name];
    }

    /**
     * Returns the symbol code of a multi-terminal. Two multi-terminals with the same terminals in the same order have
     * the same code.
     *
     * @param list<int> $terminals
     */
    private function multiTerminalCode(array $terminals): int
    {
        $key = implode(',', $terminals);

        if (! isset($this->multiTerminalCodes[$key])) {
            $code = count($this->terminals) + count($this->nonterminals) + count($this->multiTerminals);

            $this->multiTerminalCodes[$key] = $code;
            $this->multiTerminals[$code]    = $terminals;
        }

        return $this->multiTerminalCodes[$key];
    }

    /**
     * Returns the terminal whose precedence a rule takes: the one that its precedence mark names, else the first
     * terminal of its right-hand side that has a precedence.
     *
     * @param list<int> $rightHandSide
     */
    private function findRulePrecedence(?string $explicit, array $rightHandSide): ?int
    {
        if ($explicit !== null) {
            return $this->terminalNumber($explicit);
        }

        foreach ($rightHandSide as $symbol) {
            foreach ($this->terminalsOf($symbol) as $terminal) {
                if (isset($this->precedence[$terminal])) {
                    return $terminal;
                }
            }
        }

        return null;
    }

    private function findFirstSets(): void
    {
        $this->nullable = array_fill(count($this->terminals), count($this->nonterminals), false);
        $this->first    = array_fill(count($this->terminals), count($this->nonterminals), []);

        do {
            $progress = false;

            foreach ($this->ruleLeftHandSides as $rule => $leftHandSide) {
                if ($this->nullable[$leftHandSide]) {
                    continue;
                }

                foreach ($this->ruleRightHandSides[$rule] as $symbol) {
                    if (! $this->isNonterminal($symbol) || ! $this->nullable[$symbol]) {
                        continue 2;
                    }
                }

                $this->nullable[$leftHandSide] = true;
                $progress                      = true;
            }
        } while ($progress);

        do {
            $progress = false;

            foreach ($this->ruleLeftHandSides as $rule => $leftHandSide) {
                foreach ($this->ruleRightHandSides[$rule] as $symbol) {
                    if (! $this->isNonterminal($symbol)) {
                        $progress = $this->addTerminals($this->first[$leftHandSide], $this->terminalsOf($symbol))
                            || $progress;

                        break;
                    }

                    if ($symbol !== $leftHandSide) {
                        $progress = $this->addTerminals($this->first[$leftHandSide], array_keys($this->first[$symbol]))
                            || $progress;
                    }

                    if (! $this->nullable[$symbol]) {
                        break;
                    }
                }
            }
        } while ($progress);
    }

    /**
     * Rejects a grammar in which a nonterminal derives itself alone. The parser engine relies on their absence to
     * perform a number of reductions linear in the number of tokens.
     *
     * @throws GrammarException
     */
    private function rejectSelfDerivations(): void
    {
        // The nonterminals that each nonterminal derives in one step, with the rest of the rule deriving nothing
        $derived = [];

        foreach ($this->ruleLeftHandSides as $rule => $leftHandSide) {
            foreach ($this->ruleRightHandSides[$rule] as $position => $symbol) {
                if (! $this->isNonterminal($symbol)) {
                    continue;
                }

                foreach ($this->ruleRightHandSides[$rule] as $otherPosition => $other) {
                    if ($otherPosition !== $position && (! $this->isNonterminal($other) || ! $this->nullable[$other])) {
                        continue 2;
                    }
                }

                $derived[$leftHandSide][$symbol] = true;
            }
        }

        foreach (array_keys($derived) as $nonterminal) {
            $visited = [];
            $pending = array_keys($derived[$nonterminal]);

            while ($pending !== []) {
                $symbol = array_pop($pending);

                if ($symbol === $nonterminal) {
                    throw new GrammarException(sprintf(
                        'Nonterminal "%s" derives itself.',
                        $this->symbolName($nonterminal),
                    ));
                }

                if (isset($visited[$symbol])) {
                    continue;
                }

                $visited[$symbol] = true;

                foreach (array_keys($derived[$symbol] ?? []) as $next) {
                    $pending[] = $next;
                }
            }
        }
    }

    private function findStates(): void
    {
        $this->statesByKernel = [];
        $this->kernels        = [];
        $this->items          = [];
        $this->itemsByKey     = [];
        $this->actions        = [];

        $kernel = [];

        foreach ($this->rulesByLeftHandSide[$this->ruleLeftHandSides[0]] as $rule) {
            $kernel[] = new Item($rule, 0);
        }

        $start = $this->findState($kernel);

        foreach ($kernel as $item) {
            $this->addItem($start, $item->rule, $item->dot)->lookaheads[0] = true;
        }

        for ($state = 0; $state < count($this->items); $state++) {
            $this->buildShifts($state);
        }
    }

    /**
     * Returns the state with a kernel, which it adds if no state has the kernel.
     *
     * @param list<Item> $kernel The rules and dots of the kernel items.
     */
    private function findState(array $kernel): int
    {
        usort(
            $kernel,
            static fn (Item $item, Item $other): int => [$item->rule, $item->dot] <=> [$other->rule, $other->dot],
        );

        $key = implode(';', array_map(static fn (Item $item): string => $item->rule . ':' . $item->dot, $kernel));

        if (isset($this->statesByKernel[$key])) {
            return $this->statesByKernel[$key];
        }

        $state = count($this->kernels);

        $this->statesByKernel[$key] = $state;
        $this->items[]              = [];
        $this->itemsByKey[]         = [];
        $this->actions[]            = [];
        $this->kernels[]            = array_map(
            fn (Item $item): Item => $this->addItem($state, $item->rule, $item->dot),
            $kernel,
        );

        $this->computeClosure($state);

        return $state;
    }

    private function addItem(int $state, int $rule, int $dot): Item
    {
        $key = $rule . ':' . $dot;

        if (! isset($this->itemsByKey[$state][$key])) {
            $item = new Item($rule, $dot);

            $this->itemsByKey[$state][$key] = $item;
            $this->items[$state][]          = $item;
        }

        return $this->itemsByKey[$state][$key];
    }

    private function computeClosure(int $state): void
    {
        for ($index = 0; $index < count($this->items[$state]); $index++) {
            $item          = $this->items[$state][$index];
            $rightHandSide = $this->ruleRightHandSides[$item->rule];

            if ($item->dot >= count($rightHandSide) || ! $this->isNonterminal($rightHandSide[$item->dot])) {
                continue;
            }

            foreach ($this->rulesByLeftHandSide[$rightHandSide[$item->dot]] as $closureRule) {
                $closureItem = $this->addItem($state, $closureRule, 0);
                $propagates  = true;

                for ($position = $item->dot + 1; $position < count($rightHandSide); $position++) {
                    $symbol = $rightHandSide[$position];

                    if (! $this->isNonterminal($symbol)) {
                        $this->addTerminals($closureItem->lookaheads, $this->terminalsOf($symbol));
                        $propagates = false;

                        break;
                    }

                    $this->addTerminals($closureItem->lookaheads, array_keys($this->first[$symbol]));

                    if (! $this->nullable[$symbol]) {
                        $propagates = false;

                        break;
                    }
                }

                if (! $propagates) {
                    continue;
                }

                $item->propagatesTo[] = $closureItem;
            }
        }
    }

    /**
     * Adds the shifts of a state and the states they go to. Links each item of the state to the item that its
     * lookaheads propagate to.
     */
    private function buildShifts(int $state): void
    {
        $groups = [];

        foreach ($this->items[$state] as $item) {
            if ($item->dot >= count($this->ruleRightHandSides[$item->rule])) {
                continue;
            }

            $groups[$this->ruleRightHandSides[$item->rule][$item->dot]][] = $item;
        }

        foreach ($groups as $symbol => $items) {
            $kernel = [];

            foreach ($items as $item) {
                $kernel[] = new Item($item->rule, $item->dot + 1);
            }

            $successor = $this->findState($kernel);

            foreach ($items as $item) {
                $item->propagatesTo[] = $this->addItem($successor, $item->rule, $item->dot + 1);
            }

            if ($this->isNonterminal($symbol)) {
                $this->actions[$state][] = new StateAction($symbol, StateActionType::SHIFT, $successor);

                continue;
            }

            foreach ($this->terminalsOf($symbol) as $terminal) {
                $this->actions[$state][] = new StateAction($terminal, StateActionType::SHIFT, $successor);
            }
        }
    }

    private function findFollowSets(): void
    {
        do {
            $progress = false;

            foreach ($this->items as $items) {
                foreach ($items as $item) {
                    foreach ($item->propagatesTo as $target) {
                        $progress = $this->addTerminals($target->lookaheads, array_keys($item->lookaheads))
                            || $progress;
                    }
                }
            }
        } while ($progress);
    }

    /** Adds the reductions of each state, and resolves the conflicts between the actions of each state. */
    private function findActions(): void
    {
        foreach ($this->items as $state => $items) {
            foreach ($items as $item) {
                if ($item->dot !== count($this->ruleRightHandSides[$item->rule])) {
                    continue;
                }

                foreach (array_keys($item->lookaheads) as $terminal) {
                    $this->actions[$state][] = new StateAction($terminal, StateActionType::REDUCE, $item->rule);
                }
            }
        }

        $conflicts = [];

        foreach ($this->actions as $state => $actions) {
            usort($actions, self::compareActions(...));

            $count = count($actions);

            for ($earlier = 0; $earlier < $count - 1; $earlier++) {
                $symbol = $actions[$earlier]->symbol;

                for ($later = $earlier + 1; $later < $count && $actions[$later]->symbol === $symbol; $later++) {
                    if (! $this->resolveConflict($actions[$earlier], $actions[$later])) {
                        continue;
                    }

                    $conflicts[] = $this->describeConflict($state, $actions[$earlier], $actions[$later]);
                }
            }

            $this->actions[$state] = $actions;
        }

        if (count($conflicts) > 0) {
            throw new GrammarException(implode("\n", $conflicts));
        }

        $reduced = [];

        foreach ($this->actions as $actions) {
            foreach ($actions as $action) {
                if ($action->type !== StateActionType::REDUCE) {
                    continue;
                }

                $reduced[$action->target] = true;
            }
        }

        foreach (array_keys($this->ruleLeftHandSides) as $rule) {
            if (isset($reduced[$rule])) {
                continue;
            }

            throw new GrammarException(sprintf('Rule "%s" can not be reduced.', $this->describeRule($rule)));
        }
    }

    /**
     * Resolves a conflict between two actions on the same symbol by the precedence and associativity of the terminal
     * and of the rules.
     *
     * @return bool Whether the conflict is unresolved.
     */
    private function resolveConflict(StateAction $earlier, StateAction $later): bool
    {
        if ($earlier->type === StateActionType::SHIFT && $later->type === StateActionType::SHIFT) {
            $later->type = StateActionType::SHIFT_SHIFT_CONFLICT;

            return true;
        }

        if ($earlier->type === StateActionType::SHIFT && $later->type === StateActionType::REDUCE) {
            $shiftPrecedence  = $this->precedence[$earlier->symbol] ?? null;
            $reducePrecedence = $this->rulePrecedenceLevel($later->target);

            if ($shiftPrecedence === null || $reducePrecedence === null) {
                $later->type = StateActionType::SHIFT_REDUCE_CONFLICT;

                return true;
            }

            if ($shiftPrecedence > $reducePrecedence) {
                $later->type = StateActionType::REDUCE_DISCARDED;
            } elseif ($shiftPrecedence < $reducePrecedence) {
                $earlier->type = StateActionType::SHIFT_DISCARDED;
            } elseif ($this->associativity[$earlier->symbol] === Associativity::RIGHT) {
                $later->type = StateActionType::REDUCE_DISCARDED;
            } elseif ($this->associativity[$earlier->symbol] === Associativity::LEFT) {
                $earlier->type = StateActionType::SHIFT_DISCARDED;
            } else {
                $earlier->type = StateActionType::ERROR;
            }

            return false;
        }

        if ($earlier->type === StateActionType::REDUCE && $later->type === StateActionType::REDUCE) {
            $earlierPrecedence = $this->rulePrecedenceLevel($earlier->target);
            $laterPrecedence   = $this->rulePrecedenceLevel($later->target);

            if ($earlierPrecedence === null || $laterPrecedence === null || $earlierPrecedence === $laterPrecedence) {
                $later->type = StateActionType::REDUCE_REDUCE_CONFLICT;

                return true;
            }

            if ($earlierPrecedence > $laterPrecedence) {
                $later->type = StateActionType::REDUCE_DISCARDED;
            } else {
                $earlier->type = StateActionType::REDUCE_DISCARDED;
            }
        }

        return false;
    }

    private function rulePrecedenceLevel(int $rule): ?int
    {
        $terminal = $this->rulePrecedence[$rule];

        if ($terminal === null) {
            return null;
        }

        return $this->precedence[$terminal] ?? null;
    }

    /** Returns the tables, with the default reduction of each state. */
    private function compressTables(Grammar $grammar): ParseTables
    {
        $wildcard = null;

        if ($grammar->wildcard !== null) {
            $wildcard = $this->terminalNumber($grammar->wildcard);
        }

        $terminalCount = count($this->terminals);
        $actions       = [];
        $defaults      = [];
        $gotos         = [];

        foreach ($this->actions as $stateActions) {
            $default              = $this->findDefaultReduction($stateActions, $wildcard);
            $reducesByDefaultOnly = $default !== null;

            if ($default !== null) {
                usort($stateActions, self::compareActions(...));
            }

            foreach ($stateActions as $action) {
                if (
                    $action->type === StateActionType::SHIFT
                    || ($action->type === StateActionType::REDUCE && $action->target !== $default)
                ) {
                    $reducesByDefaultOnly = false;

                    break;
                }
            }

            $entries    = [];
            $stateGotos = [];

            foreach ($stateActions as $action) {
                if ($action->symbol >= $terminalCount) {
                    if ($action->type === StateActionType::SHIFT) {
                        $stateGotos[$action->symbol - $terminalCount] = $action->target;
                    }

                    continue;
                }

                // Lemon's tables hold no explicit action for a state that only reduces by its default
                if ($reducesByDefaultOnly) {
                    continue;
                }

                $tableAction = $this->tableAction($action, $default);

                if ($tableAction === null) {
                    continue;
                }

                $entries[$action->symbol] = $tableAction;
            }

            $actions[]  = $entries;
            $gotos[]    = $stateGotos;
            $defaults[] = $default;
        }

        $fallbacks = [];

        foreach ($grammar->fallbacks as $target => $terminals) {
            foreach ($terminals as $terminal) {
                $fallbacks[$this->terminalNumber($terminal)] = $this->terminalNumber($target);
            }
        }

        $rules = [];

        foreach ($grammar->rules as $number => $rule) {
            $rules[] = new ParseRule($this->ruleLeftHandSides[$number] - $terminalCount, $rule->rightHandSide);
        }

        return new ParseTables(
            $this->terminals,
            $this->nonterminals,
            $rules,
            $actions,
            $defaults,
            $gotos,
            $fallbacks,
            $wildcard,
        );
    }

    /**
     * Returns the table entry of an action on a terminal, or null if the action lost a conflict or the default replaces
     * it.
     */
    private function tableAction(StateAction $action, ?int $default): ?Action
    {
        if ($action->type === StateActionType::SHIFT) {
            return new ShiftAction($action->target);
        }

        if ($action->type === StateActionType::REDUCE && $action->target !== $default) {
            return new ReduceAction($action->target);
        }

        if ($action->type === StateActionType::ERROR) {
            return new ErrorAction();
        }

        return null;
    }

    /**
     * Orders actions by symbol, then by type, then by the rule of a reduction. Of two table entries for one terminal,
     * the later one wins.
     */
    private static function compareActions(StateAction $action, StateAction $other): int
    {
        if (
            $action->symbol !== $other->symbol
            || $action->type !== $other->type
            || $action->type !== StateActionType::REDUCE
        ) {
            return [$action->symbol, $action->type->value] <=> [$other->symbol, $other->type->value];
        }

        return $action->target <=> $other->target;
    }

    /** @param list<StateAction> $actions */
    private function findDefaultReduction(array $actions, ?int $wildcard): ?int
    {
        $best      = null;
        $bestCount = 0;

        foreach ($actions as $position => $action) {
            if ($action->type === StateActionType::SHIFT && $action->symbol === $wildcard) {
                return null;
            }

            $rule = $action->target;

            if (
                $action->type !== StateActionType::REDUCE
                || $this->ruleLeftHandSides[$rule] === $this->ruleLeftHandSides[0]
                || $rule === $best
            ) {
                continue;
            }

            $count = 0;

            for ($other = $position; $other < count($actions); $other++) {
                if ($actions[$other]->type !== StateActionType::REDUCE || $actions[$other]->target !== $rule) {
                    continue;
                }

                $count++;
            }

            if ($count <= $bestCount) {
                continue;
            }

            $best      = $rule;
            $bestCount = $count;
        }

        return $best;
    }

    private function isNonterminal(int $symbol): bool
    {
        return $symbol >= count($this->terminals) && ! isset($this->multiTerminals[$symbol]);
    }

    /** @return list<int> */
    private function terminalsOf(int $symbol): array
    {
        if ($this->isNonterminal($symbol)) {
            return [];
        }

        return $this->multiTerminals[$symbol] ?? [$symbol];
    }

    /**
     * @param array<int, true> $set
     * @param list<int>        $terminals
     *
     * @return bool Whether the set has changed.
     */
    private function addTerminals(array &$set, array $terminals): bool
    {
        $count = count($set);

        foreach ($terminals as $terminal) {
            $set[$terminal] = true;
        }

        return count($set) !== $count;
    }

    private function symbolName(int $symbol): string
    {
        if ($symbol < count($this->terminals)) {
            return $this->terminals[$symbol];
        }

        if (isset($this->multiTerminals[$symbol])) {
            return implode('|', array_map(
                fn (int $terminal): string => $this->terminals[$terminal],
                $this->multiTerminals[$symbol],
            ));
        }

        return $this->nonterminals[$symbol - count($this->terminals)];
    }

    private function describeRule(int $rule): string
    {
        $rightHandSide = array_map($this->symbolName(...), $this->ruleRightHandSides[$rule]);

        return $this->symbolName($this->ruleLeftHandSides[$rule]) . ' ::= ' . implode(' ', $rightHandSide) . '.';
    }

    private function describeConflict(int $state, StateAction $earlier, StateAction $later): string
    {
        $kernel = array_map(
            fn (Item $item): string => $this->describeRule($item->rule) . ' (dot ' . $item->dot . ')',
            $this->kernels[$state],
        );

        $describe = fn (StateAction $action): string => match ($action->type) {
            StateActionType::SHIFT, StateActionType::SHIFT_SHIFT_CONFLICT => 'shift',
            default => 'reduce by ' . $this->describeRule($action->target),
        };

        return sprintf(
            'Unresolved conflict in state %d [%s] on %s between %s and %s.',
            $state,
            implode(', ', $kernel),
            $this->symbolName($earlier->symbol),
            $describe($earlier),
            $describe($later),
        );
    }
}
