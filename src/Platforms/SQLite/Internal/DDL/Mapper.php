<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use LogicException;

use function array_map;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function implode;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strpbrk;
use function strtolower;
use function substr;
use function trim;

/**
 * Reads a table definition from the parse tree of a CREATE TABLE statement, as SQLite reads the statement when it
 * creates the table. A mapper maps only the statement it is constructed with, and only once.
 *
 * @internal
 */
final class Mapper
{
    private const QUOTES = '"\'[`';

    private const WHITESPACE = " \t\n\x0B\f\r";

    /** The type names SQLite recognizes as standard, in the case it reports them. */
    private const STANDARD_TYPES = ['ANY', 'BLOB', 'INT', 'INTEGER', 'REAL', 'TEXT'];

    /** The collation SQLite compares the values of a column by if the column declares none. */
    private const DEFAULT_COLLATION = 'BINARY';

    /**
     * The position of each token in the token list, by offset.
     *
     * @var array<int, int>
     */
    private array $positions = [];

    /**
     * The name that the last CONSTRAINT clause gives to the constraints after it.
     *
     * @var ?non-empty-string
     */
    private ?string $constraintName = null;

    /**
     * The unquoted names of the columns in order of declaration.
     *
     * @var list<string>
     */
    private array $columnNames = [];

    /**
     * The definitions of the columns, keyed by their unquoted names, in order of declaration.
     *
     * @var array<string, TableColumnDefinition>
     */
    private array $columnDefinitions = [];

    /**
     * The number of each column in the order of declaration, keyed by its name as {@see fold()} folds it.
     *
     * @var array<string, int>
     */
    private array $columnNumbers = [];

    /**
     * The unquoted names of the columns whose declared type SQLite reads as INTEGER.
     *
     * @var array<string, true>
     */
    private array $integerColumnNames = [];

    /**
     * The number of each collation, keyed by its name as {@see fold()} folds it.
     *
     * @var array<string, int>
     */
    private array $collationNumbers = [];

    /** @var list<ForeignKeyConstraintDefinition> */
    private array $foreignKeyConstraints = [];

    /**
     * The unique constraints SQLite creates an index for, keyed by the key of the index. Of the constraints that have
     * the same key, SQLite creates an index for the first.
     *
     * @var array<string, UniqueConstraintDefinition>
     */
    private array $uniqueConstraints = [];

    /** The key of the index SQLite creates for the primary key, or null if it creates none. */
    private ?string $primaryKeyIndexKey = null;

    private bool $isWithoutRowId = false;

    /**
     * @param list<Token> $tokens The tokens of the statement, spaces and comments included.
     * @param ParseTree   $tree   The parse tree of the tokens.
     */
    public function __construct(
        private readonly string $sql,
        private readonly array $tokens,
        private readonly ParseTree $tree,
    ) {
        foreach ($tokens as $position => $token) {
            $this->positions[$token->offset] = $position;
        }
    }

    /**
     * @throws ParseError If the statement isn't exactly one CREATE TABLE statement with a column list and valid
     *                    syntax. It is also thrown for a constraint on an expression or on a name that isn't a column
     *                    of the table, and for an empty collation name.
     */
    public function map(): TableDefinition
    {
        $command = $this->command($this->tree->getRoot());

        if ($command->rule !== Rule::cmd__create_table_create_table_args) {
            throw $this->unexpected($command, 'a CREATE TABLE statement');
        }

        $createTable = $this->node($command, 0);
        $arguments   = $this->node($command, 1);

        // SQLite stores a table created by CREATE TABLE … AS SELECT with a column list
        if ($arguments->rule === Rule::create_table_args__AS_select) {
            throw $this->unexpected($arguments, 'a column list');
        }

        // The primary key's index depends on whether the table is WITHOUT ROWID
        $this->isWithoutRowId = $this->hasWithoutRowIdOption($this->node($arguments, 2));
        $this->readColumns($this->node($arguments, 0));
        $this->readTableConstraints($this->node($arguments, 1));

        $tableNameEnd = $createTable->lastToken;
        assert($tableNameEnd !== null);

        $uniqueConstraints = $this->uniqueConstraints;

        // SQLite creates no index for a unique constraint that has the columns and collations of the primary key
        if ($this->primaryKeyIndexKey !== null) {
            unset($uniqueConstraints[$this->primaryKeyIndexKey]);
        }

        return new TableDefinition(
            $this->commentAfter($tableNameEnd),
            $this->isWithoutRowId,
            $this->columnNames,
            $this->columnDefinitions,
            $this->foreignKeyConstraints,
            array_values($uniqueConstraints),
        );
    }

