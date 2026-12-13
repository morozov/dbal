<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar;

/**
 * A block of conditional directives that encloses a line of a source file.
 */
final readonly class ConditionalBlock
{
    public function __construct(public bool $isEnclosingBlockIncluded, public bool $conditionHolds)
    {
    }
}
