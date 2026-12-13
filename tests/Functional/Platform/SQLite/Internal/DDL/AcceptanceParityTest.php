<?php

declare(strict_types=1);

namespace Doctrine\DBAL\Tests\Functional\Platform\SQLite\Internal\DDL;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Exception\ParseError;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Lexer;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\ParserEngine;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\Token;
use Doctrine\DBAL\Platforms\SQLite\Internal\DDL\TokenType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tests\FunctionalTestCase;
use Doctrine\DBAL\Tests\TestUtil;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_values;
use function in_array;
use function preg_match;
use function sprintf;
use function strlen;
use function substr;
use function version_compare;

/**
 * Checks that the parser accepts the statements that SQLite accepts and rejects those that SQLite rejects with a
 * syntax error.
 */
final class AcceptanceParityTest extends FunctionalTestCase
{
    private const SYNTAX_ERROR = '/near ".*": syntax error|incomplete input|unrecognized token: /s';

    private Connection $database;

    protected function setUp(): void
    {
        if (! $this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('This test compares the parser with SQLite.');
        }

        $params = TestUtil::getConnectionParams();
        unset($params['path']);

        $this->database = DriverManager::getConnection([...$params, 'memory' => true]);
    }

    /**
     * @param list<string> $setup
     *
     * @throws Exception
     */
    #[DataProvider('statementProvider')]
    public function testStatement(string $sql, ?string $minimumVersion, array $setup): void
    {
        $this->requireVersion($minimumVersion);
        $this->executeStatements($setup);

        self::assertTrue($this->isAcceptedBySQLite($sql));
        self::assertTrue($this->isAcceptedByParser($sql));
    }

