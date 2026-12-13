<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/**
 * A unique constraint of a CREATE TABLE statement that SQLite creates an index for.
 *
 * @internal
 */
final readonly class UniqueConstraintDefinition
{
    /**
     * @param ?non-empty-string                          $name
     * @param non-empty-list<ConstraintColumnDefinition> $columns
     */
    public function __construct(private ?string $name, private array $columns)
    {
    }

    /**
     * Returns the unquoted name of the constraint, or null if it's unnamed.
     *
     * @return ?non-empty-string
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Returns the columns of the constraint.
     *
     * @return non-empty-list<ConstraintColumnDefinition>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }
}