    /** @throws ParseError */
    private function command(Node $root): Node
    {
        $commands = [];
        $list     = $this->node($root, 0);

        while ($list->rule === Rule::cmdlist__cmdlist_ecmd) {
            $commands[] = $this->node($list, 1);
            $list       = $this->node($list, 0);
        }

        $commands[] = $this->node($list, 0);
        $commands   = array_reverse($commands);

        if ($commands[0]->rule !== Rule::ecmd__cmdx_SEMI) {
            throw $this->unexpected($commands[0], 'a CREATE TABLE statement');
        }

        if (count($commands) > 1) {
            throw $this->unexpected($commands[1], 'the end of input');
        }

        return $this->node($this->node($commands[0], 0), 0);
    }

    /**
     * Reads the columns in order of declaration.
     *
     * @throws ParseError
     */
    private function readColumns(Node $list): void
    {
        $lists = [];

        while ($list->rule === Rule::columnlist__columnlist_COMMA_columnname_carglist) {
            $lists[] = $list;
            $list    = $this->node($list, 0);
        }

        $this->readColumn($this->node($list, 0), $this->node($list, 1));

        foreach (array_reverse($lists) as $list) {
            $this->readColumn($this->node($list, 1), $this->node($list, 2));
        }
    }

    /**
     * Reads a column and the constraints it declares on itself.
     *
     * @throws ParseError
     */
    private function readColumn(Node $name, Node $constraintList): void
    {
        $end = $constraintList->lastToken ?? $name->lastToken;
        assert($end !== null);

        $columnName = $this->nameOf($this->node($name, 0));
        $number     = count($this->columnNames);
        $typeToken  = $this->node($name, 1);
        $words      = $this->typeNameWords($typeToken);
        $typeName   = null;

        if ($words !== []) {
            $source       = $this->typeSource($typeToken, $words);
            $standardType = $this->standardType($source);
            $typeName     = $this->typeName($typeToken, $words, $source, $standardType);

            if ($standardType === 'INTEGER') {
                $this->integerColumnNames[$columnName] = true;
            }
        }

        $constraints = [];

        while ($constraintList->rule === Rule::carglist__carglist_ccons) {
            $constraints[]  = $this->node($constraintList, 1);
            $constraintList = $this->node($constraintList, 0);
        }

        $constraints     = array_reverse($constraints);
        $collation       = null;
        $defaultValue    = null;
        $isNotNull       = false;
        $isAutoincrement = false;
        $isGenerated     = false;

        foreach ($constraints as $constraint) {
            switch ($constraint->rule) {
                case Rule::ccons__DEFAULT_scantok_term:
                case Rule::ccons__DEFAULT_LP_expr_RP:
                case Rule::ccons__DEFAULT_PLUS_scantok_term:
                case Rule::ccons__DEFAULT_MINUS_scantok_term:
                case Rule::ccons__DEFAULT_scantok_id:
                    $defaultValue = $this->defaultValue($constraint);
                    break;

                case Rule::ccons__NOT_NULL_onconf:
                    $isNotNull = true;
                    break;

                case Rule::ccons__PRIMARY_KEY_sortorder_onconf_autoinc:
                    // SQLite rejects NULL in the primary key of a table WITHOUT ROWID
                    $isNotNull       = $isNotNull || $this->isWithoutRowId;
                    $isAutoincrement = $isAutoincrement
                        || $this->node($constraint, 2)->rule === Rule::autoinc__AUTOINCR;
                    break;

                case Rule::ccons__COLLATE_ids:
                    $collation = $this->collation($this->token($constraint, 1));
                    break;

                case Rule::ccons__GENERATED_ALWAYS_AS_generated:
                case Rule::ccons__AS_generated:
                    $isGenerated = true;
                    break;
            }
        }

        $collation ??= self::DEFAULT_COLLATION;

        $this->columnNames[]                          = $columnName;
        $this->columnNumbers[self::fold($columnName)] = $number;
        $this->columnDefinitions[$columnName]         = new TableColumnDefinition(
            $typeName,
            $collation,
            $defaultValue,
            $isNotNull,
            $isAutoincrement,
            $isGenerated,
            $this->commentAfter($end),
        );

        $this->constraintName = null;

        foreach ($constraints as $constraint) {
            $this->readColumnConstraint($columnName, $constraint);
        }
    }

