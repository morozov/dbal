<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

/**
 * The definition of a column of a table.
 *
 * @internal
 */
final readonly class TableColumnDefinition
{
    /** @param non-empty-string $collation */
    public function __construct(
        private ?TypeName $typeName,
        private string $collation,
        private ?string $defaultValue,
        private bool $isNotNull,
        private bool $isAutoincrement,
        private bool $isGenerated,
        private ?string $comment,
    ) {
    }

    /** Returns the declared type, or null if the column is declared without one. */
    public function getTypeName(): ?TypeName
    {
        return $this->typeName;
    }

    /**
     * Returns the unquoted name of the collation SQLite compares the column's values by.
     *
     * @return non-empty-string
     */
    public function getCollation(): string
    {
        return $this->collation;
    }

    /**
     * Returns the value SQLite assigns by default if it's NULL, a string or an identifier, otherwise the source text
     * of the default expression. Returns null if the column declares no default.
     */
    public function getDefaultValue(): ?string
    {
        return $this->defaultValue;
    }

    /** Returns whether SQLite rejects NULL in the column. */
    public function isNotNull(): bool
    {
        return $this->isNotNull;
    }

    public function isAutoincrement(): bool
    {
        return $this->isAutoincrement;
    }

    /** Returns whether the column is generated. */
    public function isGenerated(): bool
    {
        return $this->isGenerated;
    }

    /** Returns the comment of the column, or null if it has none. */
    public function getComment(): ?string
    {
        return $this->comment;
    }

    /** Returns the column with NOT NULL. */
    public function withNotNull(): self
    {
        return new self(
            $this->typeName,
            $this->collation,
            $this->defaultValue,
            true,
            $this->isAutoincrement,
            $this->isGenerated,
            $this->comment,
        );
    }

    /** Returns the column with AUTOINCREMENT. */
    public function withAutoincrement(): self
    {
        return new self(
            $this->typeName,
            $this->collation,
            $this->defaultValue,
            $this->isNotNull,
            true,
            $this->isGenerated,
            $this->comment,
        );
    }
}
