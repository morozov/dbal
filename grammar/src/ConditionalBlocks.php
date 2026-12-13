<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar;

use function array_pop;
use function count;

/**
 * The nested blocks of conditional directives at a line of a source file, and whether they include the line.
 */
final class ConditionalBlocks
{
    /** @var list<ConditionalBlock> */
    private array $blocks = [];

    private bool $isIncluded = true;

    /** Opens a block whose first branch has a condition. */
    public function open(bool $conditionHolds): void
    {
        $this->blocks[]   = new ConditionalBlock($this->isIncluded, $conditionHolds);
        $this->isIncluded = $this->isIncluded && $conditionHolds;
    }

    /** Switches the innermost block to its else branch. Returns false if no block is open. */
    public function switchToElse(): bool
    {
        $block = $this->blocks[count($this->blocks) - 1] ?? null;

        if ($block === null) {
            return false;
        }

        $this->isIncluded = $block->isEnclosingBlockIncluded && ! $block->conditionHolds;

        return true;
    }

    /** Closes the innermost block. Returns false if no block is open. */
    public function close(): bool
    {
        $block = array_pop($this->blocks);

        if ($block === null) {
            return false;
        }

        $this->isIncluded = $block->isEnclosingBlockIncluded;

        return true;
    }

    public function isIncluded(): bool
    {
        return $this->isIncluded;
    }

    public function isOpen(): bool
    {
        return count($this->blocks) > 0;
    }
}
