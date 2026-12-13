<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/**
 * A column's declared type, as SQLite stores it.
 *
 * @internal
 */
final readonly class TypeName
{
    /** @param list<string> $arguments */
    public function __construct(private string $name, private array $arguments)
    {
    }

    /** Returns the type name, with its words joined by single spaces. */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the source text of the signed numbers in parentheses after the name, without the spaces and comments
     * between a sign and its number.
     *
     * @return list<string>
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }
}