    /**
     * Reads a constraint that a column declares on itself.
     *
     * @throws ParseError
     */
    private function readColumnConstraint(string $columnName, Node $constraint): void
    {
        switch ($constraint->rule) {
            case Rule::ccons__CONSTRAINT_nm:
                $this->nameConstraints($this->node($constraint, 0));
                break;

            case Rule::ccons__PRIMARY_KEY_sortorder_onconf_autoinc:
                $this->setPrimaryKey(
                    [$this->ownCollationColumn($columnName)],
                    isset($this->integerColumnNames[$columnName])
                        && $this->node($constraint, 0)->rule !== Rule::sortorder__DESC,
                );
                break;

            case Rule::ccons__UNIQUE_onconf:
                $this->addUniqueConstraint([$this->ownCollationColumn($columnName)]);
                break;

            case Rule::ccons__REFERENCES_nm_eidlist_opt_refargs:
                $this->addForeignKeyConstraint(
                    [$columnName],
                    $this->node($constraint, 0),
                    $this->node($constraint, 1),
                    $this->node($constraint, 2),
                );
                break;

            case Rule::ccons__defer_subclause:
                $this->deferForeignKeyConstraint($this->node($constraint, 0));
                break;

            case Rule::ccons__DEFAULT_scantok_term:
            case Rule::ccons__DEFAULT_LP_expr_RP:
            case Rule::ccons__DEFAULT_PLUS_scantok_term:
            case Rule::ccons__DEFAULT_MINUS_scantok_term:
            case Rule::ccons__DEFAULT_scantok_id:
            case Rule::ccons__COLLATE_ids:
            case Rule::ccons__GENERATED_ALWAYS_AS_generated:
            case Rule::ccons__AS_generated:
            case Rule::ccons__NULL_onconf:
            case Rule::ccons__NOT_NULL_onconf:
            case Rule::ccons__CHECK_LP_expr_RP:
                break;

            default:
                throw self::unexpectedRule($constraint);
        }
    }

    /**
     * Reads the table constraints, if any, in order of declaration.
     *
     * @throws ParseError
     */
    private function readTableConstraints(Node $optionalList): void
    {
        if ($optionalList->rule === Rule::conslist_opt__) {
            return;
        }

        $list  = $this->node($optionalList, 0);
        $lists = [];

        while ($list->rule === Rule::conslist__conslist_tconscomma_tcons) {
            $lists[] = $list;
            $list    = $this->node($list, 0);
        }

        $this->readTableConstraint($this->node($list, 0));

        foreach (array_reverse($lists) as $list) {
            if ($this->node($list, 1)->rule === Rule::tconscomma__COMMA) {
                $this->constraintName = null;
            }

            $this->readTableConstraint($this->node($list, 2));
        }
    }