    #[DataProvider('syntaxErrorProvider')]
    public function testSyntaxError(string $sql): void
    {
        self::assertFalse($this->isAcceptedBySQLite($sql));
        self::assertFalse($this->isAcceptedByParser($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function syntaxErrorProvider(): iterable
    {
        yield 'trailing comma' => ['CREATE TABLE t (a,)'];
        yield 'no columns' => ['CREATE TABLE t ()'];
        yield 'no table name' => ['CREATE TABLE (a)'];
        yield 'no parentheses' => ['CREATE TABLE t a'];
        yield 'three type arguments' => ['CREATE TABLE t (a INT(1, 2, 3))'];
        yield 'type argument that is not a number' => ['CREATE TABLE t (a VARCHAR(x))'];
        yield 'DEFAULT without a value' => ['CREATE TABLE t (a DEFAULT)'];
        yield 'DEFAULT expression without parentheses' => ['CREATE TABLE t (a DEFAULT 1 + 2)'];
        yield 'CHECK without parentheses' => ['CREATE TABLE t (a CHECK a > 0)'];
        yield 'REFERENCES without a table' => ['CREATE TABLE t (a REFERENCES)'];
        yield 'PRIMARY KEY without columns' => ['CREATE TABLE t (a, PRIMARY KEY)'];
        yield 'UNIQUE with an empty column list' => ['CREATE TABLE t (a, UNIQUE ())'];
        yield 'FOREIGN KEY without parentheses' => ['CREATE TABLE t (a, FOREIGN KEY a REFERENCES p)'];
        yield 'WITHOUT without an option' => ['CREATE TABLE t (a) WITHOUT'];
        yield 'trailing comma after an option' => ['CREATE TABLE t (a) STRICT,'];
        yield 'options without a comma' => ['CREATE TABLE t (a INT) WITHOUT ROWID STRICT'];
        yield 'COLLATE without a name' => ['CREATE TABLE t (a COLLATE)'];
        yield 'CONSTRAINT without a name' => ['CREATE TABLE t (a, CONSTRAINT)'];
        yield 'operator without an operand' => ['CREATE TABLE t (a CHECK (a ==))'];
        yield 'CASE without WHEN' => ['CREATE TABLE t (a CHECK (CASE END))'];
        yield 'NOT without an operand' => ['CREATE TABLE t (a CHECK (a NOT))'];
        yield 'generated column without parentheses' => ['CREATE TABLE t (a GENERATED ALWAYS AS 1)'];
        yield 'AS without a SELECT' => ['CREATE TABLE t AS'];
        yield 'SELECT without a result column' => ['CREATE TABLE t AS SELECT'];
        yield 'FROM without a table' => ['CREATE TABLE t AS SELECT 1 FROM'];
        yield 'UNION without a SELECT' => ['CREATE TABLE t AS SELECT 1 UNION'];
        yield 'window frame without a bound' => ['CREATE TABLE t AS SELECT sum(1) OVER (ROWS) FROM (SELECT 1)'];
        yield 'RAISE with IGNORE and a message' => ["CREATE TABLE t AS SELECT RAISE(IGNORE, 'x')"];
        yield 'USING without a module' => ['CREATE VIRTUAL TABLE v USING'];
        yield 'unterminated module arguments' => ['CREATE VIRTUAL TABLE v USING m(a'];
        yield 'unbalanced module arguments' => ['CREATE VIRTUAL TABLE v USING m(a))'];
        yield 'unterminated string' => ["CREATE TABLE t (a DEFAULT 'x)"];
        yield 'blob with an odd number of digits' => ["CREATE TABLE t (a DEFAULT x'0')"];
        yield 'number followed by a letter' => ['CREATE TABLE t (a DEFAULT 1x)'];
        yield 'unterminated quoted identifier' => ['CREATE TABLE t ("a)'];
        yield 'unexpected character' => ['CREATE TABLE t (a DEFAULT #)'];
    }

    /**
     * @param list<string> $setup
     *
     * @throws Exception
     */
    #[DataProvider('variantProvider')]
    public function testVariant(string $sql, ?string $minimumVersion, array $setup): void
    {
        $this->requireVersion($minimumVersion);
        $this->executeStatements($setup);

        self::assertSame($this->isAcceptedBySQLite($sql), $this->isAcceptedByParser($sql));
    }

    /**
     * Derives a statement from each valid statement and each of its tokens: one that ends before the token, and
     * one without it. A statement derived more than once is returned once.
     *
     * @return iterable<string, array{string, ?string, list<string>}>
     */
    public static function variantProvider(): iterable
    {
        $lexer    = new Lexer();
        $variants = [];

        foreach (self::statementProvider() as $name => [$sql, $minimumVersion, $setup]) {
            $tokens = array_values(array_filter($lexer->tokenize($sql), self::isSignificant(...)));

            foreach ($tokens as $position => $token) {
                $before = substr($sql, 0, $token->offset);
                $after  = substr($sql, $token->offset + strlen($token->text));

                $derived = [sprintf('%s, without token %d', $name, $position) => $before . $after];

                if ($position > 0) {
                    $derived[sprintf('%s, up to token %d', $name, $position)] = $before;
                }

                foreach ($derived as $variantName => $variant) {
                    $known = $variants[$variant] ?? null;

                    if ($known !== null && ! self::requiresNewerVersion($known[2], $minimumVersion)) {
                        continue;
                    }

                    $variants[$variant] = [$variantName, $variant, $minimumVersion, $setup];
                }
            }
        }

        foreach ($variants as [$variantName, $variant, $minimumVersion, $setup]) {
            yield $variantName => [$variant, $minimumVersion, $setup];
        }
    }

    /** Returns whether the first minimum SQLite version is newer than the second. Null stands for every version. */
    private static function requiresNewerVersion(?string $version, ?string $other): bool
    {
        if ($version === null) {
            return false;
        }

        return $other === null || version_compare($version, $other, '>');
    }

    private static function isSignificant(Token $token): bool
    {
        return ! in_array($token->type, [TokenType::SPACE, TokenType::COMMENT], true);
    }

    /**
     * @param list<string> $statements
     *
     * @throws Exception
     */
    private function executeStatements(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->database->executeStatement($statement);
        }
    }

    private function requireVersion(?string $minimumVersion): void
    {
        if ($minimumVersion === null || version_compare($this->database->getServerVersion(), $minimumVersion, '>=')) {
            return;
        }

        self::markTestSkipped(sprintf('The statement requires SQLite %s.', $minimumVersion));
    }

    /**
     * Returns true if SQLite compiles the statement, and false if it reports a syntax error. Skips the test if SQLite
     * rejects the statement for another reason, because that may stop it before it reaches a syntax error.
     */
    private function isAcceptedBySQLite(string $sql): bool
    {
        try {
            $this->database->prepare($sql);
        } catch (Exception $e) {
            if (preg_match(self::SYNTAX_ERROR, $e->getMessage()) === 1) {
                return false;
            }

            self::markTestSkipped($e->getMessage());
        }

        return true;
    }

    private function isAcceptedByParser(string $sql): bool
    {
        try {
            (new ParserEngine())->parse($sql, (new Lexer())->tokenize($sql));
        } catch (ParseError) {
            return false;
        }

        return true;
    }

    /**
     * Returns the statements that exercise the alternatives of each rule that a CREATE TABLE or CREATE VIRTUAL TABLE
     * statement reaches. Each comes with the lowest SQLite version that accepts it, or null if every supported version
     * does. Each also comes with the statements that create the objects it uses.
     *
     * @return iterable<string, array{string, ?string, list<string>}>
     */
    public static function statementProvider(): iterable
    {
        yield 'IF NOT EXISTS and a string name' => ["CREATE TABLE IF NOT EXISTS 't' (a)", null, []];
        yield 'temporary table' => ['CREATE TEMP TABLE t (a)', null, []];
        yield 'table options' => ['CREATE TABLE t (a INT PRIMARY KEY) STRICT, WITHOUT ROWID', null, []];
        yield 'defaults and generated columns' => [
            <<<'SQL'
                CREATE TABLE t (
                    a DEFAULT +1,
                    b DEFAULT -1,
                    c DEFAULT abc,
                    d NULL ON CONFLICT IGNORE,
                    e INT NOT NULL GENERATED ALWAYS AS (a + 1) STORED,
                    f AS (a * 2) VIRTUAL,
                    g AS (a)
                )
                SQL,
            null,
            [],
        ];

        yield 'signed type arguments' => ['CREATE TABLE t (a NUMERIC(-1, +2), b NUMERIC(+1))', null, []];
        yield 'digit separators' => ['CREATE TABLE t (a DEFAULT 1_000, b DEFAULT 0x1_0)', '3.46.0', []];

        yield 'column constraints with conflict clauses' => [
            <<<'SQL'
                CREATE TABLE t (
                    a PRIMARY KEY DESC ON CONFLICT ROLLBACK,
                    b UNIQUE ON CONFLICT ABORT,
                    c REFERENCES p MATCH FULL ON INSERT RESTRICT ON UPDATE RESTRICT DEFERRABLE
                )
                SQL,
            null,
            [],
        ];

        yield 'table constraints with conflict clauses' => [
            'CREATE TABLE t (a, b, CHECK ((a) > 0) ON CONFLICT FAIL, PRIMARY KEY (a ASC, b DESC) ON CONFLICT REPLACE)',
            null,
            [],
        ];

        yield 'referential actions' => [
            <<<'SQL'
                CREATE TABLE t (
                    a REFERENCES p ON DELETE SET NULL ON UPDATE SET DEFAULT DEFERRABLE INITIALLY IMMEDIATE,
                    b REFERENCES q ON DELETE CASCADE ON UPDATE NO ACTION NOT DEFERRABLE
                )
                SQL,
            null,
            [],
        ];

        yield 'multi-column foreign key' => [
            <<<'SQL'
                CREATE TABLE t (
                    a,
                    b,
                    FOREIGN KEY (a, b) REFERENCES p (c, d) ON DELETE CASCADE DEFERRABLE INITIALLY DEFERRED,
                    FOREIGN KEY (b) REFERENCES "Q"
                )
                SQL,
            null,
            [],
        ];

        yield 'null and unary operators' => [
            <<<'SQL'
                CREATE TABLE t (
                    a CHECK (
                        a IS NULL
                        OR a ISNULL
                        OR a NOTNULL
                        OR a NOT NULL
                        OR a IS NOT 1
                        OR a IS 1
                        OR NOT a
                        OR ~a = -a
                        OR +a
                    )
                )
                SQL,
            null,
            [],
        ];

        yield 'comparison operators' => [
            <<<'SQL'
                CREATE TABLE t (
                    a CHECK (
                        (a, a) = (1, 2)
                        AND a < 1
                        AND a <= 1
                        AND a > 1
                        AND a >= 1
                        AND a != 1
                        AND a <> 1
                        AND a == 1
                    )
                )
                SQL,
            null,
            [],
        ];

        yield 'arithmetic and bitwise operators' => [
            "CREATE TABLE t (a CHECK (a & 1 | 2 << 3 >> 4 + 5 - 6 * 7 / 8 % 9 || 'x' = 0))",
            null,
            [],
        ];

        yield 'pattern operators' => [
            "CREATE TABLE t (a CHECK (a LIKE 'x' AND a NOT LIKE 'y' ESCAPE '\\' AND a GLOB '*' AND a NOT GLOB '?'))",
            null,
            [],
        ];

        yield 'range and list operators' => [
            <<<'SQL'
                CREATE TABLE t (
                    a CHECK (
                        a BETWEEN 1 AND 2
                        AND a NOT BETWEEN 3 AND 4
                        AND a IN (1, 2)
                        AND a NOT IN ()
                        AND a IN ()
                    )
                )
                SQL,
            null,
            [],
        ];

        yield 'CASE' => [
            'CREATE TABLE t (a CHECK (CASE a WHEN 1 THEN 2 WHEN 3 THEN 4 ELSE 5 END AND CASE WHEN a THEN 1 END))',
            null,
            [],
        ];

        yield 'CAST, COLLATE and qualified names' => [
            "CREATE TABLE t (a CHECK (CAST(a AS VARCHAR(10)) = 'x' COLLATE NOCASE AND t.a = main.t.a))",
            null,
            [],
        ];

        yield 'JSON operators' => ["CREATE TABLE t (a CHECK (a -> '$' = a ->> '$'))", '3.38.0', []];
        yield 'DISTINCT FROM operators' => [
            'CREATE TABLE t (a CHECK (a IS DISTINCT FROM 1 AND a IS NOT DISTINCT FROM 2))',
            '3.39.0',
            [],
        ];

        yield 'functions' => [
            'CREATE TABLE t AS SELECT abs(1), coalesce(NULL, 1), count(*), max(DISTINCT 1), min(ALL 1), random()',
            null,
            [],
        ];

        yield 'ordered aggregates' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT group_concat(a, ',' ORDER BY a) AS b,
                       group_concat(a ORDER BY a) FILTER (WHERE 1) AS c
                FROM (SELECT 1 AS a)
                SQL,
            '3.44.0',
            [],
        ];

        yield 'parameters' => ['CREATE TABLE t AS SELECT ?1 AS a, :b, @c, $d, ?', null, []];
        yield 'select clauses' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT DISTINCT 1 AS a, 2 b, 'c' 'd'
                WHERE 1
                GROUP BY 1, 2
                HAVING 1
                ORDER BY 1 ASC NULLS FIRST, 2 DESC NULLS LAST
                LIMIT 1 OFFSET 0
                SQL,
            null,
            [],
        ];

        yield 'LIMIT' => ['CREATE TABLE t AS SELECT 1 LIMIT 1', null, []];
        yield 'LIMIT with a comma' => ['CREATE TABLE t AS SELECT ALL * FROM (SELECT 1 AS a) x LIMIT 1, 2', null, []];
        yield 'joins' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT x.*
                FROM (SELECT 1 AS a, 2 AS b) AS x
                INNER JOIN (SELECT 1 AS a, 2 AS b) y USING (a, b)
                LEFT OUTER JOIN (SELECT 1 AS a) z ON z.a = x.a
                CROSS JOIN (SELECT 2)
                NATURAL LEFT OUTER JOIN (SELECT 3),
                (SELECT 4)
                SQL,
            null,
            [],
        ];

