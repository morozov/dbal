<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;

/**
 * A foreign key constraint of a CREATE TABLE statement.
 *
 * @internal
 */
final readonly class ForeignKeyConstraintDefinition
{
    /**
     * @param ?non-empty-string      $name
     * @param non-empty-list<string> $referencingColumnNames
     * @param list<string>           $referencedColumnNames
     */
    public function __construct(
        private ?string $name,
        private array $referencingColumnNames,
        private string $referencedTableName,
        private array $referencedColumnNames,
        private ReferentialAction $onUpdateAction,
        private ReferentialAction $onDeleteAction,
        private bool $isDeferrable,
        private bool $isDeferred,
    ) {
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
     * Returns the unquoted names of the referencing columns, as the table declares them.
     *
     * @return non-empty-list<string>
     */
    public function getReferencingColumnNames(): array
    {
        return $this->referencingColumnNames;
    }

    /** Returns the unquoted name of the referenced table. */
    public function getReferencedTableName(): string
    {
        return $this->referencedTableName;
    }

    /**
     * Returns the unquoted names of the referenced columns, or an empty list if the constraint references the primary
     * key of the referenced table without naming its columns.
     *
     * @return list<string>
     */
    public function getReferencedColumnNames(): array
    {
        return $this->referencedColumnNames;
    }

    public function getOnUpdateAction(): ReferentialAction
    {
        return $this->onUpdateAction;
    }

    public function getOnDeleteAction(): ReferentialAction
    {
        return $this->onDeleteAction;
    }

    public function isDeferrable(): bool
    {
        return $this->isDeferrable;
    }

    public function isDeferred(): bool
    {
        return $this->isDeferred;
    }

    /** Returns the constraint with the given deferral. */
    public function withDeferral(bool $isDeferrable, bool $isDeferred): self
    {
        return new self(
            $this->name,
            $this->referencingColumnNames,
            $this->referencedTableName,
            $this->referencedColumnNames,
            $this->onUpdateAction,
            $this->onDeleteAction,
            $isDeferrable,
            $isDeferred,
        );
    }
}
