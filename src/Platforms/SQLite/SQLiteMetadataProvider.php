<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ForeignKeyConstraintDefinition;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Parser;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TableColumnDefinition;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TableDefinition;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Exception\UnsupportedName;
use Doctrine\DBAL\Schema\Exception\UnsupportedSchema;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\MatchType;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Metadata\ForeignKeyConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\IndexColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\MetadataProvider;
use Doctrine\DBAL\Schema\Metadata\PrimaryKeyConstraintColumnRow;
use Doctrine\DBAL\Schema\Metadata\TableColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\TableMetadataRow;
use Doctrine\DBAL\Schema\Metadata\UniqueConstraintColumnMetadataRow;
use Doctrine\DBAL\Schema\Metadata\ViewMetadataRow;
use Doctrine\DBAL\Schema\ObjectOrigin;
use Doctrine\DBAL\Types\Exception\TypesException;
use Doctrine\DBAL\Types\Types;

use function assert;
use function count;
use function implode;
use function sprintf;
use function str_contains;
use function str_replace;
use function strtolower;

final readonly class SQLiteMetadataProvider implements MetadataProvider
{
    private Parser $parser;

    /** @internal This class can be instantiated only by a database platform. */
    public function __construct(private Connection $connection, private SQLitePlatform $platform)
    {
        $this->parser = new Parser();
    }

    /** {@inheritDoc} */
    public function getAllDatabaseNames(): iterable
    {
        throw NotSupported::new(__METHOD__);
    }

    /** {@inheritDoc} */
    public function getAllSchemaNames(): iterable
    {
        throw NotSupported::new(__METHOD__);
    }

    /** {@inheritDoc} */
    public function getAllTableNames(): iterable
    {
        foreach ($this->getTableNames(null) as $tableName) {
            yield new TableMetadataRow(null, $tableName, []);
        }
    }

    /**
     * Returns the names of the tables in order of name, or only the given name if a table has it.
     *
     * @return iterable<non-empty-string>
     *
     * @throws Exception
     */
    private function getTableNames(?string $tableName): iterable
    {
        $params = [];

        $sql = sprintf(
            <<<'SQL'
            SELECT t.name
            FROM sqlite_master t
            WHERE %s
            ORDER BY t.name
            SQL,
            $this->buildTableQueryPredicate($tableName, $params),
        );

        yield from $this->connection->iterateColumn($sql, $params);
    }

    /** {@inheritDoc} */
    public function getTableColumnsForAllTables(): iterable
    {
        return $this->getTableColumns(null);
    }

    /** {@inheritDoc} */
    public function getTableColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getTableColumns($tableName);
    }

    /**
     * @link https://www.sqlite.org/pragma.html#pragma_table_info
     *
     * @return iterable<TableColumnMetadataRow>
     *
     * @throws Exception
     */
    private function getTableColumns(?string $tableName): iterable
    {
        foreach ($this->getTableNames($tableName) as $name) {
            $definition = $this->getTableDefinition($name);

            foreach ($definition->getColumnNames() as $columnName) {
                yield new TableColumnMetadataRow(
                    null,
                    $name,
                    $this->createColumn(
                        $this->name($name, $columnName),
                        $definition->getColumn($columnName),
                    ),
                );
            }
        }
    }

    /**
     * @param non-empty-string $name
     *
     * @throws TypesException
     */
    private function createColumn(string $name, TableColumnDefinition $definition): Column
    {
        $editor = Column::editor()
            ->setQuotedName($name);

        $declaredType = $definition->getTypeName();

        if ($declaredType === null) {
            $dbType    = 'blob';
            $arguments = [];
        } else {
            $dbType    = strtolower($declaredType->getName());
            $arguments = $declaredType->getArguments();
        }

        if (str_contains($dbType, ' unsigned')) {
            $dbType = str_replace(' unsigned', '', $dbType);
            $editor->setUnsigned(true);
        }

        $typeName = $this->platform->getDoctrineTypeMapping($dbType);

        $editor->setTypeName($typeName);

        if ($dbType === 'char') {
            $editor->setFixed(true);
        }

        if (count($arguments) === 2) {
            $editor
                ->setPrecision((int) $arguments[0])
                ->setScale((int) $arguments[1]);
        } elseif (count($arguments) === 1) {
            $editor->setLength((int) $arguments[0]);
        }

        $editor
            ->setDefaultValue($definition->getDefaultValue())
            ->setAutoincrement($definition->isAutoincrement())
            ->setComment($definition->getComment() ?? '')
            ->setNotNull($definition->isNotNull());

        if ($typeName === Types::STRING || $typeName === Types::TEXT) {
            $editor->setCollation($definition->getCollation());
        }

        return $editor->create();
    }

    /** {@inheritDoc} */
    public function getIndexColumnsForAllTables(): iterable
    {
        return $this->getIndexColumns(null);
    }

    /** {@inheritDoc} */
    public function getIndexColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getIndexColumns($tableName);
    }

    /**
     * @link https://www.sqlite.org/pragma.html#pragma_index_info
     * @link https://www.sqlite.org/pragma.html#pragma_index_list
     * @link https://www.sqlite.org/fileformat2.html#internal_schema_objects
     *
     * @return iterable<IndexColumnMetadataRow>
     *
     * @throws Exception
     */
    private function getIndexColumns(?string $tableName): iterable
    {
        $params = [];

        $sql = sprintf(
            <<<'SQL'
            SELECT t.name,
                   i.name,
                   i."unique",
                   c.name
            FROM sqlite_master t
                     JOIN pragma_index_list(t.name) i
                     JOIN pragma_index_info(i.name) c
            WHERE %s
              AND i.name NOT LIKE 'sqlite_%%'
            ORDER BY t.name,
                     i.name,
                     c.seqno
            SQL,
            $this->buildTableQueryPredicate($tableName, $params),
        );

        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            yield new IndexColumnMetadataRow(
                schemaName: null,
                tableName: $row[0],
                indexName: $row[1],
                type: $row[2] ? IndexType::UNIQUE : IndexType::REGULAR,
                isClustered: false,
                predicate: null,
                columnName: $row[3],
                columnLength: null,
                origin: ObjectOrigin::DECLARED,
            );
        }
    }

    /** {@inheritDoc} */
    public function getPrimaryKeyConstraintColumnsForAllTables(): iterable
    {
        return $this->getPrimaryKeyConstraintColumns(null);
    }

    /** {@inheritDoc} */
    public function getPrimaryKeyConstraintColumnsForTable(
        ?string $schemaName,
        string $tableName,
    ): iterable {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getPrimaryKeyConstraintColumns($tableName);
    }

    /**
     * @link https://www.sqlite.org/pragma.html#pragma_table_info
     *
     * @return iterable<PrimaryKeyConstraintColumnRow>
     *
     * @throws Exception
     */
    private function getPrimaryKeyConstraintColumns(?string $tableName): iterable
    {
        $params = [];

        $sql = sprintf(
            <<<'SQL'
            SELECT t.name,
                   c.name
            FROM sqlite_master t
                     JOIN pragma_table_info(t.name) c
            WHERE %s
              AND c.pk > 0
            ORDER BY t.name,
                     c.pk
        SQL,
            $this->buildTableQueryPredicate($tableName, $params),
        );

        foreach ($this->connection->iterateNumeric($sql, $params) as $row) {
            yield new PrimaryKeyConstraintColumnRow(
                schemaName: null,
                tableName: $row[0],
                constraintName: null,
                isClustered: true,
                columnName: $row[1],
            );
        }
    }

    /**
     * @return iterable<UniqueConstraintColumnMetadataRow>
     *
     * @throws Exception
     */
    public function getUniqueConstraintColumnsForAllTables(): iterable
    {
        return $this->getUniqueConstraintColumns(null);
    }

    /**
     * @param ?non-empty-string $schemaName
     * @param non-empty-string  $tableName
     *
     * @return iterable<UniqueConstraintColumnMetadataRow>
     *
     * @throws Exception
     */
    public function getUniqueConstraintColumnsForTable(?string $schemaName, string $tableName): iterable
    {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getUniqueConstraintColumns($tableName);
    }

    /**
     * @return iterable<UniqueConstraintColumnMetadataRow>
     *
     * @throws Exception
     */
    private function getUniqueConstraintColumns(?string $tableName): iterable
    {
        foreach ($this->getTableNames($tableName) as $name) {
            $definitions = $this->getTableDefinition($name)->getUniqueConstraints();

            foreach ($definitions as $id => $definition) {
                foreach ($definition->getColumns() as $column) {
                    yield new UniqueConstraintColumnMetadataRow(
                        schemaName: null,
                        tableName: $name,
                        id: $id,
                        name: $definition->getName(),
                        columnName: $this->name($name, $column->getName()),
                        isClustered: false,
                        origin: ObjectOrigin::DECLARED,
                    );
                }
            }
        }
    }

    /** {@inheritDoc} */
    public function getForeignKeyConstraintColumnsForAllTables(): iterable
    {
        return $this->getForeignKeyConstraintColumns(null);
    }

    /** {@inheritDoc} */
    public function getForeignKeyConstraintColumnsForTable(
        ?string $schemaName,
        string $tableName,
    ): iterable {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getForeignKeyConstraintColumns($tableName);
    }

    /**
     * @link https://sqlite.org/pragma.html#pragma_foreign_key_list
     *
     * @return iterable<ForeignKeyConstraintColumnMetadataRow>
     *
     * @throws Exception
     */
    private function getForeignKeyConstraintColumns(?string $tableName): iterable
    {
        foreach ($this->getTableNames($tableName) as $name) {
            $definitions = $this->getTableDefinition($name)->getForeignKeyConstraints();

            foreach ($definitions as $id => $definition) {
                $referencedTableName   = $this->name($name, $definition->getReferencedTableName());
                $referencedColumnNames = $definition->getReferencedColumnNames();

                if ($referencedColumnNames === []) {
                    $referencedColumnNames = $this->getReferencedPrimaryKeyColumnNames($name, $definition);
                }

                foreach ($definition->getReferencingColumnNames() as $position => $referencingColumnName) {
                    yield new ForeignKeyConstraintColumnMetadataRow(
                        referencingSchemaName: null,
                        referencingTableName: $name,
                        id: $id,
                        name: $definition->getName(),
                        referencedSchemaName: null,
                        referencedTableName: $referencedTableName,
                        matchType: MatchType::SIMPLE,
                        onUpdateAction: $definition->getOnUpdateAction(),
                        onDeleteAction: $definition->getOnDeleteAction(),
                        isDeferrable: $definition->isDeferrable(),
                        isDeferred: $definition->isDeferred(),
                        referencingColumnName: $this->name($name, $referencingColumnName),
                        referencedColumnName: $this->name($name, $referencedColumnNames[$position]),
                    );
                }
            }
        }
    }

    /**
     * Returns the names of the primary key columns of the table that a foreign key constraint references without
     * naming its columns, one for each referencing column.
     *
     * @return list<non-empty-string>
     *
     * @throws Exception
     * @throws UnsupportedSchema If the referenced table has no primary key with one column for each referencing column.
     */
    private function getReferencedPrimaryKeyColumnNames(
        string $tableName,
        ForeignKeyConstraintDefinition $definition,
    ): array {
        $columnNames = [];

        foreach ($this->getPrimaryKeyConstraintColumns($definition->getReferencedTableName()) as $column) {
            $columnNames[] = $column->getColumnName();
        }

        if (count($columnNames) !== count($definition->getReferencingColumnNames())) {
            throw UnsupportedSchema::sqliteMissingForeignKeyConstraintReferencedColumns(
                $definition->getName(),
                $tableName,
                $definition->getReferencedTableName(),
            );
        }

        return $columnNames;
    }

    /**
     * Returns a name from the definition of a table.
     *
     * @return non-empty-string
     *
     * @throws UnsupportedSchema If the name is empty.
     */
    private function name(string $tableName, string $name): string
    {
        if ($name === '') {
            throw UnsupportedSchema::sqliteEmptyName($tableName);
        }

        return $name;
    }

    /** @throws Exception */
    private function getTableDefinition(string $tableName): TableDefinition
    {
        $row = $this->connection->fetchNumeric(
            <<<'SQL'
            SELECT sql,
                   rootpage
            FROM sqlite_master
            WHERE type = 'table'
              AND name = ?
            SQL,
            [$tableName],
        );

        assert($row !== false);

        [$sql, $rootPage] = $row;

        if ($rootPage === null || $rootPage === 0) {
            throw UnsupportedSchema::sqliteVirtualTable($tableName);
        }

        $definition = $this->parser->parseCreateTable($sql);

        foreach ($definition->getColumnNames() as $columnName) {
            if ($definition->getColumn($columnName)->isGenerated()) {
                throw UnsupportedSchema::sqliteGeneratedColumn($tableName, $columnName);
            }
        }

        return $definition;
    }

    /** {@inheritDoc} */
    public function getTableOptionsForAllTables(): iterable
    {
        return $this->getTableOptions($this->getTableNames(null));
    }

    /** {@inheritDoc} */
    public function getTableOptionsForTable(
        ?string $schemaName,
        string $tableName,
    ): iterable {
        if ($schemaName !== null) {
            throw UnsupportedName::fromNonNullSchemaName($schemaName, __METHOD__);
        }

        return $this->getTableOptions([$tableName]);
    }

    /**
     * @param iterable<non-empty-string> $tableNames
     *
     * @return iterable<TableMetadataRow>
     *
     * @throws Exception
     */
    private function getTableOptions(iterable $tableNames): iterable
    {
        foreach ($tableNames as $tableName) {
            $definition = $this->getTableDefinition($tableName);

            yield new TableMetadataRow(null, $tableName, [
                'comment' => $definition->getComment(),
                'without_rowid' => $definition->isWithoutRowId(),
            ]);
        }
    }

    /**
     * @param list<string> $params
     *
     * @return non-empty-string
     */
    private function buildTableQueryPredicate(?string $tableName, array &$params): string
    {
        $conditions = [
            "t.type = 'table'",
            $this->buildTableNamePredicate('t.name'),
        ];

        if ($tableName !== null) {
            $conditions[] = 't.name = ?';
            $params[]     = $tableName;
        }

        return implode(' AND ', $conditions);
    }

    /** {@inheritDoc} */
    public function getAllViews(): iterable
    {
        $sql = <<<'SQL'
        SELECT name,
               sql
        FROM sqlite_master
        WHERE type = 'view'
        ORDER BY name
        SQL;

        foreach ($this->connection->iterateNumeric($sql) as $row) {
            yield new ViewMetadataRow(null, ...$row);
        }
    }

    /** {@inheritDoc} */
    public function getAllSequences(): iterable
    {
        throw NotSupported::new(__METHOD__);
    }

    private function buildTableNamePredicate(string $columnName): string
    {
        return sprintf(
            "%s NOT IN ('geometry_columns', 'spatial_ref_sys') AND %s NOT LIKE 'sqlite\\_%%' ESCAPE '\\'",
            $columnName,
            $columnName,
        );
    }
}
