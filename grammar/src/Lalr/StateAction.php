<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

/**
 * An action of a state while the tables are built.
 */
final class StateAction
{
    /**
     * @param int $symbol The symbol code of the lookahead or of the nonterminal.
     * @param int $target The state to shift to, or the rule to reduce by.
     */
    public function __construct(public readonly int $symbol, public StateActionType $type, public readonly int $target)
    {
    }
}
