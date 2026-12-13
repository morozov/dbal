<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

/**
 * Terminals that share a precedence and an associativity.
 */
final readonly class PrecedenceLevel
{
    /** @param non-empty-list<string> $terminals */
    public function __construct(
        public Associativity $associativity,
        public array $terminals,
    ) {
    }
}
