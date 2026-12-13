<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

/**
 * The declarations of a Lemon grammar that define the language it accepts.
 */
final readonly class Grammar
{
    /**
     * @param list<string>                $terminals    In order of first appearance.
     * @param list<Rule>                  $rules        In order of appearance. The first rule's left-hand side is
     *                                                  the start symbol.
     * @param array<string, list<string>> $fallbacks    The terminals of each %fallback directive, keyed by the
     *                                                  terminal they fall back to.
     * @param array<string, list<string>> $tokenClasses The terminals of each %token_class, keyed by its name.
     * @param list<PrecedenceLevel>       $precedence   From the loosest to the tightest.
     */
    public function __construct(
        public array $terminals,
        public array $rules,
        public array $fallbacks,
        public ?string $wildcard,
        public array $tokenClasses,
        public array $precedence,
        public string $tokenPrefix,
    ) {
    }
}
