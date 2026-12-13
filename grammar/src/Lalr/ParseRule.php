<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

final readonly class ParseRule
{
    /**
     * @param int                          $leftHandSide  The number of the nonterminal that the rule derives.
     * @param list<non-empty-list<string>> $rightHandSide The symbols of the rule. A symbol lists the alternatives of a
     *                                                    multi-terminal or of a token class.
     */
    public function __construct(public int $leftHandSide, public array $rightHandSide)
    {
    }
}