        yield 'parenthesized join' => [
            'CREATE TABLE t AS SELECT * FROM ((SELECT 1 AS a) x JOIN (SELECT 2 AS b) y)',
            null,
            [],
        ];

        yield 'INDEXED BY' => [
            'CREATE TABLE t AS SELECT * FROM q INDEXED BY i',
            null,
            ['CREATE TABLE q (a)', 'CREATE INDEX i ON q (a)'],
        ];

        yield 'NOT INDEXED' => [
            "CREATE TABLE t AS SELECT * FROM main.sqlite_schema NOT INDEXED WHERE type = 'table'",
            null,
            [],
        ];

        yield 'table-valued function' => ["CREATE TABLE t AS SELECT value FROM json_each('[1, 2]') AS j", null, []];
        yield 'IN a table-valued function' => ['CREATE TABLE t AS SELECT 1 IN pragma_compile_options()', null, []];
        yield 'VALUES' => ['CREATE TABLE t AS VALUES (1, 2), (3, 4), (5, 6)', null, []];
        yield 'one VALUES row' => ['CREATE TABLE t AS VALUES (1)', null, []];
        yield 'compound selects' => [
            'CREATE TABLE t AS SELECT 1 UNION SELECT 2 UNION ALL SELECT 3 EXCEPT SELECT 4 INTERSECT SELECT 5',
            null,
            [],
        ];

