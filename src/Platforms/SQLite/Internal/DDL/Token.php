<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/** @internal */
final readonly class Token
{
    /** @param int $offset The byte offset of the token in the statement. */
    public function __construct(public TokenType $type, public string $text, public int $offset)
    {
    }
}
