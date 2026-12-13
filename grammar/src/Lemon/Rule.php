<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

/**
 * A grammar rule without its action.
 */
final readonly class Rule
{
    /**
     * @param list<non-empty-list<string>> $rightHandSide Each element lists the names of one right-hand side symbol.
     *                                                    An element with several names is a multi-terminal.
     * @param ?string                      $precedence    The terminal named by the rule's [X] precedence mark.
     */
    public function __construct(
        public string $leftHandSide,
        public array $rightHandSide,
        public ?string $precedence,
    ) {
    }
}