    /** @throws ParseError */
    private function readTableConstraint(Node $constraint): void
    {
        switch ($constraint->rule) {
            case Rule::tcons__CONSTRAINT_nm:
                $this->nameConstraints($this->node($constraint, 0));
                break;

            case Rule::tcons__PRIMARY_KEY_LP_sortlist_autoinc_RP_onconf:
                $expressions = $this->sortList($this->node($constraint, 0));

                if (count($expressions) === 1) {
                    // SQLite reads a string under any number of COLLATE operators as the name of the only column
                    $columns = [
                        $this->constraintColumn($expressions[0], $this->withoutCollations($expressions[0])),
                    ];
                } else {
                    $columns = $this->constraintColumns($expressions);
                }

                $this->setPrimaryKey(
                    $columns,
                    count($columns) === 1 && isset($this->integerColumnNames[$columns[0]->getName()]),
                );

                if ($this->isWithoutRowId) {
                    foreach ($columns as $column) {
                        $name = $column->getName();

                        $this->columnDefinitions[$name] = $this->columnDefinitions[$name]->withNotNull();
                    }
                }

                if ($this->node($constraint, 1)->rule === Rule::autoinc__AUTOINCR) {
                    $name = $columns[0]->getName();

                    $this->columnDefinitions[$name] = $this->columnDefinitions[$name]->withAutoincrement();
                }

                break;

            case Rule::tcons__UNIQUE_LP_sortlist_RP_onconf:
                $this->addUniqueConstraint($this->constraintColumns($this->sortList($this->node($constraint, 0))));
                break;

            case Rule::tcons__FOREIGN_KEY_LP_eidlist_RP_REFERENCES_nm_eidlist_opt_refargs_defer_subclause_opt:
                $this->addForeignKeyConstraint(
                    array_map(
                        fn (Node $name): string => $this->declaredColumnName($name, $this->nameOf($name)),
                        $this->nameList($this->node($constraint, 0)),
                    ),
                    $this->node($constraint, 1),
                    $this->node($constraint, 2),
                    $this->node($constraint, 3),
                );

                $deferral = $this->node($constraint, 4);

                if ($deferral->rule === Rule::defer_subclause_opt__defer_subclause) {
                    $this->deferForeignKeyConstraint($this->node($deferral, 0));
                }

                break;

            case Rule::tcons__CHECK_LP_expr_RP_onconf:
                break;

            default:
                throw self::unexpectedRule($constraint);
        }
    }

    /** Returns whether the options of a table include WITHOUT ROWID, the only WITHOUT option SQLite accepts. */
    private function hasWithoutRowIdOption(Node $options): bool
    {
        while ($options->rule === Rule::table_option_set__table_option_set_COMMA_table_option) {
            if ($this->node($options, 1)->rule === Rule::table_option__WITHOUT_nm) {
                return true;
            }

            $options = $this->node($options, 0);
        }

        return $options->rule === Rule::table_option_set__table_option
            && $this->node($options, 0)->rule === Rule::table_option__WITHOUT_nm;
    }

    /** @return non-empty-list<Node> */
    private function sortList(Node $list): array
    {
        $expressions = [];

        while ($list->rule === Rule::sortlist__sortlist_COMMA_expr_sortorder_nulls) {
            $expressions[] = $this->node($list, 1);
            $list          = $this->node($list, 0);
        }

        $expressions[] = $this->node($list, 0);

        return array_reverse($expressions);
    }

    /**
     * @param non-empty-list<Node> $expressions
     *
     * @return non-empty-list<ConstraintColumnDefinition>
     *
     * @throws ParseError
     */
    private function constraintColumns(array $expressions): array
    {
        return array_map(
            // SQLite reads a string as a column name if it is the expression or the operand of its only COLLATE
            fn (Node $expression): ConstraintColumnDefinition => $this->constraintColumn(
                $expression,
                $this->withoutCollation($expression),
            ),
            $expressions,
        );
    }

    /**
     * Resolves an expression in the column list of a PRIMARY KEY or UNIQUE table constraint to a column of the table,
     * with the collation that the expression declares or else the column's own.
     *
     * @param Node $name The part of the expression that SQLite reads as the name of the column if it is a string.
     *
     * @throws ParseError
     */
    private function constraintColumn(Node $expression, Node $name): ConstraintColumnDefinition
    {
        if ($name->rule === Rule::expr__term && $this->node($name, 0)->rule === Rule::term__STRING) {
            $columnName = $this->unquote($this->token($this->node($name, 0), 0)->text);
        } else {
            $identifier = $this->withoutCollations($name);

            if ($identifier->rule !== Rule::expr__idj) {
                throw $this->unexpected($expression, 'a column name');
            }

            $columnName = $this->unquote($this->token($identifier, 0)->text);
        }

        $columnName = $this->declaredColumnName($expression, $columnName);
        $expression = $this->withoutParentheses($expression);

        if ($expression->rule !== Rule::expr__expr_COLLATE_ids) {
            return $this->ownCollationColumn($columnName);
        }

        return new ConstraintColumnDefinition($columnName, $this->collation($this->token($expression, 1)));
    }

