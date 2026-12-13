<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/**
 * A table that a CREATE TABLE statement defines.
 *
 * @internal
 */
final readonly class TableDefinition
{
    /**
     * @param list<string>                         $columnNames
     * @param array<string, TableColumnDefinition> $columns
     * @param list<ForeignKeyConstraintDefinition> $foreignKeyConstraints
     * @param list<UniqueConstraintDefinition>     $uniqueConstraints
     */
    public function __construct(
        private ?string $comment,
        private bool $isWithoutRowId,
        private array $columnNames,
        private array $columns,
        private array $foreignKeyConstraints,
        private array $uniqueConstraints,
    ) {
    }

    /** Returns the comment of the table, or null if it has none. */
    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function isWithoutRowId(): bool
    {
        return $this->isWithoutRowId;
    }

    /**
     * Returns the unquoted names of the columns in order of declaration.
     *
     * @return list<string>
     */
    public function getColumnNames(): array
    {
        return $this->columnNames;
    }

    /** Returns the definition of the column with the given unquoted name, which must be a column of the table. */
    public function getColumn(string $name): TableColumnDefinition
    {
        return $this->columns[$name];
    }

    /**
     * Returns the foreign key constraints in order of appearance in the DDL.
     *
     * @return list<ForeignKeyConstraintDefinition>
     */
    public function getForeignKeyConstraints(): array
    {
        return $this->foreignKeyConstraints;
    }

    /**
     * Returns the unique constraints SQLite creates an index for, in the order it creates them.
     *
     * @return list<UniqueConstraintDefinition>
     */
    public function getUniqueConstraints(): array
    {
        return $this->uniqueConstraints;
    }
}
