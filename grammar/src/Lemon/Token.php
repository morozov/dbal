<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Grammar\Lemon;

/**
 * A token of a grammar file.
 */
final readonly class Token
{
    public function __construct(public TokenType $type, public string $text, public int $line)
    {
    }
}
