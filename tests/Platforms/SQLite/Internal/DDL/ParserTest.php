<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Platforms\SQLite\Internal\DDL;

use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ConstraintColumnDefinition;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ForeignKeyConstraintDefinition;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Parser;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TableColumnDefinition;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TableDefinition;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TypeName;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\UniqueConstraintDefinition;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;

final class ParserTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('columnNameProvider')]
    public function testColumnNames(string $sql, array $expected): void
    {
        self::assertSame($expected, $this->parse($sql)->getColumnNames());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function columnNameProvider(): iterable
    {
        yield 'unquoted' => ['CREATE TABLE t (a, B)', ['a', 'B']];
        yield 'quoted' => ['CREATE TABLE t ("a""b", [c d], `e``f`, \'g\'\'h\')', ['a"b', 'c d', 'e`f', "g'h"]];
        yield 'keyword that falls back to an identifier' => ['CREATE TABLE t (key, action)', ['key', 'action']];
    }

    #[DataProvider('typeNameProvider')]
    public function testTypeName(string $declaration, ?TypeName $expected): void
    {
        self::assertEquals($expected, $this->column($declaration)->getTypeName());
    }

    /** @return iterable<string, array{string, ?TypeName}> */
    public static function typeNameProvider(): iterable
    {
        yield 'no type' => ['', null];
        yield 'name' => ['VARCHAR', new TypeName('VARCHAR', [])];
        yield 'words' => ["UNSIGNED\n BIG /* x */ INT", new TypeName('UNSIGNED BIG INT', [])];
        yield 'one argument' => ['VARCHAR ( 10 )', new TypeName('VARCHAR', ['10'])];
        yield 'two arguments' => ['NUMERIC(+10, -2)', new TypeName('NUMERIC', ['+10', '-2'])];
        yield 'comment after a sign' => ['NUMERIC(+ 10, - /* x */ 2)', new TypeName('NUMERIC', ['+10', '-2'])];
        yield 'standard type' => ['integer', new TypeName('INTEGER', [])];
        yield 'quoted standard type' => ['"text"', new TypeName('TEXT', [])];
        yield 'quoted name with arguments' => ['"VARCHAR"(10)', new TypeName('VARCHAR', [])];
        yield 'quoted name and arguments' => ['"NUMERIC(10, 2)"', new TypeName('NUMERIC(10, 2)', [])];
        yield 'quoted standard type with arguments' => ['"text"(5)', new TypeName('text', [])];
        yield 'quoted text with an escaped quote' => ["'a''b'", new TypeName("a'b", [])];
        yield 'bracketed name with arguments' => ['[VARCHAR](10)', new TypeName('VARCHAR](10', [])];
        yield 'GENERATED ALWAYS at the end' => ['INT GENERATED ALWAYS', new TypeName('INT', [])];
        yield 'GENERATED ALWAYS with arguments' => [
            'INT GENERATED ALWAYS(5)',
            new TypeName('INT GENERATED ALWAYS', ['5']),
        ];

        yield 'ALWAYS without GENERATED' => ['INT ALWAYS', new TypeName('INT ALWAYS', [])];
        yield 'only GENERATED ALWAYS' => ['GENERATED ALWAYS', null];
    }

    #[DataProvider('collationProvider')]
    public function testCollation(string $declaration, string $expected): void
    {
        self::assertSame($expected, $this->column($declaration)->getCollation());
    }

    /** @return iterable<string, array{string, string}> */
    public static function collationProvider(): iterable
    {
        yield 'none' => ['TEXT', 'BINARY'];
        yield 'unquoted' => ['TEXT COLLATE NoCase', 'NoCase'];
        yield 'quoted' => ['TEXT COLLATE "NoCase"', 'NoCase'];
        yield 'last one wins' => ['TEXT COLLATE NOCASE COLLATE RTRIM', 'RTRIM'];
        yield 'COLLATE in a string default' => ["TEXT DEFAULT 'COLLATE NOCASE'", 'BINARY'];
    }

    #[DataProvider('defaultValueProvider')]
    public function testDefaultValue(string $declaration, ?string $expected): void
    {
        self::assertSame($expected, $this->column($declaration)->getDefaultValue());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function defaultValueProvider(): iterable
    {
        yield 'none' => ['INT', null];
        yield 'NULL' => ['INT DEFAULT NULL', null];
        yield 'string' => ["TEXT DEFAULT 'it''s'", "it's"];
        yield 'integer' => ['INT DEFAULT 1', '1'];
        yield 'float' => ['REAL DEFAULT 1.5', '1.5'];
        yield 'blob' => ["BLOB DEFAULT X'41'", "X'41'"];
        yield 'time keyword' => ['TEXT DEFAULT CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'];
        yield 'plus string' => ["TEXT DEFAULT +'s'", 's'];
        yield 'plus NULL' => ['INT DEFAULT +NULL', null];
        yield 'plus number' => ['INT DEFAULT + 1', '+ 1'];
        yield 'minus number' => ['INT DEFAULT - 1', '- 1'];
        yield 'minus string' => ["INT DEFAULT -'1'", "-'1'"];
        yield 'identifier' => ['TEXT DEFAULT abc', 'abc'];
        yield 'quoted identifier' => ['TEXT DEFAULT [a b]', 'a b'];
        yield 'true' => ['INT DEFAULT TrUe', '1'];
        yield 'false' => ['INT DEFAULT FaLsE', '0'];
        yield 'quoted true' => ['TEXT DEFAULT "true"', 'true'];
        yield 'expression' => ['INT DEFAULT ( 1 + 2 )', '1 + 2'];
        yield 'expression on lines' => ["INT DEFAULT (\n\t1 + 2\n)", '1 + 2'];
        yield 'expression that starts with a keyword' => ['TEXT DEFAULT (CAST(1 AS TEXT))', 'CAST(1 AS TEXT)'];
        yield 'string in parentheses' => ["TEXT DEFAULT (('s'))", 's'];
        yield 'NULL in parentheses' => ['INT DEFAULT (NULL)', null];
        yield 'plus string in parentheses' => ["TEXT DEFAULT (+'s')", 's'];
        yield 'plus NULL in parentheses' => ['INT DEFAULT (+NULL)', null];
        yield 'plus number in parentheses' => ['INT DEFAULT (+1)', '+1'];
        yield 'plus expression in parentheses' => ["TEXT DEFAULT (+('s'))", "+('s')"];
        yield 'minus string in parentheses' => ["INT DEFAULT (-'1')", "-'1'"];
        yield 'true in parentheses' => ['INT DEFAULT (TRUE)', '1'];
        yield 'false in parentheses' => ['INT DEFAULT (false)', '0'];
        yield 'last one wins' => ['INT DEFAULT 1 DEFAULT 2', '2'];
    }

    /** @param list<bool> $expected */
    #[DataProvider('notNullProvider')]
    public function testNotNull(string $sql, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (TableColumnDefinition $column): bool => $column->isNotNull(),
            $this->columns($sql),
        ));
    }

    /** @return iterable<string, array{string, list<bool>}> */
    public static function notNullProvider(): iterable
    {
        yield 'NOT NULL and NULL' => [
            'CREATE TABLE t (a NOT NULL, b NULL, c NOT NULL NULL, d NULL NOT NULL)',
            [true, false, true, true],
        ];

        yield 'primary key' => ['CREATE TABLE t (a TEXT PRIMARY KEY, b)', [false, false]];
        yield 'primary key WITHOUT ROWID' => ['CREATE TABLE t (a TEXT PRIMARY KEY, b) WITHOUT ROWID', [true, false]];
        yield 'row ID alias WITHOUT ROWID' => [
            'CREATE TABLE t (a INTEGER PRIMARY KEY, b) WITHOUT ROWID',
            [true, false],
        ];

        yield 'table constraint WITHOUT ROWID' => [
            'CREATE TABLE t (a, b, c, PRIMARY KEY (b, a)) WITHOUT ROWID',
            [true, true, false],
        ];
    }

    #[DataProvider('autoincrementProvider')]
    public function testAutoincrement(string $sql, bool $expected): void
    {
        self::assertSame($expected, $this->parse($sql)->getColumn('a')->isAutoincrement());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function autoincrementProvider(): iterable
    {
        yield 'primary key' => ['CREATE TABLE t (a INTEGER PRIMARY KEY)', false];
        yield 'column constraint' => ['CREATE TABLE t (a INTEGER PRIMARY KEY AUTOINCREMENT)', true];
        yield 'table constraint' => ['CREATE TABLE t (a INTEGER, PRIMARY KEY (a AUTOINCREMENT))', true];
        yield 'string under collations in a table constraint' => [
            "CREATE TABLE t (a INTEGER, PRIMARY KEY ('a' COLLATE NOCASE COLLATE RTRIM AUTOINCREMENT))",
            true,
        ];
    }

    /** @param list<?string> $expected */
    #[DataProvider('columnCommentProvider')]
    public function testColumnComments(string $sql, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (TableColumnDefinition $definition): ?string => $definition->getComment(),
            $this->columns($sql),
        ));
    }

    /** @return iterable<string, array{string, list<?string>}> */
    public static function columnCommentProvider(): iterable
    {
        yield 'none' => ['CREATE TABLE t (a, b)', [null, null]];
        yield 'before the comma' => ["CREATE TABLE t (a --x\n, b --y\n)", ['x', 'y']];
        yield 'after the comma' => ["CREATE TABLE t (a, --x\nb)", ['x', null]];
        yield 'before and after the comma' => ["CREATE TABLE t (a --x\n, --y\nb)", ['x', null]];
        yield 'lines' => ["CREATE TABLE t (a INT NOT NULL --x\n  -- y\n--\n)", ["x\n y\n"]];
        yield 'last column before a table constraint' => ["CREATE TABLE t (a --x\n, UNIQUE (a))", ['x']];
        yield 'empty' => ["CREATE TABLE t (a --\n)", ['']];
        yield 'inside the column definition' => ["CREATE TABLE t (a INT --x\n NOT NULL)", [null]];
        yield 'block comment' => ['CREATE TABLE t (a /* x */)', [null]];
        yield 'block comment before a line comment' => ["CREATE TABLE t (a /* x */ --y\n)", [null]];
    }

    #[DataProvider('tableCommentProvider')]
    public function testTableComment(string $sql, ?string $expected): void
    {
        self::assertSame($expected, $this->parse($sql)->getComment());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function tableCommentProvider(): iterable
    {
        yield 'none' => ['CREATE TABLE t (a)', null];
        yield 'line' => ["CREATE TABLE t --x\n(a)", 'x'];
        yield 'lines' => ["CREATE TABLE main.t --x\n --y\n(a)", "x\ny"];
        yield 'empty' => ["CREATE TABLE t --\n(a)", ''];
        yield 'column comment' => ["CREATE TABLE t (a --x\n)", null];
    }

    #[DataProvider('withoutRowIdProvider')]
    public function testWithoutRowId(string $options, bool $expected): void
    {
        self::assertSame($expected, $this->parse('CREATE TABLE t (a INT PRIMARY KEY) ' . $options)->isWithoutRowId());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function withoutRowIdProvider(): iterable
    {
        yield 'none' => ['', false];
        yield 'WITHOUT ROWID' => ['without RowId', true];
        yield 'among other options' => ['STRICT, WITHOUT ROWID', true];
        yield 'other option' => ['STRICT', false];
    }

    /** @param list<ForeignKeyConstraintDefinition> $expected */
    #[DataProvider('foreignKeyConstraintProvider')]
    public function testForeignKeyConstraints(string $sql, array $expected): void
    {
        self::assertEquals($expected, $this->parse($sql)->getForeignKeyConstraints());
    }

    /** @return iterable<string, array{string, list<ForeignKeyConstraintDefinition>}> */
    public static function foreignKeyConstraintProvider(): iterable
    {
        yield 'column constraint' => [
            'CREATE TABLE t (a REFERENCES "p q" (b))',
            [self::foreignKey(null, ['a'], 'p q', ['b'])],
        ];

        yield 'named table constraint' => [
            'CREATE TABLE t (a, CONSTRAINT "f k" FOREIGN KEY (a) REFERENCES p (b))',
            [self::foreignKey('f k', ['a'], 'p', ['b'])],
        ];

        yield 'columns of a table constraint' => [
            'CREATE TABLE t (a, b, FOREIGN KEY ("B", [A]) REFERENCES p ("C", D))',
            [self::foreignKey(null, ['b', 'a'], 'p', ['C', 'D'])],
        ];

        yield 'referenced columns omitted' => [
            'CREATE TABLE t (a REFERENCES p, b, FOREIGN KEY (b) REFERENCES p)',
            [self::foreignKey(null, ['a'], 'p', []), self::foreignKey(null, ['b'], 'p', [])],
        ];

        yield 'referential actions' => [
            'CREATE TABLE t (a REFERENCES p ON DELETE CASCADE ON UPDATE SET NULL)',
            [self::foreignKey(null, ['a'], 'p', [], ReferentialAction::SET_NULL, ReferentialAction::CASCADE)],
        ];

        yield 'every referential action' => [
            'CREATE TABLE t (a, FOREIGN KEY (a) REFERENCES p ON UPDATE SET DEFAULT ON DELETE RESTRICT,'
                . ' FOREIGN KEY (a) REFERENCES p ON UPDATE NO ACTION ON DELETE CASCADE)',
            [
                self::foreignKey(null, ['a'], 'p', [], ReferentialAction::SET_DEFAULT, ReferentialAction::RESTRICT),
                self::foreignKey(null, ['a'], 'p', [], ReferentialAction::NO_ACTION, ReferentialAction::CASCADE),
            ],
        ];

        yield 'later referential action' => [
            'CREATE TABLE t (a REFERENCES p ON DELETE CASCADE ON INSERT SET NULL MATCH FULL ON DELETE SET DEFAULT)',
            [self::foreignKey(null, ['a'], 'p', [], ReferentialAction::NO_ACTION, ReferentialAction::SET_DEFAULT)],
        ];

        yield 'in order of appearance' => [
            'CREATE TABLE t (a REFERENCES p1, b, FOREIGN KEY (b) REFERENCES p2, FOREIGN KEY (a) REFERENCES p3)',
            [
                self::foreignKey(null, ['a'], 'p1', []),
                self::foreignKey(null, ['b'], 'p2', []),
                self::foreignKey(null, ['a'], 'p3', []),
            ],
        ];

        yield 'deferrable' => [
            'CREATE TABLE t (a, FOREIGN KEY (a) REFERENCES p DEFERRABLE)',
            [self::foreignKey(null, ['a'], 'p', [], isDeferrable: true)],
        ];

        yield 'initially deferred' => [
            'CREATE TABLE t (a REFERENCES p DEFERRABLE INITIALLY DEFERRED)',
            [self::foreignKey(null, ['a'], 'p', [], isDeferrable: true, isDeferred: true)],
        ];

        yield 'initially immediate' => [
            'CREATE TABLE t (a REFERENCES p DEFERRABLE INITIALLY IMMEDIATE)',
            [self::foreignKey(null, ['a'], 'p', [], isDeferrable: true)],
        ];

        yield 'not deferrable' => [
            'CREATE TABLE t (a REFERENCES p NOT DEFERRABLE INITIALLY DEFERRED)',
            [self::foreignKey(null, ['a'], 'p', [])],
        ];

        yield 'later deferral' => [
            'CREATE TABLE t (a REFERENCES p DEFERRABLE INITIALLY DEFERRED NOT DEFERRABLE)',
            [self::foreignKey(null, ['a'], 'p', [])],
        ];

        yield 'deferral of the last constraint' => [
            'CREATE TABLE t (a REFERENCES p1, b DEFERRABLE INITIALLY DEFERRED REFERENCES p2)',
            [
                self::foreignKey(null, ['a'], 'p1', [], isDeferrable: true, isDeferred: true),
                self::foreignKey(null, ['b'], 'p2', []),
            ],
        ];

        yield 'deferral without a constraint' => [
            'CREATE TABLE t (a DEFERRABLE, b REFERENCES p)',
            [self::foreignKey(null, ['b'], 'p', [])],
        ];

        yield 'name of a column constraint' => [
            'CREATE TABLE t (a CONSTRAINT f REFERENCES p1, b REFERENCES p2)',
            [self::foreignKey('f', ['a'], 'p1', []), self::foreignKey(null, ['b'], 'p2', [])],
        ];

        yield 'name across constraints without a comma' => [
            'CREATE TABLE t (a, b, CONSTRAINT f FOREIGN KEY (a) REFERENCES p1 FOREIGN KEY (b) REFERENCES p2)',
            [self::foreignKey('f', ['a'], 'p1', []), self::foreignKey('f', ['b'], 'p2', [])],
        ];

        yield 'name across a comma' => [
            'CREATE TABLE t (a, b, CONSTRAINT f FOREIGN KEY (a) REFERENCES p1, FOREIGN KEY (b) REFERENCES p2)',
            [self::foreignKey('f', ['a'], 'p1', []), self::foreignKey(null, ['b'], 'p2', [])],
        ];

        yield 'name of the last column before the table constraints' => [
            'CREATE TABLE t (a CONSTRAINT f, FOREIGN KEY (a) REFERENCES p)',
            [self::foreignKey('f', ['a'], 'p', [])],
        ];
    }

    /**
     * @param ?non-empty-string      $name
     * @param non-empty-list<string> $referencingColumnNames
     * @param list<string>           $referencedColumnNames
     */
    private static function foreignKey(
        ?string $name,
        array $referencingColumnNames,
        string $referencedTableName,
        array $referencedColumnNames,
        ReferentialAction $onUpdateAction = ReferentialAction::NO_ACTION,
        ReferentialAction $onDeleteAction = ReferentialAction::NO_ACTION,
        bool $isDeferrable = false,
        bool $isDeferred = false,
    ): ForeignKeyConstraintDefinition {
        return new ForeignKeyConstraintDefinition(
            $name,
            $referencingColumnNames,
            $referencedTableName,
            $referencedColumnNames,
            $onUpdateAction,
            $onDeleteAction,
            $isDeferrable,
            $isDeferred,
        );
    }

    /** @param list<UniqueConstraintDefinition> $expected */
    #[DataProvider('uniqueConstraintProvider')]
    public function testUniqueConstraints(string $sql, array $expected): void
    {
        self::assertEquals($expected, $this->parse($sql)->getUniqueConstraints());
    }

    /** @return iterable<string, array{string, list<UniqueConstraintDefinition>}> */
    public static function uniqueConstraintProvider(): iterable
    {
        yield 'column constraint' => [
            'CREATE TABLE t (a CONSTRAINT u UNIQUE)',
            [new UniqueConstraintDefinition('u', [new ConstraintColumnDefinition('a', 'BINARY')])],
        ];

        yield 'empty name' => [
            'CREATE TABLE t (a CONSTRAINT "" UNIQUE)',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'BINARY')])],
        ];

        yield 'table constraint' => [
            'CREATE TABLE t (A, b, CONSTRAINT "u v" UNIQUE (a, b))',
            [
                new UniqueConstraintDefinition('u v', [
                    new ConstraintColumnDefinition('A', 'BINARY'),
                    new ConstraintColumnDefinition('b', 'BINARY'),
                ]),
            ],
        ];

        yield 'column collation' => [
            'CREATE TABLE t (a UNIQUE COLLATE NOCASE, b COLLATE RTRIM, UNIQUE (b))',
            [
                new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'NOCASE')]),
                new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('b', 'RTRIM')]),
            ],
        ];

        yield 'constraint collation' => [
            'CREATE TABLE t (a COLLATE NOCASE, UNIQUE ((a) COLLATE "RTrim" COLLATE BINARY))',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'BINARY')])],
        ];

        yield 'constraint collation in parentheses' => [
            'CREATE TABLE t (a COLLATE NOCASE, UNIQUE ((a COLLATE RTRIM)))',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'RTRIM')])],
        ];

        yield 'string as a column name' => [
            "CREATE TABLE t (a, UNIQUE (('a')), UNIQUE ('a' COLLATE NOCASE))",
            [
                new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'BINARY')]),
                new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'NOCASE')]),
            ],
        ];

        yield 'same columns as an earlier constraint' => [
            'CREATE TABLE t (a UNIQUE, b, CONSTRAINT u UNIQUE (a DESC), UNIQUE (b, a), UNIQUE (a, b))',
            [
                new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'BINARY')]),
                new UniqueConstraintDefinition(null, [
                    new ConstraintColumnDefinition('b', 'BINARY'),
                    new ConstraintColumnDefinition('a', 'BINARY'),
                ]),
                new UniqueConstraintDefinition(null, [
                    new ConstraintColumnDefinition('a', 'BINARY'),
                    new ConstraintColumnDefinition('b', 'BINARY'),
                ]),
            ],
        ];

        yield 'same columns in another case of collation' => [
            'CREATE TABLE t (a UNIQUE COLLATE nocase, UNIQUE (a COLLATE NOCASE))',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'nocase')])],
        ];

        yield 'same columns as a later primary key' => [
            'CREATE TABLE t (a UNIQUE, b UNIQUE, PRIMARY KEY (a))',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('b', 'BINARY')])],
        ];

        yield 'same columns as the rowid' => [
            'CREATE TABLE t (a INTEGER PRIMARY KEY, UNIQUE (a))',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'BINARY')])],
        ];

        yield 'same columns as the rowid declared in a table constraint' => [
            'CREATE TABLE t (a INTEGER, UNIQUE (a), PRIMARY KEY (a DESC))',
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'BINARY')])],
        ];

        yield 'same columns as a descending integer primary key' => [
            'CREATE TABLE t (a INTEGER PRIMARY KEY DESC, UNIQUE (a))',
            [],
        ];

        yield 'same columns as a primary key that is not of type INTEGER' => [
            'CREATE TABLE t (a INT PRIMARY KEY, UNIQUE (a))',
            [],
        ];

        yield 'same columns as an integer primary key of a table without rowid' => [
            <<<'SQL'
                CREATE TABLE t (
                    a INTEGER,
                    PRIMARY KEY (a COLLATE NOCASE),
                    UNIQUE (a),
                    UNIQUE (a COLLATE NOCASE)
                ) WITHOUT ROWID
                SQL,
            [new UniqueConstraintDefinition(null, [new ConstraintColumnDefinition('a', 'NOCASE')])],
        ];

        yield 'same columns as a multi-column primary key' => [
            'CREATE TABLE t (a, b, PRIMARY KEY (b, a), UNIQUE (b, a), UNIQUE (a, b))',
            [
                new UniqueConstraintDefinition(null, [
                    new ConstraintColumnDefinition('a', 'BINARY'),
                    new ConstraintColumnDefinition('b', 'BINARY'),
                ]),
            ],
        ];
    }

    /** @param list<bool> $expected */
    #[DataProvider('generatedColumnProvider')]
    public function testGeneratedColumns(string $sql, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (TableColumnDefinition $definition): bool => $definition->isGenerated(),
            $this->columns($sql),
        ));
    }

    /** @return iterable<string, array{string, list<bool>}> */
    public static function generatedColumnProvider(): iterable
    {
        yield 'GENERATED ALWAYS' => ['CREATE TABLE t (a INT, b INT GENERATED ALWAYS AS (a + 1))', [false, true]];
        yield 'without GENERATED ALWAYS' => ['CREATE TABLE t (a INT, b INT AS (a * 2) STORED)', [false, true]];
    }

    #[DataProvider('parseErrorProvider')]
    public function testParseError(string $sql, string $message): void
    {
        $this->expectException(ParseError::class);
        $this->expectExceptionMessage($message);

        (new Parser())->parseCreateTable($sql);
    }

    /** @return iterable<string, array{string, string}> */
    public static function parseErrorProvider(): iterable
    {
        yield 'syntax error' => [
            'CREATE TABLE t (a,)',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 19:

                  1 | CREATE TABLE t (a,)
                    |                   ^

                Expected an identifier, a string or a keyword, found ")".
                MESSAGE,
        ];

        yield 'empty column collation' => [
            'CREATE TABLE t (a COLLATE "")',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 27:

                  1 | CREATE TABLE t (a COLLATE "")
                    |                           ^

                Expected a collation name, found """".
                MESSAGE,
        ];

        yield 'empty constraint collation' => [
            "CREATE TABLE t (a, UNIQUE (a COLLATE ''))",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 38:

                  1 | CREATE TABLE t (a, UNIQUE (a COLLATE ''))
                    |                                      ^

                Expected a collation name, found "''".
                MESSAGE,
        ];

        yield 'other statement' => [
            'CREATE INDEX i ON t (a)',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | CREATE INDEX i ON t (a)
                    | ^

                Expected a CREATE TABLE statement, found "CREATE".
                MESSAGE,
        ];

        yield 'virtual table' => [
            'CREATE VIRTUAL TABLE v USING fts5(a)',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | CREATE VIRTUAL TABLE v USING fts5(a)
                    | ^

                Expected a CREATE TABLE statement, found "CREATE".
                MESSAGE,
        ];

        yield 'AS SELECT' => [
            'CREATE TABLE t AS SELECT 1',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 16:

                  1 | CREATE TABLE t AS SELECT 1
                    |                ^

                Expected a column list, found "AS".
                MESSAGE,
        ];

        yield 'explained statement' => [
            'EXPLAIN CREATE TABLE t (a)',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | EXPLAIN CREATE TABLE t (a)
                    | ^

                Expected a CREATE TABLE statement, found "EXPLAIN".
                MESSAGE,
        ];

        yield 'no statement' => [
            '',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 1:

                  1 | 
                    | ^

                Expected a CREATE TABLE statement, found the end of input.
                MESSAGE,
        ];

        yield 'second statement' => [
            'CREATE TABLE t (a);;',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 20:

                  1 | CREATE TABLE t (a);;
                    |                    ^

                Expected the end of input, found ";".
                MESSAGE,
        ];

        yield 'expression in a unique constraint' => [
            'CREATE TABLE t (a, UNIQUE (a + 1))',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 28:

                  1 | CREATE TABLE t (a, UNIQUE (a + 1))
                    |                            ^

                Expected a column name, found "a".
                MESSAGE,
        ];

        yield 'string under two collations in a unique constraint' => [
            "CREATE TABLE t (a, UNIQUE ('a' COLLATE NOCASE COLLATE RTRIM))",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 28:

                  1 | CREATE TABLE t (a, UNIQUE ('a' COLLATE NOCASE COLLATE RTRIM))
                    |                            ^

                Expected a column name, found "'a'".
                MESSAGE,
        ];

        yield 'unknown column in a unique constraint' => [
            'CREATE TABLE t (a, UNIQUE (b))',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 28:

                  1 | CREATE TABLE t (a, UNIQUE (b))
                    |                            ^

                Expected the name of a column of the table, found "b".
                MESSAGE,
        ];

        yield 'unknown column in a foreign key constraint' => [
            'CREATE TABLE t (a, FOREIGN KEY (b) REFERENCES p)',
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 33:

                  1 | CREATE TABLE t (a, FOREIGN KEY (b) REFERENCES p)
                    |                                 ^

                Expected the name of a column of the table, found "b".
                MESSAGE,
        ];

        yield 'NUL byte' => [
            "CREATE TABLE t (a\0)",
            <<<'MESSAGE'
                Unable to parse SQL at line 1, column 18:

                  1 | CREATE TABLE t (a
                    |                  ^

                Expected ")", ",", an identifier, a string or a keyword, found the end of input.
                MESSAGE,
        ];
    }

    /** @return list<TableColumnDefinition> */
    private function columns(string $sql): array
    {
        $table = $this->parse($sql);

        return array_map(
            static fn (string $name): TableColumnDefinition => $table->getColumn($name),
            $table->getColumnNames(),
        );
    }

    private function column(string $declaration): TableColumnDefinition
    {
        return $this->parse('CREATE TABLE t (a ' . $declaration . ')')->getColumn('a');
    }

    private function parse(string $sql): TableDefinition
    {
        return (new Parser())->parseCreateTable($sql);
    }
}