        yield 'common table expressions' => [
            <<<'SQL'
                CREATE TABLE t AS
                WITH c (a) AS (SELECT 1),
                     d AS MATERIALIZED (SELECT 2),
                     e AS NOT MATERIALIZED (SELECT 3)
                SELECT *
                FROM c, d, e
                SQL,
            null,
            [],
        ];

        yield 'recursive common table expression' => [
            <<<'SQL'
                CREATE TABLE t AS
                WITH RECURSIVE c AS (
                    SELECT 1 AS a
                    UNION ALL
                    SELECT a + 1 FROM c WHERE a < 3
                )
                SELECT a
                FROM c
                SQL,
            null,
            [],
        ];

        yield 'subqueries' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT (SELECT 1) AS a,
                       EXISTS (SELECT 1) AS b,
                       1 IN (SELECT 1) AS c,
                       1 NOT IN (SELECT 2) AS d,
                       1 IN pragma_compile_options AS e,
                       1 IN main.pragma_compile_options AS f
                SQL,
            null,
            [],
        ];

        yield 'windows' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT count(*) FILTER (WHERE 1) OVER w AS a,
                       sum(1) OVER (
                           PARTITION BY 1
                           ORDER BY 1
                           ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW EXCLUDE NO OTHERS
                       ) AS b
                FROM (SELECT 1)
                WINDOW w AS (ORDER BY 1)
                SQL,
            null,
            [],
        ];

        yield 'window frames' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT sum(1) FILTER (WHERE 1) AS a,
                       sum(1) OVER (v RANGE BETWEEN 1 PRECEDING AND UNBOUNDED FOLLOWING EXCLUDE CURRENT ROW) AS b,
                       sum(1) OVER (v GROUPS CURRENT ROW EXCLUDE GROUP) AS c,
                       sum(1) OVER (w ROWS 1 PRECEDING EXCLUDE TIES) AS d
                FROM (SELECT 1)
                WINDOW w AS (PARTITION BY 1),
                       v AS (w ORDER BY 1)
                SQL,
            null,
            [],
        ];

        yield 'named windows' => [
            <<<'SQL'
                CREATE TABLE t AS
                SELECT sum(1) OVER (w ORDER BY 1 ROWS BETWEEN 1 FOLLOWING AND 2 FOLLOWING) AS b,
                       sum(1) OVER () AS c,
                       sum(1) OVER (w) AS d
                FROM (SELECT 1)
                WINDOW w AS ()
                SQL,
            null,
            [],
        ];

        yield 'virtual table' => ['CREATE VIRTUAL TABLE IF NOT EXISTS main.v USING fts4', null, []];
        yield 'virtual table arguments' => [
            'CREATE VIRTUAL TABLE v USING fts4(a, b, tokenize=unicode61 "remove_diacritics=1", prefix="2,3")',
            null,
            [],
        ];

        yield 'virtual table without arguments in parentheses' => ['CREATE VIRTUAL TABLE v USING fts4()', null, []];
        yield 'nested virtual table arguments' => ['CREATE VIRTUAL TABLE v USING fts4(a (b (c)) d, , e ())', null, []];
    }
}