    /**
     * Returns the name of a column as the table declares it.
     *
     * @param Node $node The node that names the column in the statement.
     *
     * @throws ParseError If no column of the table has the name.
     */
    private function declaredColumnName(Node $node, string $name): string
    {
        $number = $this->columnNumbers[self::fold($name)] ?? null;

        if ($number === null) {
            throw $this->unexpected($node, 'the name of a column of the table');
        }

        return $this->columnNames[$number];
    }

    /** Returns a column of a constraint that compares the column's values by the collation the column declares. */
    private function ownCollationColumn(string $columnName): ConstraintColumnDefinition
    {
        return new ConstraintColumnDefinition(
            $columnName,
            $this->columnDefinitions[$columnName]->getCollation(),
        );
    }

    /** Returns an expression without the parentheses around it. */
    private function withoutParentheses(Node $expression): Node
    {
        while ($expression->rule === Rule::expr__LP_expr_RP) {
            $expression = $this->node($expression, 0);
        }

        return $expression;
    }

    /** Returns an expression without the parentheses around it and without its outermost COLLATE operator, if any. */
    private function withoutCollation(Node $expression): Node
    {
        $expression = $this->withoutParentheses($expression);

        if ($expression->rule !== Rule::expr__expr_COLLATE_ids) {
            return $expression;
        }

        return $this->withoutParentheses($this->node($expression, 0));
    }

    /** Returns an expression without the parentheses and COLLATE operators around it. */
    private function withoutCollations(Node $expression): Node
    {
        do {
            $operand    = $expression;
            $expression = $this->withoutCollation($operand);
        } while ($expression !== $operand);

        return $expression;
    }

    /**
     * Sets the primary key. SQLite creates no index for a primary key that is an alias for the row ID, unless the table
     * is WITHOUT ROWID. Then the index compares the column's values by the collation the column declares.
     *
     * @param non-empty-list<ConstraintColumnDefinition> $columns
     */
    private function setPrimaryKey(array $columns, bool $isRowIdAlias): void
    {
        if (! $isRowIdAlias) {
            $this->primaryKeyIndexKey = $this->indexKey($columns);
        } elseif ($this->isWithoutRowId) {
            $this->primaryKeyIndexKey = $this->indexKey([$this->ownCollationColumn($columns[0]->getName())]);
        } else {
            $this->primaryKeyIndexKey = null;
        }
    }

    /**
     * Adds a unique constraint, named by the last CONSTRAINT clause before it.
     *
     * @param non-empty-list<ConstraintColumnDefinition> $columns
     */
    private function addUniqueConstraint(array $columns): void
    {
        $this->uniqueConstraints[$this->indexKey($columns)] ??= new UniqueConstraintDefinition(
            $this->constraintName,
            $columns,
        );
    }

    /** Gives the name to the constraints that follow, up to the next column or comma. A name of "" is no name. */
    private function nameConstraints(Node $name): void
    {
        $constraintName = $this->nameOf($name);

        if ($constraintName === '') {
            $this->constraintName = null;

            return;
        }

        $this->constraintName = $constraintName;
    }

    /**
     * Adds a foreign key constraint, named by the last CONSTRAINT clause before it.
     *
     * @param non-empty-list<string> $referencingColumnNames The names of the columns, as the table declares them.
     */
    private function addForeignKeyConstraint(
        array $referencingColumnNames,
        Node $referencedTable,
        Node $referencedColumns,
        Node $actions,
    ): void {
        $referencedColumnNames = [];

        if ($referencedColumns->rule === Rule::eidlist_opt__LP_eidlist_RP) {
            $referencedColumnNames = array_map($this->nameOf(...), $this->nameList($this->node($referencedColumns, 0)));
        }

        $arguments = [];

        while ($actions->rule === Rule::refargs__refargs_refarg) {
            $arguments[] = $this->node($actions, 1);
            $actions     = $this->node($actions, 0);
        }

        $onUpdateAction = $onDeleteAction = ReferentialAction::NO_ACTION;

        foreach (array_reverse($arguments) as $argument) {
            if ($argument->rule === Rule::refarg__ON_UPDATE_refact) {
                $onUpdateAction = $this->referentialAction($this->node($argument, 0));
            } elseif ($argument->rule === Rule::refarg__ON_DELETE_refact) {
                $onDeleteAction = $this->referentialAction($this->node($argument, 0));
            }
        }

        $this->foreignKeyConstraints[] = new ForeignKeyConstraintDefinition(
            $this->constraintName,
            $referencingColumnNames,
            $this->nameOf($referencedTable),
            $referencedColumnNames,
            $onUpdateAction,
            $onDeleteAction,
            false,
            false,
        );
    }

