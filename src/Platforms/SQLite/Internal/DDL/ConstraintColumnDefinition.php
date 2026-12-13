<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/**
 * A column of a constraint: the column it names, and the collation it compares the column's values by.
 *
 * @internal
 */
final readonly class ConstraintColumnDefinition
{
    /** @param non-empty-string $collation */
    public function __construct(private string $name, private string $collation)
    {
    }

    /** Returns the unquoted name of the column that the constraint names. */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the collation the constraint compares the column's values by.
     *
     * @return non-empty-string
     */
    public function getCollation(): string
    {
        return $this->collation;
    }
}
