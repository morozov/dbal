<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lalr;

/**
 * A rule with a position in its right-hand side, the dot.
 */
final class Item
{
    /** @var array<int, true> */
    public array $lookaheads = [];

    /**
     * The items the lookaheads of this item propagate to.
     *
     * @var list<Item>
     */
    public array $propagatesTo = [];

    public function __construct(public readonly int $rule, public readonly int $dot)
    {
    }
}