    private function referentialAction(Node $action): ReferentialAction
    {
        return match ($action->rule) {
            Rule::refact__SET_NULL => ReferentialAction::SET_NULL,
            Rule::refact__SET_DEFAULT => ReferentialAction::SET_DEFAULT,
            Rule::refact__CASCADE => ReferentialAction::CASCADE,
            Rule::refact__RESTRICT => ReferentialAction::RESTRICT,
            Rule::refact__NO_ACTION => ReferentialAction::NO_ACTION,
            default => throw self::unexpectedRule($action),
        };
    }

    /**
     * Returns the names of a list of column names, in order.
     *
     * @return non-empty-list<Node>
     */
    private function nameList(Node $list): array
    {
        $names = [];

        while ($list->rule === Rule::eidlist__eidlist_COMMA_nm_collate_sortorder) {
            $names[] = $this->node($list, 1);
            $list    = $this->node($list, 0);
        }

        $names[] = $this->node($list, 0);

        return array_reverse($names);
    }

    /** Applies a deferral clause to the foreign key constraint declared last, as SQLite does. */
    private function deferForeignKeyConstraint(Node $deferral): void
    {
        $definition = array_pop($this->foreignKeyConstraints);

        if ($definition === null) {
            return;
        }

        $isDeferrable = $deferral->rule === Rule::defer_subclause__DEFERRABLE_init_deferred_pred_opt;

        $this->foreignKeyConstraints[] = $definition->withDeferral(
            $isDeferrable,
            $isDeferrable
                && $this->node($deferral, 0)->rule === Rule::init_deferred_pred_opt__INITIALLY_DEFERRED,
        );
    }

    private function defaultValue(Node $constraint): ?string
    {
        return match ($constraint->rule) {
            Rule::ccons__DEFAULT_scantok_term
                => $this->termValue($this->node($constraint, 1), $this->text($this->node($constraint, 1))),
            Rule::ccons__DEFAULT_PLUS_scantok_term => $this->termValue(
                $this->node($constraint, 1),
                $this->text($this->token($constraint, 1), $this->node($constraint, 1)),
            ),
            Rule::ccons__DEFAULT_MINUS_scantok_term
                => $this->text($this->token($constraint, 1), $this->node($constraint, 1)),
            Rule::ccons__DEFAULT_scantok_id => $this->identifierValue($this->token($constraint, 1)->text),
            Rule::ccons__DEFAULT_LP_expr_RP => $this->parenthesizedDefaultValue($constraint),
            default => throw self::unexpectedRule($constraint),
        };
    }

    /** Returns the value of a default value in parentheses. */
    private function parenthesizedDefaultValue(Node $constraint): ?string
    {
        $open   = $this->token($constraint, 1);
        $close  = $this->token($constraint, 2);
        $source = trim(
            substr($this->sql, $open->offset + 1, $close->offset - $open->offset - 1),
            self::WHITESPACE,
        );

        $expression = $this->node($constraint, 0);

        while ($expression->rule === Rule::expr__LP_expr_RP) {
            $expression = $this->node($expression, 0);
        }

        if ($expression->rule === Rule::expr__term) {
            return $this->termValue($this->node($expression, 0), $source);
        }

        if (
            $expression->rule === Rule::expr__PLUS_or_MINUS_expr
            && $this->token($expression, 0)->type === TokenType::PLUS
            && $this->node($expression, 0)->rule === Rule::expr__term
        ) {
            return $this->termValue($this->node($this->node($expression, 0), 0), $source);
        }

        if ($expression->rule === Rule::expr__idj) {
            return $this->identifierValue($this->token($expression, 0)->text);
        }

        return $source;
    }

