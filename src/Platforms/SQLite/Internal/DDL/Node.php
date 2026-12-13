<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/**
 * The reduction of a grammar rule.
 *
 * @internal
 */
final readonly class Node
{
    /**
     * @param ?Token $firstToken The first token the rule spans, or null if it spans none.
     * @param ?Token $lastToken  The last token the rule spans, or null if it spans none.
     */
    public function __construct(
        public Rule $rule,
        public ?Token $firstToken,
        public ?Token $lastToken,
    ) {
    }
}
