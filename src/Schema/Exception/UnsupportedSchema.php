<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Schema\Exception;

use Doctrine\DBAL\Schema\SchemaException;
use RuntimeException;

use function sprintf;

final class UnsupportedSchema extends RuntimeException implements SchemaException
{
    public static function sqliteVirtualTable(string $tableName): self
    {
        return new self(sprintf('Unable to introspect table "%s" because it is a virtual table.', $tableName));
    }

    public static function sqliteEmptyName(string $tableName): self
    {
        return new self(sprintf(
            'Unable to introspect table "%s" because its definition contains an empty name.',
            $tableName,
        ));
    }

    public static function sqliteGeneratedColumn(string $tableName, string $columnName): self
    {
        return new self(sprintf(
            'Unable to introspect table "%s" because its column "%s" is generated.',
            $tableName,
            $columnName,
        ));
    }

    public static function sqliteMissingForeignKeyConstraintReferencedColumns(
        ?string $constraintName,
        string $referencingTableName,
        string $referencedTableName,
    ): self {
        if ($constraintName !== null) {
            $constraintReference = sprintf('"%s"', $constraintName);
        } else {
            $constraintReference = self::UNNAMED;
        }

        return new self(sprintf(
            'Unable to introspect foreign key constraint %s on table "%s" because the referenced column names'
                . ' are omitted, and the referenced table "%s" does not have a primary key with as many columns as the'
                . ' foreign key.',
            $constraintReference,
            $referencingTableName,
            $referencedTableName,
        ));
    }
}