    /** Returns the exception for a node whose rule the grammar doesn't allow at its position. */
    private static function unexpectedRule(Node $node): LogicException
    {
        return new LogicException(sprintf('Unexpected rule %s.', $node->rule->name));
    }

    /** Returns the value of an identifier used as a default value. */
    private function identifierValue(string $identifier): string
    {
        if (strpbrk($identifier[0], self::QUOTES) !== false) {
            return $this->unquote($identifier);
        }

        if (strcasecmp($identifier, 'true') === 0) {
            return '1';
        }

        if (strcasecmp($identifier, 'false') === 0) {
            return '0';
        }

        return $identifier;
    }

    /** Returns the value of a NULL or string term, otherwise the given source text. */
    private function termValue(Node $term, string $source): ?string
    {
        if ($term->rule === Rule::term__STRING) {
            return $this->unquote($this->token($term, 0)->text);
        }

        if ($term->rule === Rule::term__NULL_or_FLOAT_or_BLOB && $this->token($term, 0)->type === TokenType::NULL) {
            return null;
        }

        return $source;
    }

    /**
     * Returns the words of the type name of a column's declared type. A trailing GENERATED ALWAYS belongs to the
     * column's generated column clause, not to the type.
     *
     * @return list<Token>
     */
    private function typeNameWords(Node $typeToken): array
    {
        if ($typeToken->firstToken === null) {
            return [];
        }

        $words = $this->leaves($this->node($typeToken, 0));
        $count = count($words);

        if (
            $typeToken->rule === Rule::typetoken__typename
            && $count >= 2
            && $words[$count - 2]->type === TokenType::GENERATED
            && $words[$count - 1]->type === TokenType::ALWAYS
        ) {
            return array_slice($words, 0, -2);
        }

        return $words;
    }

    /**
     * Returns the source text of a column's declared type.
     *
     * @param non-empty-list<Token> $words The words of the type name.
     */
    private function typeSource(Node $typeToken, array $words): string
    {
        if ($typeToken->rule === Rule::typetoken__typename) {
            return $this->text($words[0], $words[count($words) - 1]);
        }

        return $this->text($typeToken);
    }

    /** Returns the standard type that a declared type is, as sqlite3AddColumn() recognizes it, or null. */
    private function standardType(string $source): ?string
    {
        $stored = $this->unquoteToken($source);

        foreach (self::STANDARD_TYPES as $standardType) {
            if (strcasecmp($stored, $standardType) === 0) {
                return $standardType;
            }
        }

        return null;
    }

    /** @param non-empty-list<Token> $words The words of the type name. */
    private function typeName(Node $typeToken, array $words, string $source, ?string $standardType): TypeName
    {
        if ($standardType !== null) {
            return new TypeName($standardType, []);
        }

        if (strpbrk($source[0], self::QUOTES) !== false) {
            return new TypeName($this->unquote($this->unquoteToken($source)), []);
        }

        $arguments = [];

        if ($typeToken->rule === Rule::typetoken__typename_LP_signed_RP) {
            $arguments[] = $this->signedNumber($this->node($typeToken, 1));
        } elseif ($typeToken->rule === Rule::typetoken__typename_LP_signed_COMMA_signed_RP) {
            $arguments[] = $this->signedNumber($this->node($typeToken, 1));
            $arguments[] = $this->signedNumber($this->node($typeToken, 2));
        }

        return new TypeName(
            implode(' ', array_map(static fn (Token $word): string => $word->text, $words)),
            $arguments,
        );
    }

    /** Returns the sign and the number of a signed number, without the spaces and comments between them. */
    private function signedNumber(Node $signed): string
    {
        return implode('', array_map(static fn (Token $token): string => $token->text, $this->leaves($signed)));
    }

    /**
     * Returns a key that is the same for two indexes if they have the same columns, in the same order and with the same
     * collations. Its length doesn't depend on the length of a name.
     *
     * @param non-empty-list<ConstraintColumnDefinition> $columns The columns of the constraint that the index is
     *                                                                  created for.
     */
    private function indexKey(array $columns): string
    {
        $numbers = [];

        foreach ($columns as $column) {
            $numbers[] = $this->columnNumbers[self::fold($column->getName())];
            $numbers[] = $this->collationNumber($column->getCollation());
        }

        return implode(' ', $numbers);
    }

    private function collationNumber(string $collation): int
    {
        return $this->collationNumbers[self::fold($collation)] ??= count($this->collationNumbers);
    }

    /** Folds a name as sqlite3StrICmp() compares names: the ASCII letters only. */
    private static function fold(string $name): string
    {
        return strtolower($name);
    }

    /** Returns the run of line comments in the spaces and comments after a token, or after the comma that follows it. */
    private function commentAfter(Token $token): ?string
    {
        $lines = [];

        for ($position = $this->positions[$token->offset] + 1; $position < count($this->tokens); $position++) {
            $next = $this->tokens[$position];

            if ($next->type === TokenType::SPACE) {
                continue;
            }

            if ($next->type === TokenType::COMMENT && str_starts_with($next->text, '--')) {
                $lines[] = substr($next->text, 2);

                continue;
            }

            if ($lines === [] && $next->type === TokenType::COMMA) {
                continue;
            }

            break;
        }

        if ($lines === []) {
            return null;
        }

        return implode("\n", $lines);
    }

    private function nameOf(Node $name): string
    {
        return $this->unquote($this->token($name, 0)->text);
    }

    /**
     * Returns the unquoted name of a collation.
     *
     * @return non-empty-string
     *
     * @throws ParseError If the name is empty.
     */
    private function collation(Token $name): string
    {
        $collation = $this->unquote($name->text);

        if ($collation === '') {
            throw ParseError::unexpectedToken($this->sql, $name->offset, $name->text, 'a collation name');
        }

        return $collation;
    }

    /** Removes the quotes of an identifier or a string as sqlite3Dequote() does. */
    private function unquote(string $text): string
    {
        if ($text === '' || strpbrk($text[0], self::QUOTES) === false) {
            return $text;
        }

        $quote = $text[0] === '[' ? ']' : $text[0];
        $value = '';

        for ($position = 1, $length = strlen($text); $position < $length; $position++) {
            if ($text[$position] === $quote) {
                if ($position + 1 >= $length || $text[$position + 1] !== $quote) {
                    break;
                }

                $position++;
            }

            $value .= $text[$position];
        }

        return $value;
    }

    /** Removes the outer quotes of a text without other quotes as sqlite3DequoteToken() does. */
    private function unquoteToken(string $text): string
    {
        if (strpbrk($text[0], self::QUOTES) === false || strpbrk(substr($text, 1, -1), self::QUOTES) !== false) {
            return $text;
        }

        return substr($text, 1, -1);
    }

    /**
     * Returns the tokens that a node spans, without spaces and comments.
     *
     * @return list<Token>
     */
    private function leaves(Node $node): array
    {
        $first = $node->firstToken;
        $last  = $node->lastToken;
        assert($first !== null && $last !== null);

        $tokens = [];

        for ($position = $this->positions[$first->offset]; $position <= $this->positions[$last->offset]; $position++) {
            $token = $this->tokens[$position];

            if ($token->type === TokenType::SPACE || $token->type === TokenType::COMMENT) {
                continue;
            }

            $tokens[] = $token;
        }

        return $tokens;
    }

    /** Returns the source text from the start of one symbol to the end of another, or of the same one. */
    private function text(Node|Token $first, Node|Token|null $last = null): string
    {
        $last ??= $first;

        $start = $first instanceof Node ? $first->firstToken : $first;
        $end   = $last instanceof Node ? $last->lastToken : $last;
        assert($start !== null && $end !== null);

        return substr($this->sql, $start->offset, $end->offset + strlen($end->text) - $start->offset);
    }

    /** Returns a reduction of a nonterminal of a node's rule, by its index among the nonterminals. */
    private function node(Node $node, int $index): Node
    {
        return $this->tree->getNodes($node)[$index];
    }

    /** Returns a token of a terminal of a node's rule, by its index among the terminals. */
    private function token(Node $node, int $index): Token
    {
        return $this->tree->getTokens($node)[$index];
    }

    private function unexpected(Node $node, string $expectation): ParseError
    {
        $token = $node->firstToken;
        assert($token !== null);

        return ParseError::unexpectedToken($this->sql, $token->offset, $token->text, $expectation);
    }
}
